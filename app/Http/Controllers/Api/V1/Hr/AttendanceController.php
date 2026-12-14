<?php

namespace App\Http\Controllers\Api\V1\Hr;

use App\Http\Controllers\Controller;
use App\Models\Attendance;
use App\Models\AttendanceSetting;
use App\Models\Branch;
use App\Models\Employee;
use App\Services\AttendanceService;
use App\Services\BusinessDayService;
use App\Services\CommissionService;
use Carbon\CarbonImmutable;
use Carbon\CarbonPeriod;
use App\Support\Roles;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * Attendance: the day's records, manual clock in and out for several people at
 * once, bulk attendance / leave / day off over a date range, corrections, and
 * the period report. The minutes come from AttendanceService, which reads the
 * shift each person was rostered on.
 */
class AttendanceController extends Controller
{
    public function __construct(
        protected AttendanceService $attendance,
        protected CommissionService $commissions,
        protected BusinessDayService $businessDays,
    ) {
    }

    /* ---- The day ---------------------------------------------------------- */

    public function index(Request $request): JsonResponse
    {
        $request->validate([
            'date' => ['nullable', 'date'],
            'employee_id' => ['nullable', 'integer'],
            'status' => ['nullable', Rule::in(Attendance::statuses())],
            'branch_id' => ['nullable', 'integer'],
        ]);

        $date = CarbonImmutable::parse($request->query('date', BusinessDayService::today()))->toDateString();
        $branchId = $request->query('branch_id', $request->attributes->get('branch_id'));
        $branchId = $branchId !== null ? (int) $branchId : null;
        $employees = $this->employees($branchId);
        $this->attendance->syncDaysOff($date, $date, $employees->pluck('id')->all(), $branchId);

        $records = Attendance::with(['employee', 'shift', 'branch:id,name'])
            ->whereIn('employee_id', $employees->pluck('id'))
            ->whereDate('business_date', $date)
            ->when($branchId !== null, fn ($q) => $q->where(function ($branch) use ($branchId) {
                $branch->where('branch_id', $branchId)->orWhereNull('branch_id');
            }))
            ->get();

        $counts = $records->countBy('status');
        $expected = $employees->count() - (int) ($counts[Attendance::STATUS_DAY_OFF] ?? 0) - (int) ($counts[Attendance::STATUS_LEAVE] ?? 0);
        $worked = (int) (($counts[Attendance::STATUS_PRESENT] ?? 0) + ($counts[Attendance::STATUS_LATE] ?? 0) + ($counts[Attendance::STATUS_HALF_DAY] ?? 0));

        $shown = $records
            ->when($request->integer('employee_id'), fn ($c, $id) => $c->where('employee_id', $id))
            ->when($request->query('status'), fn ($c, $s) => $c->where('status', $s))
            ->sortBy(fn (Attendance $a) => $a->employee?->name)
            ->values();

        return response()->json([
            'data' => $shown->map(fn (Attendance $a) => $this->payload($a))->all(),
            'meta' => [
                'date' => $date,
                'summary' => [
                    'employees' => $employees->count(),
                    'marked' => $records->count(),
                    'not_marked' => max(0, $employees->count() - $records->count()),
                    'rate' => $expected > 0 ? (int) round($worked / $expected * 100) : 0,
                ] + collect(Attendance::statuses())->mapWithKeys(fn ($s) => [$s => (int) ($counts[$s] ?? 0)])->all(),
                'employees' => $this->employeeOptions($employees, $date),
                'statuses' => Attendance::statusLabels(),
                'branches' => $request->user()->accessibleBranches()->map->only(['id', 'name'])->values(),
                'branch' => $this->branchContext($request),
            ],
        ]);
    }

    /** Which employees already have a record in the period — the dialogs warn about them. */
    public function existing(Request $request): JsonResponse
    {
        $data = $request->validate([
            'from' => ['required', 'date'],
            'to' => ['required', 'date', 'after_or_equal:from'],
        ]);

        return response()->json([
            'data' => Attendance::whereBetween('business_date', [$data['from'], $data['to']])
                ->distinct()
                ->pluck('employee_id')
                ->all(),
        ]);
    }

