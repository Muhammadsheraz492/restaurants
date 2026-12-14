<?php

namespace App\Services;

use App\Models\Attendance;
use App\Models\Commission;
use App\Models\Deduction;
use App\Models\Employee;
use App\Models\EmployeeSalaryComponent;
use App\Models\PayrollLine;
use App\Models\PayrollRun;
use App\Models\PayrollLineComponent;
use App\Models\PayrollSetting;
use App\Models\SalaryComponent;
use App\Models\SalaryStructure;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use RuntimeException;

/**
 * Builds, approves and pays payroll.
 *
 * A payslip is put together from four things:
 *   base pay      — from the salary structure and what attendance says was worked
 *   overtime      — the attendance overtime hours at the hourly rate × multiplier
 *   commission    — the pending rows in the commission ledger for the period
 *   deductions    — one-offs and recurring ones, then advance recovery
 *
 * Every figure is snapshotted onto the line — pay type, salary type, rates,
 * days, hours, the lot — because a salary structure is effective-dated and
 * staff leave: re-opening an old run must show what was actually paid, not what
 * today's rates would give.
 *
 * A draft run can be rebuilt as often as you like. Approving locks it, recovers
 * advances, marks its commission paid and writes the journal; after that only
 * "mark paid" remains.
 */
class PayrollService
{
    public function __construct(
        protected DocumentNumberService $numbers,
        protected LedgerService $ledger,
        protected CommissionService $commissions,
        protected AdvanceService $advances,
    ) {
    }

    /** Open a draft run and calculate every employee's line. */
    public function create(array $data): PayrollRun
    {
        return $this->numbers->locked(PayrollRun::class, fn () => DB::transaction(function () use ($data) {
            $selected = array_values(array_filter((array) ($data['employee_ids'] ?? [])));

            $type = $data['run_type'] ?? PayrollRun::TYPE_REGULAR;

            $this->assertNotAlreadyRun($type, $data['period_start'], $data['period_end'], $selected, null, $data['branch_id'] ?? null);
            $this->assertBonusAssigned($type, $data['period_start'], $data['period_end'], $selected, $data['branch_id'] ?? null);

            $run = PayrollRun::create([
                'branch_id' => $data['branch_id'] ?? null,
                'number' => $this->numbers->next(PayrollRun::class, 'PAY-'),
                'run_type' => $data['run_type'] ?? PayrollRun::TYPE_REGULAR,
                'period_start' => $data['period_start'],
                'period_end' => $data['period_end'],
                'status' => PayrollRun::STATUS_DRAFT,
                // Who this run pays is remembered, so recalculating rebuilds
                // the same people rather than whoever is active today.
                'target_scope' => $selected ? PayrollRun::SCOPE_SELECTED : PayrollRun::SCOPE_ALL,
                'employee_ids' => $selected ?: null,
                'advance_opt_outs' => array_values(array_filter((array) ($data['advance_opt_outs'] ?? []))) ?: null,
                'notes' => $data['notes'] ?? null,
                'created_by' => $data['created_by'] ?? null,
            ]);

            $this->calculate($run);

            return $run->fresh('lines');
        }));
    }

    /**
     * Change a draft: its period, its notes, or who is in it. The lines are
     * rebuilt straight away, so the run on screen always matches what it says.
     */
    public function updateDraft(PayrollRun $run, array $data): PayrollRun
    {
        if (! $run->isDraft()) {
            throw new RuntimeException('Only a draft payroll run can be changed.');
        }

        $selected = array_values(array_filter((array) ($data['employee_ids'] ?? [])));

        $type = $data['run_type'] ?? $run->run_type;
        $from = $data['period_start'] ?? $run->period_start->toDateString();
        $to = $data['period_end'] ?? $run->period_end->toDateString();

        $this->assertNotAlreadyRun($type, $from, $to, $selected, $run->id, $run->branch_id);
        $this->assertBonusAssigned($type, $from, $to, $selected, $run->branch_id);

        $run->update([
            'run_type' => $data['run_type'] ?? $run->run_type,
            'period_start' => $data['period_start'] ?? $run->period_start,
            'period_end' => $data['period_end'] ?? $run->period_end,
            'notes' => $data['notes'] ?? null,
            'target_scope' => $selected ? PayrollRun::SCOPE_SELECTED : PayrollRun::SCOPE_ALL,
            'employee_ids' => $selected ?: null,
            'advance_opt_outs' => array_values(array_filter((array) ($data['advance_opt_outs'] ?? []))) ?: null,
        ]);

        return $this->calculate($run->fresh());
    }

