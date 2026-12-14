<?php

namespace App\Services;

use App\Models\Attendance;
use App\Models\AttendanceSetting;
use App\Models\Employee;
use App\Models\Shift;
use App\Models\ShiftAssignment;
use Carbon\CarbonImmutable;
use Illuminate\Validation\ValidationException;

/**
 * Works out a day of attendance against that day's schedule:
 *
 *   rostered shift   the shift's start, end, break and paid hours
 *   no shift         the business hours and working hours in the settings
 *   rostered day off a day off; worked anyway, it is present and all overtime
 *
 * Against the schedule, with the grace and overtime minutes from the settings
 * (neither is ever counted itself):
 *   work        clock-out − clock-in − break (overnight-aware)
 *   late        clock-in − (start + grace)
 *   early leave (end − grace) − clock-out
 *   overtime    clock-out − (end + overtime-after), plus, when early check-in
 *               is allowed, (start − overtime-after) − clock-in; staying late
 *               first makes up for arriving late. Only when overtime is on.
 *   status      half day under half the day's hours, late when late,
 *               present otherwise; incomplete with no clock-out
 * Early check-in or check-out switched off: a clock time before the start, or
 * before the end, is refused.
 */
class AttendanceService
{
    /**
     * Read fresh each time: the service can outlive a request (a controller
     * kept by the router), and a cached copy would miss a settings change.
     */
    public function settings(int $tenantId, ?int $branchId = null): AttendanceSetting
    {
        return AttendanceSetting::forTenant($tenantId, $branchId);
    }

    /**
     * The roster entry for the day.
     *
     * @return array{shift: ?Shift, day_off: bool}
     */
    public function roster(int $employeeId, string $date, ?int $branchId = null): array
    {
        $entry = ShiftAssignment::with('shift')
            ->where('employee_id', $employeeId)
            ->whereDate('business_date', $date)
            ->when($branchId !== null, fn ($q) => $q->where(function ($branch) use ($branchId) {
                $branch->where('branch_id', $branchId)->orWhereNull('branch_id');
            }))
            ->when($branchId !== null, fn ($q) => $q->orderByRaw('branch_id = ? desc', [$branchId]))
            ->first();

        return [
            'shift' => $entry && ! $entry->is_day_off ? $entry->shift : null,
            'day_off' => (bool) $entry?->is_day_off,
        ];
    }

    /**
     * What the day is measured against.
     *
     * @return array{source: string, shift: ?Shift, start: ?CarbonImmutable, end: ?CarbonImmutable, break: int, full_minutes: int}
     */
    public function schedule(int $tenantId, int $employeeId, string $date, ?int $branchId = null): array
    {
        $roster = $this->roster($employeeId, $date, $branchId);

        if ($roster['day_off']) {
            return ['source' => 'off', 'shift' => null, 'start' => null, 'end' => null, 'break' => 0, 'full_minutes' => 0];
        }

        if ($shift = $roster['shift']) {
            [$start, $end] = $this->span($date, (string) $shift->starts_at, (string) $shift->ends_at);

            return [
                'source' => 'shift',
                'shift' => $shift,
                'start' => $start,
                'end' => $end,
                'break' => (int) $shift->break_minutes,
                'full_minutes' => (int) round($shift->paidHours() * 60),
            ];
        }

        $s = $this->settings($tenantId, $branchId);
        [$start, $end] = $this->span($date, $s->startTime(), $s->endTime());

        return [
            'source' => 'business',
            'shift' => null,
            'start' => $start,
            'end' => $end,
            'break' => 0,
            'full_minutes' => (int) round((float) $s->working_hours * 60),
        ];
    }

    /** "2026-09-19" + "22:30" → a wall-clock timestamp on that day. */
    public function at(string $date, ?string $time): ?CarbonImmutable
    {
        return $time ? CarbonImmutable::parse("{$date} ".substr($time, 0, 5).':00') : null;
    }

    /** The longest a shift that runs past midnight can be before it reads as a typo. */
    public const MAX_OVERNIGHT_HOURS = 16;

    /**
     * A clock-out typed as an earlier time than the clock-in is the next
     * morning — a night shift, 20:00 to 02:00. But 10:00 in and 08:00 out is
     * far more likely a slip than a 22-hour shift, so the roll-over is only
     * believed while the shift stays within MAX_OVERNIGHT_HOURS.
     *
     * @throws ValidationException
     */
    public function clockOutAfter(CarbonImmutable $in, CarbonImmutable $out, string $field = 'time'): CarbonImmutable
    {
        if ($out->greaterThan($in)) {
            return $out;
        }

        $next = $out->addDay();

        if ($in->diffInMinutes($next) > self::MAX_OVERNIGHT_HOURS * 60) {
            throw ValidationException::withMessages([
                $field => sprintf(
                    'Clock-out %s is before clock-in %s. That would be a %d-hour overnight shift — check the times (an overnight shift can be at most %d hours).',
                    $out->format('g:i A'),
                    $in->format('g:i A'),
                    (int) round($in->diffInMinutes($next) / 60),
                    self::MAX_OVERNIGHT_HOURS,
                ),
            ]);
        }

        return $next;
    }

