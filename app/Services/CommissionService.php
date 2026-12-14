<?php

namespace App\Services;

use App\Models\Attendance;
use App\Models\Commission;
use App\Models\CommissionRule;
use App\Models\Delivery;
use App\Models\Employee;
use App\Models\Order;
use App\Models\PayrollRun;
use Carbon\CarbonImmutable;
use DateTimeInterface;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use RuntimeException;

/**
 * The commission ledger.
 *
 * Every commissionable event — a delivery handed over, an order paid, a shift's
 * sales, a monthly target beaten — becomes one row that snapshots the rate
 * used. Payroll then only has to add up the pending rows for the period, so
 * editing a rule can never rewrite what was already earned.
 *
 * An employee holds a LIST of rules (see CommissionRule), so one paid order can
 * pay a waiter twice: once for the order, once for the drinks on it. The rule
 * is therefore part of what makes a ledger row unique, alongside the event.
 *
 * Rows are only ever written by an event. There is no hand entry: if a row
 * exists, something actually happened, and a live rule said it earned money.
 *
 * Cancelling the source (a failed delivery, a voided order) SOFT-DELETES the
 * rows: the history stays, the money stops counting. Rows already paid by an
 * approved payroll run are never touched.
 */
class CommissionService
{
    /**
     * Record what one rule pays for one event, or null when nothing is earned.
     * Recording the same event against the same rule twice updates the row
     * rather than adding another, so a service that fires twice cannot pay
     * twice.
     */
    public function record(
        ?Employee $employee,
        Model $source,
        string $basis,
        int $basisAmount,
        ?string $date = null,
        ?int $branchId = null,
        ?string $notes = null,
        ?CommissionRule $rule = null,
    ): ?Commission {
        if (! $employee || ! $employee->is_active) {
            return null;
        }

        $date = $date
            ? CarbonImmutable::parse($date)->toDateString()
            : BusinessDayService::today();

        // The salary structure still decides WHETHER this person earns
        // commission at all; the rules decide what on.
        $salary = $employee->salaryOn($date);

        if (! $salary || ! $salary->isCommissionBased()) {
            return null;
        }

        $rule ??= $this->ruleFor($employee, $basis, $date);

        if (! $rule) {
            return null;
        }

        $amount = $rule->amountFor($basisAmount);

        if ($amount <= 0) {
            return null;
        }

        // Deleted rows are included: a delivery that failed and was then
        // completed should revive its row rather than leave two behind.
        $existing = Commission::withTrashed()
            ->where('commissionable_type', $source->getMorphClass())
            ->where('commissionable_id', $source->getKey())
            ->where('employee_id', $employee->id)
            ->where('commission_rule_id', $rule->id)
            ->first();

        // A row the payroll has already paid is history — leave it alone.
        if ($existing && $existing->isPaid()) {
            return $existing;
        }

        if ($existing?->trashed()) {
            $existing->restore();
        }

        $attributes = [
            'branch_id' => $branchId ?? $employee->branch_id,
            'salary_structure_id' => $salary->id,
            'commission_rule_id' => $rule->id,
            'category_id' => $rule->category_id,
            'basis' => $basis,
            'rate_type' => $rule->rate_type,
            'rate_applied' => (int) $rule->rate,
            'basis_amount' => max(0, $basisAmount),
            'amount' => $amount,
            'period_date' => $date,
            'status' => Commission::STATUS_PENDING,
            'notes' => $notes,
            'created_by' => auth()->id(),
        ];

        if ($existing) {
            $existing->fill($attributes)->save();

            return $existing;
        }

        return Commission::create($attributes + [
            'employee_id' => $employee->id,
            'commissionable_type' => $source->getMorphClass(),
            'commissionable_id' => $source->getKey(),
        ]);
    }