    /**
     * (Re)build the lines for a draft run. Safe to call repeatedly — the old
     * lines are discarded first, so correcting attendance and recalculating is
     * the normal workflow.
     */
    public function calculate(PayrollRun $run): PayrollRun
    {
        if (! $run->isDraft()) {
            throw new RuntimeException('Only a draft payroll run can be recalculated.');
        }

        return DB::transaction(function () use ($run) {
            // Whatever the previous lines recovered goes back first, or a run
            // calculated five times would take five instalments.
            $this->advances->reverseForLines($run->lines()->pluck('id')->all());

            $run->lines()->delete();

            $settings = PayrollSetting::forTenant($run->tenant_id, $run->branch_id);
            $start = CarbonImmutable::parse($run->period_start)->toDateString();
            $end = CarbonImmutable::parse($run->period_end)->toDateString();

            $employees = Employee::query()
                ->where(function ($q) use ($end) {
                    $q->whereNull('joining_date')
                        ->orWhereDate('joining_date', '<=', $end);
                })
                ->where(function ($q) use ($start) {
                    $q->whereNull('left_on')
                        ->orWhereDate('left_on', '>=', $start);
                })
                ->where(function ($q) use ($start) {
                    $q->where('is_active', true)
                        ->orWhere(function ($left) use ($start) {
                            $left->whereNotNull('left_on')
                                ->whereDate('left_on', '>=', $start);
                        });
                })
                ->when($run->branch_id, fn ($q, $id) => $q->where(function ($branch) use ($id) {
                    $branch->where('employees.branch_id', (int) $id)
                        ->orWhereNull('employees.branch_id')
                        ->orWhereHas('branches', fn ($branches) => $branches->whereKey((int) $id));
                }))
                // A run that named its people pays exactly those, even if
                // somebody has since been retired or hired.
                ->when(
                    $run->target_scope === PayrollRun::SCOPE_SELECTED,
                    fn ($q) => $q->whereIn('id', (array) $run->employee_ids),
                )
                ->orderBy('first_name')->orderBy('last_name')
                ->get();

            $gross = 0;
            $deductions = 0;
            $net = 0;

            foreach ($employees as $employee) {
                $line = $this->lineFor($run, $employee, $start, $end, $settings);

                if (! $line) {
                    continue;
                }

                $gross += (int) $line->gross_pay;
                $deductions += (int) $line->deductions + (int) $line->advance_recovered;
                $net += (int) $line->net_pay;
            }

            $run->update([
                'gross_total' => $gross,
                'deduction_total' => $deductions,
                'net_total' => $net,
            ]);

            return $run->fresh('lines');
        });
    }