    /**
     * Refuse a clock-in before the day's start when early check-in is not
     * allowed. A rostered day off has no start to be early for.
     *
     * @throws ValidationException
     */
    public function assertCheckinAllowed(Attendance $a, ?CarbonImmutable $in, string $field = 'clock_in_time'): void
    {
        if (! $in || $this->settings($a->tenant_id, $a->branch_id)->allow_early_checkin) {
            return;
        }

        $schedule = $this->schedule($a->tenant_id, $a->employee_id, $a->business_date->toDateString(), $a->branch_id);

        if ($schedule['start'] && $in->lessThan($schedule['start'])) {
            throw ValidationException::withMessages([
                $field => "Early check-in is not allowed. {$a->employee?->name} can check in at or after {$schedule['start']->format('g:i A')}.",
            ]);
        }
    }

    /**
     * Refuse a clock-out before the day's end when early check-out is not
     * allowed. A rostered day off has no end to be early for.
     *
     * @throws ValidationException
     */
    public function assertCheckoutAllowed(Attendance $a, ?CarbonImmutable $out, string $field = 'clock_out_time'): void
    {
        if (! $out || $this->settings($a->tenant_id, $a->branch_id)->allow_early_checkout) {
            return;
        }

        $schedule = $this->schedule($a->tenant_id, $a->employee_id, $a->business_date->toDateString(), $a->branch_id);

        if ($schedule['end'] && $out->lessThan($schedule['end'])) {
            throw ValidationException::withMessages([
                $field => "Early check-out is not allowed. {$a->employee?->name} can check out at or after {$schedule['end']->format('g:i A')}.",
            ]);
        }
    }

    /**
     * Fill the minutes, hours and status. $keepStatus is honoured when someone
     * chose a status by hand (leave, absent, day off) instead of the clock.
     */
    public function calculate(Attendance $a, ?string $keepStatus = null): Attendance
    {
        $date = $a->business_date->toDateString();
        $settings = $this->settings($a->tenant_id, $a->branch_id);
        $schedule = $this->schedule($a->tenant_id, $a->employee_id, $date, $a->branch_id);

        $a->shift_id = $schedule['shift']?->id;
        $a->break_minutes = $schedule['break'];
        $a->work_minutes = $a->late_minutes = $a->early_leave_minutes = $a->overtime_minutes = 0;

        $in = $a->clock_in ? CarbonImmutable::parse($a->clock_in) : null;
        $out = $a->clock_out ? CarbonImmutable::parse($a->clock_out) : null;
        [$start, $end] = [$schedule['start'], $schedule['end']];

        // Early check-in not allowed: the day starts at the start time.
        $counted = $in;
        if ($in && $start && $in->lessThan($start) && ! $settings->allow_early_checkin) {
            $counted = $start;
        }

        if ($counted && $out && $out->greaterThan($counted)) {
            $a->work_minutes = max(0, (int) $counted->diffInMinutes($out) - $a->break_minutes);
        }

        if ($start && $in) {
            $grace = (int) $settings->grace_minutes;
            $otAfter = (int) $settings->overtime_after_minutes;

            // The grace is allowed, so it is never part of the lateness.
            $a->late_minutes = (int) max(0, $start->addMinutes($grace)->diffInMinutes($in));

            if ($out) {
                $a->early_leave_minutes = (int) max(0, $out->diffInMinutes($end->subMinutes($grace)));

                if ($settings->calculate_overtime) {
                    // Overtime starts only after the overtime-after minutes,
                    // on either side of the day, and those minutes are not paid as overtime.
                    $after = (int) max(0, $end->addMinutes($otAfter)->diffInMinutes($out));
                    $before = $settings->allow_early_checkin
                        ? (int) max(0, $in->diffInMinutes($start->subMinutes($otAfter)))
                        : 0;

                    // Staying late first makes up for arriving late.
                    $offset = min($a->late_minutes, $after);
                    $a->late_minutes -= $offset;
                    $a->overtime_minutes = $before + $after - $offset;
                }
            }
        }

        // Worked on a rostered day off: all of it is overtime.
        if ($schedule['source'] === 'off' && $settings->calculate_overtime && $in && $out) {
            $a->overtime_minutes = $a->work_minutes;
        }

        $a->status = $keepStatus ?? $this->status($a, $schedule);

        // Leave, absence and a day off carry no time unless someone actually clocked.
        if (in_array($a->status, [Attendance::STATUS_LEAVE, Attendance::STATUS_ABSENT, Attendance::STATUS_DAY_OFF], true) && ! ($in && $out)) {
            $a->work_minutes = $a->late_minutes = $a->early_leave_minutes = $a->overtime_minutes = 0;
        }

        $a->hours_worked = round($a->work_minutes / 60, 2);
        $a->overtime_hours = round($a->overtime_minutes / 60, 2);

        return $a;
    }