    /** Clock several people in at once. Anyone already clocked in that day is skipped. */
    public function clockIn(Request $request): JsonResponse
    {
        $data = $this->validateEmployees($request, [
            'date' => ['required', 'date', 'before_or_equal:'.$this->localToday($request)],
            'time' => ['required', 'date_format:H:i'],
            'notes' => ['nullable', 'string', 'max:500'],
        ]);

        $date = CarbonImmutable::parse($data['date'])->toDateString();
        [$done, $skipped, $early] = [[], [], []];

        $branchId = $this->activeBranchId($request);
        DB::transaction(function () use ($data, $date, $branchId, &$done, &$skipped, &$early) {
            foreach ($this->pick($data['employee_ids'], $branchId) as $employee) {
                $record = $this->attendance->find($employee->id, $date, $branchId);

                if ($record?->clock_in) {
                    $skipped[] = $employee->name;
                    continue;
                }

                $record ??= $this->attendance->make($employee, $date, $branchId);
                $in = $this->attendance->at($date, $data['time']);

                try {
                    $this->attendance->assertCheckinAllowed($record->setRelation('employee', $employee), $in);
                } catch (ValidationException) {
                    $early[] = $employee->name;
                    continue;
                }

                $record->clock_in = $in;
                $record->clock_in_method = Attendance::METHOD_MANUAL;
                $record->clock_out = null;
                $record->clock_out_method = null;
                $record->is_manual_entry = true;
                if (! empty($data['notes'])) {
                    $record->notes = $data['notes'];
                }

                $this->attendance->calculate($record)->save();
                $done[] = $employee->name;
            }
        });

        if ($early && ! $done) {
            throw ValidationException::withMessages([
                'time' => 'Early check-in is not allowed — '.implode(', ', $early).' can only check in from the start of their day.',
            ]);
        }

        $response = $this->outcome('Clocked in', $done, $skipped, 'already clocked in');
        if ($early) {
            $payload = $response->getData(true);
            $payload['message'] .= ' Not yet (early check-in is off): '.implode(', ', $early).'.';
            $response->setData($payload);
        }

        return $response;
    }

    /** Clock several people out at once. Only open clock-ins are closed. */
    public function clockOut(Request $request): JsonResponse
    {
        $data = $this->validateEmployees($request, [
            'date' => ['required', 'date', 'before_or_equal:'.$this->localToday($request)],
            'time' => ['required', 'date_format:H:i'],
            'notes' => ['nullable', 'string', 'max:500'],
        ]);

        $date = CarbonImmutable::parse($data['date'])->toDateString();
        [$done, $skipped, $early] = [[], [], []];

        $branchId = $this->activeBranchId($request);
        DB::transaction(function () use ($data, $date, $branchId, &$done, &$skipped, &$early) {
            foreach ($this->pick($data['employee_ids'], $branchId) as $employee) {
                $record = $this->attendance->find($employee->id, $date, $branchId);

                if (! $record?->clock_in || $record->clock_out) {
                    $skipped[] = $employee->name;
                    continue;
                }

                $in = CarbonImmutable::parse($record->clock_in);
                $out = $this->attendance->clockOutAfter($in, $this->attendance->at($date, $data['time']));

                try {
                    $this->attendance->assertCheckoutAllowed($record->setRelation('employee', $employee), $out);
                } catch (ValidationException) {
                    $early[] = $employee->name;
                    continue;
                }

                $record->clock_out = $out;
                $record->clock_out_method = Attendance::METHOD_MANUAL;
                if (! empty($data['notes'])) {
                    $record->notes = trim(($record->notes ? $record->notes."\n" : '').$data['notes']);
                }

                $this->attendance->calculate($record)->save();

                // The shift is over, so what they sold during it can be
                // credited — only if their structure pays on shift sales.
                $this->commissions->recordShiftSales($record->setRelation('employee', $employee));

                $done[] = $employee->name;
            }
        });

        if ($early && ! $done) {
            throw ValidationException::withMessages([
                'time' => 'Early check-out is not allowed — '.implode(', ', $early).' can only check out at the end of their day.',
            ]);
        }

        $response = $this->outcome('Clocked out', $done, $skipped, 'no open clock-in');
        if ($early) {
            $payload = $response->getData(true);
            $payload['message'] .= ' Not yet (early check-out is off): '.implode(', ', $early).'.';
            $response->setData($payload);
        }

        return $response;
    }