    /** Calculate one employee's line, or null if they have no salary on file. */
    protected function lineFor(PayrollRun $run, Employee $employee, string $start, string $end, PayrollSetting $settings): ?PayrollLine
    {
        // Nobody is skipped for want of a salary structure. Somebody with none
        // on file still has attendance, commission, components and advances —
        // all of which belong on a payslip — so they are paid on a zero base
        // until a structure says otherwise.
        $salary = $employee->salaryFor($end) ?? $this->unsetSalary();

        if ($run->isBonus()) {
            return $this->bonusLine($run, $employee, $salary);
        }

        $attendance = Attendance::where('employee_id', $employee->id)
            ->whereBetween('business_date', [$start, $end])
            ->when($run->branch_id !== null, fn ($q) => $q->where(function ($branch) use ($run) {
                $branch->where('branch_id', $run->branch_id)->orWhereNull('branch_id');
            }))
            ->when($employee->joining_date, fn ($q) => $q->whereDate('business_date', '>=', $employee->joining_date))
            ->when($employee->left_on, fn ($q) => $q->whereDate('business_date', '<=', $employee->left_on))
            ->get();

        $days = $this->days($attendance, $settings);
        $employment = $this->employmentDays($employee, $start, $end);

        if ($employment['employed'] <= 0) {
            return null;
        }

        $hoursWorked = round((float) $attendance->sum('hours_worked'), 2);
        $overtimeHours = round((float) $attendance->sum('overtime_hours'), 2);
        // Paid on the exact minutes; the 2-decimal hours are for display.
        $overtimeMinutes = (int) $attendance->sum(fn (Attendance $a) => $a->overtime_minutes ?: (int) round((float) $a->overtime_hours * 60));

        $workingDays = (int) $settings->working_days_per_month;
        $hoursPerDay = max(0.01, (float) $settings->working_hours_per_day);

        // The rates this payslip was worked out at, saved alongside the money
        // so the payslip can always explain itself.
        [$baseRate, $hourlyRate] = $this->rates($salary, $workingDays, $hoursPerDay);

        $basePay = $this->basePay(
            $salary,
            $days,
            $hoursWorked,
            $baseRate,
            $hourlyRate,
            $workingDays,
        );

        $lineNotes = null;

        // Commission-only staff have no hourly rate to pay overtime at; their
        // earnings are the ledger.
        $multiplier = (float) $settings->overtime_multiplier;
        $overtimePay = $settings->pay_overtime && ! $salary->isPureCommission()
            ? (int) round($overtimeMinutes / 60 * $hourlyRate * $multiplier)
            : 0;

        // A monthly-target bonus is the one rule no event can record — it is
        // only knowable once the whole period is in. Worked out first, so the
        // total below picks it up.
        if ($salary->isCommissionBased()) {
            $this->commissions->recordMonthlyTarget($run, $employee, $start, $end);
        }

        // Whatever the ledger holds gets paid. A row only exists because a live
        // rule earned it at the time, so a structure that has since changed —
        // or gone missing — must not strand money somebody already worked for.
        $commissionPay = $this->commissions->pendingTotal($employee->id, $start, $end, $run->branch_id);

        // Allowances, bonuses and standing deductions. A percentage one is
        // worked out on the base pay this payslip actually earned.
        $components = $this->componentsFor($employee, $basePay, $start, $end, $run->branch_id);
        $earningsTotal = (int) $components->where('type', SalaryComponent::TYPE_EARNING)->sum('amount');
        $componentDeductions = (int) $components->where('type', SalaryComponent::TYPE_DEDUCTION)->sum('amount');

        $grossPay = $basePay + $overtimePay + $commissionPay + $earningsTotal;

        // A commission-only structure can promise a floor. If the month was
        // thin, the difference is topped up.
        $topup = 0;
        $minimum = (int) $salary->minimum_guaranteed;

        if ($salary->isPureCommission() && $minimum > 0 && $grossPay < $minimum) {
            $topup = $minimum - $grossPay;
            $grossPay = $minimum;
        }

        // Deductions: the component ones, plus whatever the old deductions
        // table still holds (one-offs dated inside the period and every active
        // recurring one) until those are migrated across.
        $deductionTotal = $componentDeductions + (int) Deduction::where('employee_id', $employee->id)
            ->where('is_active', true)
            ->where(function ($q) use ($start, $end) {
                $q->where('is_recurring', true)
                    ->orWhereBetween('effective_on', [$start, $end]);
            })
            ->sum('amount');

        // Recover outstanding advances, but never more than the pay left.
        $advanceRecovered = 0;

        if ($settings->recover_advances && $run->recoversAdvanceFor($employee->id)) {
            // A loan on instalments gives up one instalment, not the lot.
            $advanceRecovered = $this->advances->dueFor(
                $employee->id,
                $end,
                max(0, $grossPay - $deductionTotal),
                $run->branch_id,
            );
        }

        $netPay = max(0, $grossPay - $deductionTotal - $advanceRecovered);

        $line = $run->lines()->create([
            'tenant_id' => $run->tenant_id,
            'employee_id' => $employee->id,
            'employee_name' => $employee->name,
            'pay_type' => $salary->pay_type,
            'salary_type' => $salary->salary_type,
            'working_days' => $workingDays,
            'days_worked' => $days['worked'],
            'days_absent' => $days['absent'],
            'days_leave' => $days['leave'],
            'days_off' => $days['off'],
            'hours_worked' => $hoursWorked,
            'overtime_hours' => $overtimeHours,
            'base_pay' => $basePay,
            'base_rate' => $baseRate,
            'hourly_rate' => $hourlyRate,
            'allowances' => 0,
            'overtime_pay' => $overtimePay,
            'overtime_multiplier' => $overtimePay > 0 ? $multiplier : 0,
            'commission_pay' => $commissionPay,
            'earnings_total' => $earningsTotal,
            'deductions_total' => $componentDeductions,
            'minimum_topup' => $topup,
            'gross_pay' => $grossPay,
            'advance_recovered' => $advanceRecovered,
            'deductions' => $deductionTotal,
            'net_pay' => $netPay,
            'notes' => $lineNotes,
        ]);

        // Copied onto the payslip, so renaming or deleting a component later
        // never changes what this one says was paid.
        foreach ($components as $c) {
            PayrollLineComponent::create([
                'tenant_id' => $run->tenant_id,
                'payroll_line_id' => $line->id,
                'salary_component_id' => $c['salary_component_id'],
                'name' => $c['name'],
                'type' => $c['type'],
                'calc_type' => $c['calc_type'],
                'value' => $c['value'],
                'amount' => $c['amount'],
            ]);
        }

        return $line;
    }