    /** The one rule for this basis that was live on the day, if any. */
    protected function ruleFor(Employee $employee, string $basis, string $date, ?int $categoryId = null): ?CommissionRule
    {
        return CommissionRule::where('employee_id', $employee->id)
            ->where('basis', $basis)
            ->where('category_id', $categoryId)
            ->activeOn($date)
            ->first();
    }

    public function recordEach(
        ?Employee $employee,
        Model $source,
        string $basis,
        int $basisAmount,
        ?string $date = null,
        ?int $branchId = null,
        ?string $notes = null,
    ): Collection {
        $rows = new Collection;

        if (! $employee) {
            return $rows;
        }

        $day = $date
            ? CarbonImmutable::parse($date)->toDateString()
            : BusinessDayService::today();

        $rules = CommissionRule::where('employee_id', $employee->id)
            ->where('basis', $basis)
            ->whereNull('category_id')
            ->activeOn($day)
            ->orderBy('id')
            ->get();

        foreach ($rules as $rule) {
            if ($row = $this->record($employee, $source, $basis, $basisAmount, $date, $branchId, $notes, $rule)) {
                $rows->push($row);
            }
        }

        return $rows;
    }

    /**
     * Every live rule of one kind — category rules come in sets, one per menu
     * category the person earns on.
     *
     * @return Collection<int, CommissionRule>
     */
    protected function rulesFor(Employee $employee, string $basis, string $date): Collection
    {
        return CommissionRule::with('category')
            ->where('employee_id', $employee->id)
            ->where('basis', $basis)
            ->activeOn($date)
            ->get();
    }

    /* ---- Deliveries -------------------------------------------------------- */

    /**
     * A delivery that reached the customer. The basis value is the order total,
     * so a percentage rate pays on what the run was worth. Every delivery rule
     * the rider holds pays its own row.
     *
     * @return Collection<int, Commission>
     */
    public function forDelivery(Delivery $delivery): Collection
    {
        $delivery->loadMissing(['rider.employee', 'order']);

        $date = $delivery->delivered_at ?? $delivery->created_at;

        return $this->recordEach(
            $delivery->rider?->employee,
            $delivery,
            CommissionRule::BASIS_DELIVERY,
            (int) ($delivery->order?->total ?? 0),
            $date?->toDateString(),
            $delivery->order?->branch_id,
        );
    }

    /* ---- Orders ------------------------------------------------------------ */

    /**
     * Everything a paid order earns: the order itself, and whatever categories
     * on it the server has a rule for.
     *
     * @return Collection<int, Commission>
     */
    public function forOrderPaid(Order $order): Collection
    {
        return $this->forOrder($order)->merge($this->forOrderCategories($order));
    }

    /**
     * An order that was paid, credited to the waiter who ran the table, or to
     * the cashier when nobody was assigned. Every per-order rule pays its own row.
     *
     * @return Collection<int, Commission>
     */
    public function forOrder(Order $order): Collection
    {
        $employee = $this->sellerOf($order);

        if (! $employee) {
            return new Collection;
        }

        return $this->recordEach(
            $employee,
            $order,
            CommissionRule::BASIS_ORDER,
            (int) $order->total,
            $this->orderDate($order),
            $order->branch_id,
        );
    }

    /**
     * The upsell incentive: a cut of what they sold from one menu category —
     * drinks, desserts — on this order. One row per category rule.
     *
     * @return Collection<int, Commission>
     */
    public function forOrderCategories(Order $order): Collection
    {
        $rows = new Collection;
        $employee = $this->sellerOf($order);

        if (! $employee) {
            return $rows;
        }

        $date = $this->orderDate($order);
        $rules = $this->rulesFor($employee, CommissionRule::BASIS_CATEGORY_SALES, $date)
            ->whereNotNull('category_id');

        if ($rules->isEmpty()) {
            return $rows;
        }

        $byCategory = $this->categoryTotals($order, $rules->pluck('category_id')->all());

        foreach ($rules as $rule) {
            $value = (int) ($byCategory[$rule->category_id] ?? 0);

            if ($value <= 0) {
                continue;
            }

            $row = $this->record(
                $employee,
                $order,
                CommissionRule::BASIS_CATEGORY_SALES,
                $value,
                $date,
                $order->branch_id,
                $rule->category?->name,
                $rule,
            );

            if ($row) {
                $rows->push($row);
            }
        }

        return $rows;
    }