    /**
     * Add attendance, leave or a day off for several people over one day or a
     * range. Days that already have a record are skipped, never overwritten.
     */
    public function bulkStore(Request $request): JsonResponse
    {
        $data = $this->validateEmployees($request, [
            'type' => ['required', Rule::in(['attendance', 'leave', 'day_off'])],
            'mode' => ['required', Rule::in(['single', 'range'])],
            'date' => ['required_if:mode,single', 'nullable', 'date', ...$this->notAheadFor($request, 'attendance')],
            'start_date' => ['required_if:mode,range', 'nullable', 'date'],
            'end_date' => ['required_if:mode,range', 'nullable', 'date', 'after_or_equal:start_date', ...$this->notAheadFor($request, 'attendance')],
            'clock_in_time' => ['required_if:type,attendance', 'nullable', 'date_format:H:i'],
            'clock_out_time' => ['nullable', 'date_format:H:i'],
            'notes' => ['nullable', 'string', 'max:500'],
        ]);

        $dates = $data['mode'] === 'single'
            ? [CarbonImmutable::parse($data['date'])->toDateString()]
            : collect(CarbonPeriod::create($data['start_date'], $data['end_date']))->map->toDateString()->all();

        abort_if(count($dates) > 62, 422, 'Pick a range of at most two months.');

        $status = ['leave' => Attendance::STATUS_LEAVE, 'day_off' => Attendance::STATUS_DAY_OFF][$data['type']] ?? null;
        [$created, $skipped] = [0, []];

        $branchId = $this->activeBranchId($request);
        DB::transaction(function () use ($data, $dates, $status, $branchId, &$created, &$skipped) {
            foreach ($this->pick($data['employee_ids'], $branchId) as $employee) {
                foreach ($dates as $date) {
                    if ($this->attendance->find($employee->id, $date, $branchId)) {
                        $skipped[] = "{$employee->name} ({$date})";
                        continue;
                    }

                    $record = $this->attendance->make($employee, $date, $branchId);
                    $record->is_manual_entry = true;
                    $record->notes = $data['notes'] ?? null;

                    if (! $status) {
                        $in = $this->attendance->at($date, $data['clock_in_time']);
                        $this->attendance->assertCheckinAllowed($record->setRelation('employee', $employee), $in);
                        $record->clock_in = $in;
                        $record->clock_in_method = Attendance::METHOD_BULK;

                        if (! empty($data['clock_out_time'])) {
                            $out = $this->attendance->clockOutAfter($in, $this->attendance->at($date, $data['clock_out_time']), 'clock_out_time');
                            $this->attendance->assertCheckoutAllowed($record->setRelation('employee', $employee), $out);
                            $record->clock_out = $out;
                            $record->clock_out_method = Attendance::METHOD_BULK;
                        }
                    }

                    $this->attendance->calculate($record, $status)->save();
                    $created++;
                }
            }
        });

        abort_if($created === 0, 422, 'Everyone selected already has a record on the chosen date(s).');

        $label = ['attendance' => 'attendance', 'leave' => 'leave', 'day_off' => 'day-off'][$data['type']];
        $message = "Added {$created} {$label} record(s).";
        if ($skipped) {
            $message .= ' Skipped '.count($skipped).' that already had one.';
        }

        return response()->json(['message' => $message, 'data' => ['created' => $created, 'skipped' => $skipped]], 201);
    }

    /* ---- One record -------------------------------------------------------- */

    public function show(Attendance $attendance): JsonResponse
    {
        $attendance->load(['employee', 'shift', 'branch:id,name', 'editor:id,name']);

        return response()->json(['data' => $this->payload($attendance, true)]);
    }