    /**
     * The earnings and deductions assigned to this person for the period.
     *
     * Earnings are NOT pro-rated by attendance: an allowance is a monthly
     * promise, and only base pay is cut when somebody is absent. A percentage
     * component is a share of the base pay actually earned, so it moves with
     * the salary rather than with the days.
     *
     * @return Collection<int, array<string, mixed>>
     */
    protected function componentsFor(Employee $employee, int $basePay, string $start, string $end, ?int $branchId = null): Collection
    {
        // Components are an extra, never a requirement: payroll runs exactly as
        // it did before if nothing is assigned, or if the tables are not there.
        if (! Schema::hasTable('employee_salary_components')) {
            return new Collection;
        }

        return EmployeeSalaryComponent::with('component')
            ->where('employee_id', $employee->id)
            ->when($branchId !== null, fn ($q) => $q->where(function ($branch) use ($branchId) {
                $branch->where('branch_id', $branchId)->orWhereNull('branch_id');
            }))
            ->forPeriod($start, $end)
            ->get()
            ->when($branchId !== null, fn ($rows) => $rows
                ->groupBy('salary_component_id')
                ->map(fn ($assignments) => $assignments->sortByDesc(fn (EmployeeSalaryComponent $a) => (int) $a->branch_id === $branchId)->first())
                ->values())
            ->filter(fn (EmployeeSalaryComponent $a) => $a->component && $a->component->is_active)
            ->map(fn (EmployeeSalaryComponent $a) => [
                'salary_component_id' => $a->salary_component_id,
                'name' => $a->component->name,
                'type' => $a->component->type,
                'calc_type' => $a->calc_type,
                'value' => (int) $a->value,
                'amount' => $a->amountOn($basePay),
            ])
            ->filter(fn (array $c) => $c['amount'] > 0)
            ->values();
    }