    /**
     * What this order sold from each of the given categories, in paisa.
     *
     * @param  array<int, int>  $categoryIds
     * @return array<int, int>
     */
    protected function categoryTotals(Order $order, array $categoryIds): array
    {
        if ($categoryIds === []) {
            return [];
        }

        return $order->activeItems()
            ->join('menu_items', 'order_items.menu_item_id', '=', 'menu_items.id')
            ->whereIn('menu_items.category_id', $categoryIds)
            ->groupBy('menu_items.category_id')
            ->selectRaw('menu_items.category_id as category_id, SUM(order_items.line_total) as total')
            ->pluck('total', 'category_id')
            ->map(fn($t) => (int) $t)
            ->all();
    }

    /** Who served this order: the waiter, or the cashier when nobody was assigned. */
    protected function sellerOf(Order $order): ?Employee
    {
        $userId = $order->waiter_id ?? $order->cashier_id;

        return $userId ? Employee::where('user_id', $userId)->first() : null;
    }

    protected function orderDate(Order $order): ?string
    {
        return ($order->completed_at ?? $order->created_at)?->toDateString();
    }

    /* ---- Shifts ------------------------------------------------------------ */

    /**
     * Credit a finished shift with what that person sold during it. Called on
     * clock-out, when the window is finally known.
     */
    /** @return Collection<int, Commission> */
    public function recordShiftSales(Attendance $attendance): Collection
    {
        return $this->forShift($attendance, $this->shiftSales($attendance));
    }

    /**
     * What was rung up between clocking in and out, counting only completed
     * orders this person served or took the money for.
     */
    public function shiftSales(Attendance $attendance): int
    {
        $attendance->loadMissing('employee');

        $userId = $attendance->employee?->user_id;

        if (! $userId || ! $attendance->clock_in || ! $attendance->clock_out) {
            return 0;
        }

        return (int) Order::where('status', Order::STATUS_COMPLETED)
            ->whereBetween('completed_at', [$attendance->clock_in, $attendance->clock_out])
            ->where(fn($q) => $q->where('waiter_id', $userId)->orWhere('cashier_id', $userId))
            ->where('branch_id', $attendance->branch_id)
            ->sum('total');
    }

    /**
     * What someone sold during a shift, credited when they clock out. Every
     * shift-sales rule pays its own row.
     *
     * @return Collection<int, Commission>
     */
    public function forShift(Attendance $attendance, int $salesAmount): Collection
    {
        $attendance->loadMissing('employee');

        $date = $attendance->business_date;

        return $this->recordEach(
            $attendance->employee,
            $attendance,
            CommissionRule::BASIS_SHIFT_SALES,
            $salesAmount,
            $date instanceof DateTimeInterface ? $date->format('Y-m-d') : (string) $date,
            $attendance->branch_id,
        );
    }

    /* ---- Monthly target ---------------------------------------------------- */