    /** Correct a record. "auto" lets the clock times decide the status. */
    public function update(Request $request, Attendance $attendance): JsonResponse
    {
        $data = $request->validate([
            'business_date' => array_merge(
                ['required', 'date'],
                $request->filled('clock_in_time') ? ['before_or_equal:'.$this->localToday($request)] : [],
            ),
            'status' => ['required', Rule::in(array_merge(['auto'], Attendance::statuses()))],
            'clock_in_time' => ['nullable', 'date_format:H:i'],
            'clock_out_time' => ['nullable', 'date_format:H:i'],
            'notes' => ['nullable', 'string', 'max:500'],
        ]);

        abort_if(! empty($data['clock_out_time']) && empty($data['clock_in_time']), 422, 'A clock-out needs a clock-in.');

        $date = CarbonImmutable::parse($data['business_date'])->toDateString();
        $joined = $attendance->employee?->joining_date?->toDateString();
        if ($joined && $date < $joined) {
            throw ValidationException::withMessages([
                'business_date' => "{$attendance->employee->name} joined on {$attendance->employee->joining_date->format('j M Y')}.",
            ]);
        }
        $clash = Attendance::where('employee_id', $attendance->employee_id)
            ->whereDate('business_date', $date)
            ->when($attendance->branch_id !== null, fn ($q) => $q->where(function ($branch) use ($attendance) {
                $branch->where('branch_id', $attendance->branch_id)->orWhereNull('branch_id');
            }))
            ->whereKeyNot($attendance->id)
            ->exists();
        abort_if($clash, 422, 'This employee already has a record on that date.');

        $in = $this->attendance->at($date, $data['clock_in_time'] ?? null);
        $out = $in && ! empty($data['clock_out_time'])
            ? $this->attendance->clockOutAfter($in, $this->attendance->at($date, $data['clock_out_time']), 'clock_out_time')
            : null;

        $attendance->business_date = $date;
        $this->attendance->assertCheckinAllowed($attendance->loadMissing('employee'), $in);
        $this->attendance->assertCheckoutAllowed($attendance, $out);
        $attendance->clock_in = $in;
        $attendance->clock_out = $out;
        $attendance->clock_in_method = $in ? ($attendance->clock_in_method ?: Attendance::METHOD_MANUAL) : null;
        $attendance->clock_out_method = $out ? ($attendance->clock_out_method ?: Attendance::METHOD_MANUAL) : null;
        $attendance->notes = $data['notes'] ?? null;
        $attendance->is_manual_entry = true;
        $attendance->edited_by = $request->user()->id;
        $attendance->edited_at = now();

        $this->attendance->calculate($attendance, $data['status'] === 'auto' ? null : $data['status'])->save();

        return $this->show($attendance->fresh());
    }

    public function destroy(Attendance $attendance): JsonResponse
    {
        $attendance->delete();

        return response()->json(['message' => 'Attendance record removed.']);
    }

    /* ---- Reports ------------------------------------------------------------- */

    /** Per-employee totals for a period. */
    public function report(Request $request): JsonResponse
    {
        [$from, $to] = $this->period($request);
        $branchId = $request->query('branch_id', $request->attributes->get('branch_id'));
        $branchId = $branchId !== null ? (int) $branchId : null;

        $employees = $this->employees($branchId)
            ->when($request->integer('employee_id'), fn ($c, $id) => $c->where('id', $id))
            ->when(trim((string) $request->query('q')), fn ($c, $q) => $c->filter(
                fn (Employee $e) => str_contains(mb_strtolower($e->name.' '.$e->code), mb_strtolower($q))
            ))
            ->values();

        $this->attendance->syncDaysOff($from, $to, $employees->pluck('id')->all(), $branchId);

        $records = Attendance::with('branch:id,name')
            ->whereIn('employee_id', $employees->pluck('id'))
            ->whereBetween('business_date', [$from, $to])
            ->when($branchId !== null, fn ($q) => $q->where(function ($branch) use ($branchId) {
                $branch->where('branch_id', $branchId)->orWhereNull('branch_id');
            }))
            ->get()
            ->groupBy('employee_id');

        $days = CarbonImmutable::parse($from)->diffInDays(CarbonImmutable::parse($to)) + 1;
        $contextBranchName = $request->attributes->get('branch')?->name;

        $rows = $employees
            ->flatMap(function (Employee $e) use ($records, $branchId, $contextBranchName, $days) {
                $joined = $e->joining_date?->toDateString();
                $employeeRecords = $records->get($e->id, collect())
                    ->filter(fn (Attendance $a) => $joined === null || $a->business_date->toDateString() >= $joined)
                    ->values();
                $groups = $branchId !== null
                    ? collect(['active' => $employeeRecords])
                    : $employeeRecords->groupBy(fn (Attendance $a) => (string) ($a->branch_id ?? 'shared'));

                if ($groups->isEmpty()) {
                    $groups = collect(['shared' => collect()]);
                }

                return $groups->map(function (Collection $group, string $key) use ($e, $branchId, $contextBranchName, $days) {
                    $record = $group->first();

                    return [
                        'row_key' => $e->id.':'.$key,
                        'id' => $e->id,
                        'name' => $e->name,
                        'code' => $e->code,
                        'position' => $e->position,
                        'branch_id' => $record?->branch_id ?? ($branchId !== null ? $branchId : null),
                        'branch' => $record?->branch?->name ?? ($branchId !== null ? $contextBranchName : 'Shared'),
                        '_records' => $group,
                    ] + $this->totals($group, (int) $days);
                })
                    ->values();
            })
            ->when($request->query('status'), fn ($c, $s) => $c->filter(fn ($r) => ($r[$s] ?? 0) > 0))
            ->values();

        $all = $rows->flatMap(fn (array $r) => $r['_records']);
        $rows = $rows->map(fn (array $r) => collect($r)->except('_records')->all())->values();

        return response()->json([
            'data' => $rows->all(),
            'meta' => [
                'from' => $from,
                'to' => $to,
                'days' => (int) $days,
                'summary' => ['employees' => $rows->count()] + $this->totals($all, (int) $days, max(1, $rows->count())),
                'employees' => $this->employeeOptions($this->employees($branchId)),
                'statuses' => Attendance::statusLabels(),
                'branches' => $request->user()->accessibleBranches()->map->only(['id', 'name'])->values(),
                'branch' => $this->branchContext($request),
            ],
        ]);
    }