    /**
     * A bonus run pays the Bonus component, so everybody in it needs one.
     *
     * Refusing here rather than quietly dropping them is deliberate: a bonus
     * run that pays nine of ten people looks finished, and the tenth finds out
     * on payday.
     *
     * @param  array<int, int>  $employeeIds
     */
    protected function assertBonusAssigned(string $type, string $start, string $end, array $employeeIds, ?int $branchId = null): void
    {
        if ($type !== PayrollRun::TYPE_BONUS || $employeeIds === []) {
            return;
        }

        $assigned = EmployeeSalaryComponent::whereIn('employee_id', $employeeIds)
            ->where('salary_component_id', SalaryComponent::bonus(app(\App\Support\TenantContext::class)->id(), $branchId)->id)
            ->when($branchId !== null, fn ($q) => $q->where(function ($branch) use ($branchId) {
                $branch->where('branch_id', $branchId)->orWhereNull('branch_id');
            }))
            ->forPeriod($start, $end)
            ->where('value', '>', 0)
            ->pluck('employee_id')
            ->flip();

        $missing = Employee::whereIn('id', $employeeIds)
            ->get()
            ->reject(fn (Employee $e) => $assigned->has($e->id))
            ->pluck('name');

        if ($missing->isEmpty()) {
            return;
        }

        throw new RuntimeException(sprintf(
            '%s %s no Bonus component. Assign it under Salary components — that amount is what the run pays.',
            $missing->count() > 3 ? $missing->take(3)->implode(', ').' and '.($missing->count() - 3).' others have' : $missing->implode(', '),
            $missing->count() === 1 ? 'has' : 'have',
        ));
    }

    /**
     * Refuse a second run of the same kind over the same days for the same
     * people. Paying a month twice is the one payroll mistake nobody notices
     * until the money has gone, so it is blocked rather than warned about.
     *
     * A cancelled run does not count, and a bonus run never clashes with a
     * salary run — they are different money.
     *
     * @param  array<int, int>  $employeeIds
     */
    protected function assertNotAlreadyRun(string $type, string $start, string $end, array $employeeIds, ?int $ignoreId = null, ?int $branchId = null): void
    {
        $clashes = PayrollRun::where('run_type', $type)
            ->where('status', '!=', PayrollRun::STATUS_CANCELLED)
            ->when($ignoreId, fn ($q, $id) => $q->whereKeyNot($id))
            ->whereDate('period_start', '<=', $end)
            ->whereDate('period_end', '>=', $start)
            ->when($branchId !== null, fn ($q) => $q->where(function ($branch) use ($branchId) {
                $branch->where('branch_id', $branchId)->orWhereNull('branch_id');
            }))
            ->with('lines:id,payroll_run_id,employee_id,employee_name')
            ->get();

        foreach ($clashes as $clash) {
            $paid = $clash->lines->pluck('employee_name', 'employee_id');

            // No selection means everybody, so any overlap at all is a clash.
            $overlap = $employeeIds === []
                ? $paid
                : $paid->filter(fn ($name, $id) => in_array((int) $id, $employeeIds, true));

            if ($overlap->isEmpty()) {
                continue;
            }

            throw new RuntimeException(sprintf(
                '%s (%s) already covers this period for %s. Open that run instead, or change the dates.',
                $clash->number,
                strtolower(PayrollRun::typeLabels()[$type] ?? $type),
                $overlap->count() > 3
                    ? $overlap->take(3)->implode(', ').' and '.($overlap->count() - 3).' more'
                    : $overlap->implode(', '),
            ));
        }
    }

    /**
     * What somebody with no salary structure is paid against: nothing per
     * month, but everything else on the payslip still applies. It is never
     * saved — it only gives the calculation something to read.
     */
    protected function unsetSalary(): SalaryStructure
    {
        return new SalaryStructure([
            'pay_type' => SalaryStructure::PAY_MONTHLY,
            'salary_type' => SalaryStructure::SALARY_FIXED,
            'base_amount' => 0,
        ]);
    }