    /**
     * The one rule that is not an event: a bonus for beating a sales target
     * over the whole period. It is worked out when payroll is calculated, and
     * hangs off the RUN, so rebuilding a draft updates the same row instead of
     * paying twice.
     */
    public function recordMonthlyTarget(PayrollRun $run, Employee $employee, string $start, string $end): Collection
    {
        $rows = new Collection;
        $rules = CommissionRule::where('employee_id', $employee->id)
            ->where('basis', CommissionRule::BASIS_MONTHLY_TARGET)
            ->whereNull('category_id')
            ->activeOn($end)
            ->whereNotNull('target_amount')
            ->orderBy('id')
            ->get();

        if ($rules->isEmpty()) {
            return $rows;
        }

        $sales = $this->periodSales($employee, $start, $end, $run->branch_id);

        foreach ($rules as $rule) {
        if ($sales < (int) $rule->target_amount) {
            // Missed this target: withdraw what an earlier calculation of
                // this run left for it — and only for it.
                Commission::where('commissionable_type', $run->getMorphClass())
                    ->where('commissionable_id', $run->getKey())
                    ->where('employee_id', $employee->id)
                    ->when($run->branch_id !== null, fn ($q) => $q->where(function ($branch) use ($run) {
                        $branch->where('branch_id', $run->branch_id)->orWhereNull('branch_id');
                    }))
                    ->where('commission_rule_id', $rule->id)
                    ->where('status', Commission::STATUS_PENDING)
                    ->get()
                    ->each->delete();

                continue;
            }

            $row = $this->record(
            $employee,
            $run,
            CommissionRule::BASIS_MONTHLY_TARGET,
            $sales,
            $end,
            $run->branch_id,
            'Target beaten',
            $rule,
        );

            if ($row) {
                $rows->push($row);
            }
        }

        return $rows;
    }

    /** Everything this person sold in a period, from the orders they served. */
    public function periodSales(Employee $employee, string $start, string $end, ?int $branchId = null): int
    {
        if (! $employee->user_id) {
            return 0;
        }

        return (int) Order::where('status', Order::STATUS_COMPLETED)
            ->whereBetween('completed_at', [$start . ' 00:00:00', $end . ' 23:59:59'])
            ->where(fn($q) => $q->where('waiter_id', $employee->user_id)->orWhere('cashier_id', $employee->user_id))
            ->when($branchId !== null, fn ($q) => $q->where('branch_id', $branchId))
            ->sum('total');
    }

    /* ---- Withdrawal -------------------------------------------------------- */

    /**
     * The source fell through. Pending rows for it are soft-deleted; paid ones
     * stay, because that money has already gone out on a payslip.
     *
     * @return int how many rows were deleted
     */
    public function cancelFor(Model $source, ?int $employeeId = null): int
    {
        $rows = Commission::where('commissionable_type', $source->getMorphClass())
            ->where('commissionable_id', $source->getKey())
            ->when($employeeId, fn($q, $id) => $q->where('employee_id', $id))
            ->where('status', Commission::STATUS_PENDING)
            ->get();

        foreach ($rows as $row) {
            $row->delete();
        }

        return $rows->count();
    }

    /**
     * Delete one row by hand — a soft delete, so the history survives. A row a
     * payroll run has already paid is locked: that money is gone.
     */
    public function remove(Commission $commission): void
    {
        if ($commission->isPaid()) {
            throw new RuntimeException('This commission was already paid by a payroll run and cannot be deleted.');
        }

        $commission->delete();
    }

    /* ---- Totals ------------------------------------------------------------ */

    /** Everything an employee has earned but not been paid in a period. */
    public function pendingTotal(int $employeeId, string $start, string $end, ?int $branchId = null): int
    {
        return (int) $this->pendingQuery($employeeId, $start, $end, $branchId)->sum('amount');
    }

    /**
     * The pending rows themselves, for a payslip's breakdown.
     *
     * @return Collection<int, Commission>
     */
    public function pendingFor(int $employeeId, string $start, string $end, ?int $branchId = null): Collection
    {
        return $this->pendingQuery($employeeId, $start, $end, $branchId)->orderBy('period_date')->get();
    }

    /** Earned inside the period and not yet attached to a payslip. */
    protected function pendingQuery(int $employeeId, string $start, string $end, ?int $branchId = null)
    {
        return Commission::where('employee_id', $employeeId)
            ->where('status', Commission::STATUS_PENDING)
            ->whereNull('payroll_line_id')
            ->whereBetween('period_date', [$start, $end])
            ->when($branchId !== null, fn ($q) => $q->where(function ($branch) use ($branchId) {
                $branch->where('branch_id', $branchId)->orWhereNull('branch_id');
            }));
    }
}