    /** One employee's records and totals for a period. */
    public function employeeReport(Request $request, Employee $employee): JsonResponse
    {
        $request->validate(['branch_id' => ['nullable', 'integer']]);
        [$from, $to] = $this->period($request);
        $branchId = $request->query('branch_id', $this->activeBranchId($request));
        $branchId = $branchId !== null ? (int) $branchId : null;
        $this->attendance->syncDaysOff($from, $to, [$employee->id], $branchId);

        $records = Attendance::with(['employee', 'shift', 'branch:id,name'])
            ->where('employee_id', $employee->id)
            ->whereBetween('business_date', [$from, $to])
            ->when($branchId !== null, fn ($q) => $q->where(function ($branch) use ($branchId) {
                $branch->where('branch_id', $branchId)->orWhereNull('branch_id');
            }))
            ->orderByDesc('business_date')
            ->get();

        $days = CarbonImmutable::parse($from)->diffInDays(CarbonImmutable::parse($to)) + 1;

        return response()->json([
            'data' => $records
                ->when($request->query('status'), fn ($c, $s) => $c->where('status', $s))
                ->values()
                ->map(fn (Attendance $a) => $this->payload($a))
                ->all(),
            'meta' => [
                'employee' => ['id' => $employee->id, 'name' => $employee->name, 'code' => $employee->code, 'position' => $employee->position],
                'from' => $from,
                'to' => $to,
                'days' => (int) $days,
                'summary' => $this->totals($records, (int) $days),
                'statuses' => Attendance::statusLabels(),
            ],
        ]);
    }

    /* ---- Settings ------------------------------------------------------------- */

    public function settings(Request $request): JsonResponse
    {
        return response()->json([
            'data' => $this->settingsPayload(
                $this->attendance->settings(
                    $request->user()->tenant_id,
                    $request->attributes->get('branch_id'),
                ),
            ),
        ]);
    }

    /** Save the settings. They apply to records made from now on; nothing already marked is touched. */
    public function updateSettings(Request $request): JsonResponse
    {
        $data = $request->validate([
            'business_start_time' => ['required', 'date_format:H:i'],
            'business_end_time' => ['required', 'date_format:H:i', 'different:business_start_time'],
            'working_hours' => ['required', 'numeric', 'min:0.5', 'max:24'],
            'grace_minutes' => ['required', 'integer', 'min:0', 'max:180'],
            'overtime_after_minutes' => ['required', 'integer', 'min:0', 'max:480'],
            'allow_early_checkin' => ['required', 'boolean'],
            'allow_early_checkout' => ['required', 'boolean'],
            'calculate_overtime' => ['required', 'boolean'],
        ], ['business_end_time.different' => 'The business day must end at a different time than it starts.']);

        $settings = AttendanceSetting::saveForTenant(
            $request->user()->tenant_id,
            $request->attributes->get('branch_id'),
            $data,
        );

        return response()->json([
            'message' => 'Attendance settings saved. Attendance already marked is unchanged.',
            'data' => $this->settingsPayload($settings->fresh()),
        ]);
    }

    /** @return array<string, mixed> */
    protected function settingsPayload(AttendanceSetting $s): array
    {
        return [
            'business_start_time' => $s->startTime(),
            'business_end_time' => $s->endTime(),
            'working_hours' => (float) $s->working_hours,
            'allow_early_checkin' => (bool) $s->allow_early_checkin,
            'allow_early_checkout' => (bool) $s->allow_early_checkout,
            'calculate_overtime' => (bool) $s->calculate_overtime,
            'grace_minutes' => (int) $s->grace_minutes,
            'overtime_after_minutes' => (int) $s->overtime_after_minutes,
        ];
    }