    /**
     * A bonus run pays one amount and nothing else: no attendance, no
     * commission, no components, and no advance recovery — an Eid payout is
     * not the month's wages and should not be eaten by a loan.
     */
    protected function bonusLine(PayrollRun $run, Employee $employee, SalaryStructure $salary): ?PayrollLine
    {
        // What their Bonus component is worth. The amount is never typed into
        // the run: it is assigned like any other component, so the same figure
        // shows on the employee's page, on the payslip and in the catalogue.
        $amount = $this->standingBonus($employee, $run);

        if ($amount <= 0) {
            return null;
        }

        $line = $run->lines()->create([
            'tenant_id' => $run->tenant_id,
            'employee_id' => $employee->id,
            'employee_name' => $employee->name,
            'pay_type' => $salary->pay_type,
            'salary_type' => $salary->salary_type,
            'base_pay' => 0,
            'earnings_total' => $amount,
            'gross_pay' => $amount,
            'deductions' => 0,
            'advance_recovered' => 0,
            'net_pay' => $amount,
            'notes' => 'Bonus',
        ]);

        // Named on the payslip, through the tenant's Bonus component.
        PayrollLineComponent::create([
            'tenant_id' => $run->tenant_id,
            'payroll_line_id' => $line->id,
            'salary_component_id' => SalaryComponent::bonus($run->tenant_id, $run->branch_id)->id,
            'name' => 'Bonus',
            'type' => SalaryComponent::TYPE_EARNING,
            'calc_type' => EmployeeSalaryComponent::CALC_FIXED,
            'value' => $amount,
            'amount' => $amount,
        ]);

        return $line;
    }

    /**
     * What somebody's Bonus component is worth for this period — the whole of
     * what a bonus run pays them.
     */
    protected function standingBonus(Employee $employee, PayrollRun $run): int
    {
        if (! Schema::hasTable('employee_salary_components')) {
            return 0;
        }

        $assignment = EmployeeSalaryComponent::where('employee_id', $employee->id)
            ->where('salary_component_id', SalaryComponent::bonus($run->tenant_id, $run->branch_id)->id)
            ->when($run->branch_id !== null, fn ($q) => $q->where(function ($branch) use ($run) {
                $branch->where('branch_id', $run->branch_id)->orWhereNull('branch_id');
            }))
            ->when($run->branch_id !== null, fn ($q) => $q->orderByRaw('branch_id = ? desc', [$run->branch_id]))
            ->forPeriod($run->period_start->toDateString(), $run->period_end->toDateString())
            ->first();

        // A percentage bonus is a share of the base pay on file.
        return $assignment
            ? $assignment->amountOn((int) ($employee->salaryFor($run->period_end->toDateString())?->base_amount ?? 0))
            : 0;
    }

    /**
     * Split the period's attendance into the day counts a payslip shows.
     *
     * `payable` is what base pay is worked out from: a full day for present,
     * late and incomplete, half for a half day, and leave or rostered days off
     * only when the settings say those are paid.
     *
     * @param  Collection<int, Attendance>  $attendance
     * @return array{worked: float, absent: float, leave: float, off: float, payable: float}
     */
    protected function days(Collection $attendance, PayrollSetting $settings): array
    {
        $count = fn (string ...$statuses) => $attendance->whereIn('status', $statuses)->count();

        $full = $count(Attendance::STATUS_PRESENT, Attendance::STATUS_LATE, Attendance::STATUS_INCOMPLETE);
        $half = $count(Attendance::STATUS_HALF_DAY);
        $leave = $count(Attendance::STATUS_LEAVE);
        $off = $count(Attendance::STATUS_DAY_OFF);
        $absent = $count(Attendance::STATUS_ABSENT);

        $worked = $full + ($half * 0.5);
        $payable = $worked
            + ($settings->pay_leave_days ? $leave : 0)
            + ($settings->pay_day_off_days ? $off : 0);

        return [
            'worked' => round($worked, 2),
            'absent' => (float) $absent,
            'leave' => (float) $leave,
            'off' => (float) $off,
            'payable' => round($payable, 2),
        ];
    }