    protected function status(Attendance $a, array $schedule): string
    {
        if (! $a->clock_in) {
            return $schedule['source'] === 'off' ? Attendance::STATUS_DAY_OFF : Attendance::STATUS_ABSENT;
        }

        if (! $a->clock_out) {
            return Attendance::STATUS_INCOMPLETE;
        }

        if ($schedule['source'] !== 'off' && $a->work_minutes < $schedule['full_minutes'] / 2) {
            return Attendance::STATUS_HALF_DAY;
        }

        return $a->late_minutes > 0 ? Attendance::STATUS_LATE : Attendance::STATUS_PRESENT;
    }

    /** @return array{0: CarbonImmutable, 1: CarbonImmutable} start and end on the day; an end at or before the start is the next day */
    protected function span(string $date, string $from, string $to): array
    {
        $start = $this->at($date, $from);
        $end = $this->at($date, $to);

        return [$start, $end->lessThanOrEqualTo($start) ? $end->addDay() : $end];
    }

    /* ---- Days off from the roster ---------------------------------------------- */

    /**
     * Every rostered day off in the range that has no attendance yet gets a
     * Day off record — the planner is the source, attendance just follows.
     */
    public function syncDaysOff(string $from, string $to, ?array $employeeIds = null, ?int $branchId = null): int
    {
        $offs = ShiftAssignment::with('employee:id,tenant_id,branch_id,is_active,joining_date')
            ->where('is_day_off', true)
            ->whereBetween('business_date', [$from, $to])
            ->when($employeeIds !== null, fn ($q) => $q->whereIn('employee_id', $employeeIds))
            ->when($branchId !== null, fn ($q) => $q->where(function ($branch) use ($branchId) {
                $branch->where('branch_id', $branchId)->orWhereNull('branch_id');
            }))
            ->get();

        $made = 0;
        foreach ($offs as $off) {
            $date = $off->business_date->toDateString();
            $joined = $off->employee?->joining_date?->toDateString();
            if (! $off->employee?->is_active || ($joined && $date < $joined) || $this->find($off->employee_id, $date, $branchId ?? $off->branch_id)) {
                continue;
            }

            $record = $this->make($off->employee, $date, $branchId ?? $off->branch_id);
            $this->calculate($record, Attendance::STATUS_DAY_OFF)->save();
            $made++;
        }

        return $made;
    }

    /**
     * Keep one day in step with the roster after the planner changed it: a
     * day off gets its record; a day that is no longer off loses the record
     * the roster made, unless someone clocked or edited it since.
     */
    public function rosterChanged(int $employeeId, string $date, ?int $branchId = null): void
    {
        $roster = $this->roster($employeeId, $date, $branchId);
        $record = $this->find($employeeId, $date, $branchId);

        if ($roster['day_off']) {
            if (! $record && ($employee = Employee::find($employeeId)) && $employee->is_active) {
                $this->calculate($this->make($employee, $date, $branchId), Attendance::STATUS_DAY_OFF)->save();
            }

            return;
        }

        if ($record && $record->status === Attendance::STATUS_DAY_OFF && ! $record->clock_in && ! $record->is_manual_entry) {
            $record->delete();
        }
    }

    /* ---- Records ---------------------------------------------------------------- */

    public function find(int $employeeId, string $date, ?int $branchId = null): ?Attendance
    {
        return Attendance::where('employee_id', $employeeId)->whereDate('business_date', $date)
            ->when($branchId !== null, fn ($q) => $q->where(function ($branch) use ($branchId) {
                $branch->where('branch_id', $branchId)->orWhereNull('branch_id');
            }))
            ->when($branchId !== null, fn ($q) => $q->orderByRaw('branch_id = ? desc', [$branchId]))
            ->first();
    }

    public function make(Employee $employee, string $date, ?int $branchId = null): Attendance
    {
        if ($employee->joining_date && $date < $employee->joining_date->toDateString()) {
            throw \Illuminate\Validation\ValidationException::withMessages([
                'date' => "{$employee->name} joined on {$employee->joining_date->format('j M Y')}, so there is no attendance to record before that.",
            ]);
        }

        return new Attendance([
            'tenant_id' => $employee->tenant_id,
            'branch_id' => $branchId ?? $employee->branch_id,
            'employee_id' => $employee->id,
            'business_date' => $date,
        ]);
    }
}