    /* ---- Helpers --------------------------------------------------------------- */

    /** @return array{0: string, 1: string} the period asked for, this month by default */
    protected function period(Request $request): array
    {
        $request->validate(['from' => ['nullable', 'date'], 'to' => ['nullable', 'date']]);

        $from = $request->query('from') ? CarbonImmutable::parse($request->query('from')) : now()->toImmutable()->startOfMonth();
        $to = $request->query('to') ? CarbonImmutable::parse($request->query('to')) : $from->endOfMonth();

        if ($to->lessThan($from)) {
            [$from, $to] = [$to, $from];
        }

        return [$from->toDateString(), $to->toDateString()];
    }

    /**
     * Status counts, minutes and the attendance rate: days worked over the days
     * that were expected (the period, less leave and days off).
     */
    protected function totals(Collection $records, int $days, int $employees = 1): array
    {
        $count = fn (string $s) => $records->where('status', $s)->count();

        $present = $count(Attendance::STATUS_PRESENT);
        $late = $count(Attendance::STATUS_LATE);
        $half = $count(Attendance::STATUS_HALF_DAY);
        $leave = $count(Attendance::STATUS_LEAVE);
        $off = $count(Attendance::STATUS_DAY_OFF);
        $expected = $days * $employees - $leave - $off;

        return [
            'records' => $records->count(),
            'present' => $present,
            'late' => $late,
            'half_day' => $half,
            'absent' => $count(Attendance::STATUS_ABSENT),
            'leave' => $leave,
            'day_off' => $off,
            'incomplete' => $count(Attendance::STATUS_INCOMPLETE),
            'work_minutes' => (int) $records->sum(fn (Attendance $a) => $a->workedMinutes()),
            'late_minutes' => (int) $records->sum('late_minutes'),
            'overtime_minutes' => (int) $records->sum(fn (Attendance $a) => $a->overtime_minutes ?: round((float) $a->overtime_hours * 60)),
            'rate' => $expected > 0 ? (int) min(100, round(($present + $late + $half) / $expected * 100)) : 0,
        ];
    }

    protected function employees(?int $branchId): Collection
    {
        return Employee::where('is_active', true)
            ->when($branchId, fn ($q, $id) => $q->where(function ($branch) use ($id) {
                $branch->where('employees.branch_id', (int) $id)
                    ->orWhereNull('employees.branch_id')
                    ->orWhereHas('branches', fn ($branches) => $branches->whereKey((int) $id));
            }))
            ->orderBy('first_name')
            ->orderBy('last_name')
            ->get();
    }

    /** For the pickers: who, and what the roster says about the day. */
    protected function employeeOptions(Collection $employees, ?string $date = null): array
    {
        return $employees->map(function (Employee $e) use ($date) {
            $roster = $date ? $this->attendance->roster($e->id, $date, request()->attributes->get('branch_id')) : null;

            return [
                'id' => $e->id,
                'name' => $e->name,
                'code' => $e->code,
                'position' => $e->position,
                'shift' => $roster && $roster['shift'] ? $roster['shift']->name : null,
                'day_off' => (bool) ($roster['day_off'] ?? false),
            ];
        })->values()->all();
    }

    protected function validateEmployees(Request $request, array $rules): array
    {
        return $request->validate($rules + [
            'employee_ids' => ['required', 'array', 'min:1'],
            'employee_ids.*' => [Rule::exists('employees', 'id')->where('tenant_id', $request->user()->tenant_id)->where('is_active', true)],
        ], [
            'employee_ids.required' => 'Select at least one employee.',
            'date.before_or_equal' => 'Attendance cannot be recorded for a day that has not come yet.',
            'end_date.before_or_equal' => 'Attendance cannot be recorded for a day that has not come yet.',
        ]);
    }

    /** The restaurant's own calendar day — no one has worked a day that has not come. */
    protected function localToday(Request $request): string
    {
        return CarbonImmutable::now(
            $this->businessDays->timezoneFor($request->user()->tenant_id, $request->attributes->get('branch_id'))
        )->toDateString();
    }

    protected function activeBranchId(Request $request): ?int
    {
        $branchId = $request->attributes->get('branch_id');

        return $branchId === null ? null : (int) $branchId;
    }