    /** Calendar days the employee was employed within the run's period. */
    protected function employmentDays(Employee $employee, string $start, string $end): array
    {
        $periodStart = CarbonImmutable::parse($start);
        $periodEnd = CarbonImmutable::parse($end);
        $employmentStart = $employee->joining_date
            ? CarbonImmutable::parse($employee->joining_date->toDateString())
            : $periodStart;
        $employmentEnd = $employee->left_on
            ? CarbonImmutable::parse($employee->left_on->toDateString())
            : $periodEnd;

        $overlapStart = $employmentStart->greaterThan($periodStart) ? $employmentStart : $periodStart;
        $overlapEnd = $employmentEnd->lessThan($periodEnd) ? $employmentEnd : $periodEnd;

        return [
            'period' => $periodStart->diffInDays($periodEnd) + 1,
            'employed' => $overlapStart->greaterThan($overlapEnd)
                ? 0
                : $overlapStart->diffInDays($overlapEnd) + 1,
        ];
    }

    /**
     * The day rate and hour rate behind a structure, whichever way it is
     * quoted. A monthly salary is divided by the working days in a month, not
     * by the calendar, so a 30-day month is not cheaper than a 28-day one.
     *
     * @return array{0: int, 1: int}
     */
    protected function rates(SalaryStructure $salary, int $workingDays, float $hoursPerDay): array
    {
        $amount = (int) $salary->base_amount;

        return match ($salary->pay_type) {
            SalaryStructure::PAY_DAILY => [$amount, (int) round($amount / $hoursPerDay)],
            SalaryStructure::PAY_HOURLY => [(int) round($amount * $hoursPerDay), $amount],
            default => [
                $dayRate = (int) round($amount / max(1, $workingDays)),
                (int) round($dayRate / $hoursPerDay),
            ],
        };
    }

    /**
     * Base pay for the period. Commission-only structures have none — their
     * money comes from the ledger and, if it falls short, the guarantee.
     *
     * A monthly salary pays the days that were actually paid for — worked,
     * plus leave and days off when the settings pay them — at the day rate,
     * never more than the monthly amount. A day with no attendance recorded
     * is not paid, so the payslip's "Days paid" and the money always agree.
     */
    protected function basePay(
        SalaryStructure $salary,
        array $days,
        float $hoursWorked,
        int $baseRate,
        int $hourlyRate,
        int $workingDays = 26,
    ): int
    {
        if ($salary->isPureCommission()) {
            return 0;
        }

        return match ($salary->pay_type) {
            SalaryStructure::PAY_DAILY => (int) round($baseRate * $days['payable']),
            SalaryStructure::PAY_HOURLY => (int) round($hourlyRate * $hoursWorked),
            default => min((int) $salary->base_amount, (int) round((int) $salary->base_amount * $days['payable'] / max(1, $workingDays)),
            ),
        };
    }

    /**
     * Approve the run: lock it, recover the advances, mark its commission paid,
     * and write the double-entry journal (payroll expense debited, wages
     * payable credited).
     */
    public function approve(PayrollRun $run, ?int $userId = null): PayrollRun
    {
        return DB::transaction(function () use ($run, $userId) {
            $run = PayrollRun::whereKey($run->getKey())->lockForUpdate()->firstOrFail();

        if (! $run->isDraft()) {
            throw new RuntimeException('This payroll run has already been approved.');
        }

        if ($run->lines()->count() === 0) {
            throw new RuntimeException('There is nothing to approve — calculate the run first.');
        }

            $settings = PayrollSetting::forTenant($run->tenant_id, $run->branch_id);
            $start = CarbonImmutable::parse($run->period_start)->toDateString();
            $end = CarbonImmutable::parse($run->period_end)->toDateString();

            foreach ($run->lines as $line) {
                $this->advances->recoverForLine($line, $end);
                $this->settleCommissions($line, $start, $end);

                // Deductions can outrun the pay. Rather than a negative
                // payslip, the shortfall becomes an advance and comes back out
                // of the next run.
                if ($settings->auto_advance) {
                    $this->advances->carryShortfall($line, $run, $userId);
                }
            }

            $run->update([
                'status' => PayrollRun::STATUS_APPROVED,
                'posted_at' => now(),
                'posted_by' => $userId,
            ]);

            // Only an accrual books the cost at approval. Left off — the
            // default — nothing hits the books until the money is actually
            // paid, which is how a cash payroll reads.
            if ($settings->post_on_approval) {
                $this->ledger->postPayroll($run->fresh('lines'), $userId);
            }

            return $run->fresh('lines');
        });
    }

    /** The old name for approving a run. */
    public function post(PayrollRun $run, ?int $userId = null): PayrollRun
    {
        return $this->approve($run, $userId);
    }

    /** The money has left: an approved run becomes paid. */
    public function markPaid(PayrollRun $run, ?int $userId = null, ?string $method = null): PayrollRun
    {
        $run = DB::transaction(function () use ($run, $userId) {
            $run = PayrollRun::whereKey($run->getKey())->lockForUpdate()->firstOrFail();

        if (! $run->isApproved()) {
            throw new RuntimeException('Only an approved payroll run can be marked paid.');
        }

        $run->update([
            'status' => PayrollRun::STATUS_PAID,
            'paid_at' => now(),
            'paid_by' => $userId,
        ]);
            return $run;
        });

        // What gets written depends on whether approval already accrued it:
        // settle the payable, or book the whole cost against the cash going
        // out. Logged rather than thrown — the run IS paid either way, and a
        // chart of accounts that is not set up must not undo that.
        $settings = PayrollSetting::forTenant($run->tenant_id, $run->branch_id);

        try {
            $settings->post_on_approval
                ? $this->ledger->postPayrollPayment($run->fresh('lines'), $method, $userId)
                : $this->ledger->postPayrollCash($run->fresh('lines'), $method, $userId);
        } catch (\Throwable $e) {
            Log::error('Payroll payment posting failed', [
                'payroll_run_id' => $run->id,
                'error' => $e->getMessage(),
            ]);
        }

        return $run->fresh('lines');
    }

    /** Abandon a draft. An approved run has hit the ledger and stays. */
    public function cancel(PayrollRun $run): PayrollRun
    {
        if (! $run->isDraft()) {
            throw new RuntimeException('Only a draft payroll run can be cancelled.');
        }

        $run->lines()->delete();
        $run->update([
            'status' => PayrollRun::STATUS_CANCELLED,
            'gross_total' => 0,
            'deduction_total' => 0,
            'net_total' => 0,
        ]);

        return $run->fresh();
    }

    /**
     * Attach the commission this payslip paid for, so the same earnings can
     * never be picked up by a second run.
     */
    protected function settleCommissions(PayrollLine $line, string $start, string $end): void
    {
        if ((int) $line->commission_pay <= 0) {
            return;
        }

        Commission::where('employee_id', $line->employee_id)
            ->where('status', Commission::STATUS_PENDING)
            ->whereNull('payroll_line_id')
            ->whereBetween('period_date', [$start, $end])
            ->when($line->run?->branch_id !== null, fn ($q) => $q->where(function ($branch) use ($line) {
                $branch->where('branch_id', $line->run->branch_id)->orWhereNull('branch_id');
            }))
            ->update([
                'status' => Commission::STATUS_PAID,
                'payroll_line_id' => $line->id,
            ]);
    }

}