    /** @return array{id:int|null,name:string,code:string|null,is_all:bool} */
    protected function branchContext(Request $request): array
    {
        $branch = $request->attributes->get('branch');

        return [
            'id' => $branch?->id,
            'name' => $branch?->name
                ?? ($request->user()->hasRole(Roles::ADMIN) ? 'All branches' : 'All assigned branches'),
            'code' => $branch?->code,
            'is_all' => $branch === null,
        ];
    }

    /** No future date for this bulk type; leave and days off can be planned ahead. */
    protected function notAheadFor(Request $request, string $type): array
    {
        return $request->input('type') === $type ? ['before_or_equal:'.$this->localToday($request)] : [];
    }

    protected function pick(array $ids, ?int $branchId = null): Collection
    {
        return Employee::whereIn('id', $ids)
            ->when($branchId !== null, fn ($q) => $q->where(function ($branch) use ($branchId) {
                $branch->where('employees.branch_id', $branchId)
                    ->orWhereNull('employees.branch_id')
                    ->orWhereHas('branches', fn ($branches) => $branches->whereKey($branchId));
            }))
            ->orderBy('first_name')
            ->get();
    }

    protected function outcome(string $verb, array $done, array $skipped, string $why): JsonResponse
    {
        abort_if(! $done, 422, "No one was {$this->lower($verb)} — everyone selected had {$why}.");

        $message = count($done) === 1 ? "{$verb} {$done[0]}." : "{$verb} ".count($done).' employees.';
        if ($skipped) {
            $message .= ' Skipped ('.$why.'): '.implode(', ', $skipped).'.';
        }

        return response()->json(['message' => $message, 'data' => ['done' => $done, 'skipped' => $skipped]]);
    }

    private function lower(string $s): string
    {
        return mb_strtolower($s);
    }

    /** The shift, the business hours or a day off — whatever the day was measured against. */
    protected function schedulePayload(Attendance $a): array
    {
        $s = $this->attendance->schedule($a->tenant_id, $a->employee_id, $a->business_date->toDateString(), $a->branch_id);

        return [
            'source' => $s['source'],
            'starts_at' => $s['start']?->format('H:i'),
            'ends_at' => $s['end']?->format('H:i'),
            'hours' => round($s['full_minutes'] / 60, 2),
        ];
    }

    /** @return array<string, mixed> */
    protected function payload(Attendance $a, bool $full = false): array
    {
        $in = $a->clock_in ? CarbonImmutable::parse($a->clock_in) : null;
        $out = $a->clock_out ? CarbonImmutable::parse($a->clock_out) : null;
        $date = $a->business_date->toDateString();

        $data = [
            'id' => $a->id,
            'business_date' => $date,
            'employee' => $a->employee ? [
                'id' => $a->employee->id,
                'name' => $a->employee->name,
                'code' => $a->employee->code,
                'position' => $a->employee->position,
            ] : null,
            'branch' => $a->branch?->name,
            'shift' => $a->shift ? [
                'id' => $a->shift->id,
                'name' => $a->shift->name,
                'color' => $a->shift->color,
                'starts_at' => substr((string) $a->shift->starts_at, 0, 5),
                'ends_at' => substr((string) $a->shift->ends_at, 0, 5),
                'paid_hours' => $a->shift->paidHours(),
            ] : null,
            'schedule' => $this->schedulePayload($a),
            'clock_in' => $in?->format('H:i'),
            'clock_out' => $out?->format('H:i'),
            'clock_out_next_day' => $out && $out->toDateString() !== $date,
            'clock_in_method' => $a->clock_in_method,
            'clock_out_method' => $a->clock_out_method,
            'work_minutes' => $a->workedMinutes(),
            'break_minutes' => (int) $a->break_minutes,
            'late_minutes' => (int) $a->late_minutes,
            'early_leave_minutes' => (int) $a->early_leave_minutes,
            'overtime_minutes' => (int) ($a->overtime_minutes ?: round((float) $a->overtime_hours * 60)),
            'status' => $a->status,
            'notes' => $a->notes,
            'is_manual_entry' => (bool) $a->is_manual_entry,
        ];

        if ($full) {
            $data += [
                'edited_by' => $a->editor?->name,
                'edited_at' => BusinessDayService::localTime($a->edited_at),
                'created_at' => BusinessDayService::localTime($a->created_at),
            ];
        }

        return $data;
    }
}