<?php

namespace App\Http\Controllers\Api\V1\Hr;

use App\Services\BusinessDayService;
use App\Http\Controllers\Controller;
use App\Models\Advance;
use App\Models\Commission;
use App\Models\Employee;
use App\Models\EmployeeSalaryComponent;
use App\Models\PayrollLine;
use App\Models\PayrollLineComponent;
use App\Models\PayrollRun;
use App\Models\PayrollSetting;
use App\Models\SalaryComponent;
use App\Services\LedgerService;
use App\Services\PayrollService;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use RuntimeException;
use App\Support\Roles;

/**
 * Payroll runs. A draft can be recalculated as often as needed; approving locks
 * it, recovers advances, marks its commission paid and writes the journal;
 * after that only marking it paid remains.
 */
class PayrollController extends Controller
{
    public function __construct(
        protected PayrollService $payroll,
        protected LedgerService $ledger,
    ) {
    }

    public function index(Request $request): JsonResponse
    {
        $query = PayrollRun::with(['branch:id,name'])->withCount('lines')->latest('period_end');

        if ($status = $request->query('status')) {
            $query->where('status', $status);
        }

        $runs = $query->limit(100)->get();

        return response()->json([
            'data' => $runs->map(fn (PayrollRun $r) => $this->summary($r)),
            'meta' => [
                'statuses' => PayrollRun::statusLabels(),
                'types' => PayrollRun::typeLabels(),
                'branch' => $this->branchContext($request),
                'totals' => [
                    'runs' => $runs->count(),
                    'drafts' => $runs->where('status', PayrollRun::STATUS_DRAFT)->count(),
                    'net_total' => (int) $runs->filter(fn (PayrollRun $r) => $r->isPaid())->sum('net_total'),
                    'unpaid_total' => (int) $runs->whereIn('status', [PayrollRun::STATUS_APPROVED, PayrollRun::STATUS_POSTED])->sum('net_total'),
                ],
            ],
        ]);
    }

    public function show(PayrollRun $payrollRun): JsonResponse
    {
        return response()->json(['data' => $this->payload($payrollRun)]);
    }

    public function store(Request $request): JsonResponse
    {
        $data = $request->validate([
            'period_start' => ['required', 'date'],
            'period_end' => ['required', 'date', 'after_or_equal:period_start'],
            'notes' => ['nullable', 'string', 'max:255'],
            // Empty means everybody active, which is what a quick run wants.
            'run_type' => ['nullable', Rule::in(array_keys(PayrollRun::typeLabels()))],
            'employee_ids' => ['nullable', 'array'],
            'employee_ids.*' => ['integer', Rule::exists('employees', 'id')->where('tenant_id', $request->user()->tenant_id)],
            'advance_opt_outs' => ['nullable', 'array'],
            'advance_opt_outs.*' => ['integer'],
        ]);
        $this->assertEmployeesBelongToBranch($request, (array) ($data['employee_ids'] ?? []));

        try {
            $run = $this->payroll->create($data + [
                'branch_id' => $request->attributes->get('branch_id'),
                'created_by' => $request->user()->id,
            ]);
        } catch (RuntimeException $e) {
            // A run that would pay the same period twice is refused, not 500.
            abort(422, $e->getMessage());
        }

        return response()->json(['data' => $this->payload($run)], 201);
    }

    /** Change a draft — the period, the notes, or who is in it. */
    public function update(Request $request, PayrollRun $payrollRun): JsonResponse
    {
        $data = $request->validate([
            'period_start' => ['required', 'date'],
            'period_end' => ['required', 'date', 'after_or_equal:period_start'],
            'notes' => ['nullable', 'string', 'max:255'],
            'run_type' => ['nullable', Rule::in(array_keys(PayrollRun::typeLabels()))],
            'employee_ids' => ['nullable', 'array'],
            'employee_ids.*' => ['integer', Rule::exists('employees', 'id')->where('tenant_id', $request->user()->tenant_id)],
            'advance_opt_outs' => ['nullable', 'array'],
            'advance_opt_outs.*' => ['integer'],
        ]);
        $this->assertEmployeesBelongToBranch($request, (array) ($data['employee_ids'] ?? []));

        return $this->attempt(fn () => $this->payroll->updateDraft($payrollRun, $data));
    }

    /**
     * Who can be put in a run, and what the screen needs to decide: their base
     * pay, what they still owe, and whether an approved run already covered
     * this period.
     */
    public function candidates(Request $request): JsonResponse
    {
        $request->validate([
            'period_start' => ['required', 'date'],
            'period_end' => ['required', 'date', 'after_or_equal:period_start'],
        ]);

        $start = CarbonImmutable::parse($request->query('period_start'))->toDateString();
        $end = CarbonImmutable::parse($request->query('period_end'))->toDateString();

        $employees = Employee::where('is_active', true)
            ->when($request->attributes->get('branch_id'), fn ($q, $id) => $q->where(function ($branch) use ($id) {
                $branch->where('employees.branch_id', (int) $id)
                    ->orWhereNull('employees.branch_id')
                    ->orWhereHas('branches', fn ($branches) => $branches->whereKey((int) $id));
            }))
            ->orderBy('first_name')->orderBy('last_name')
            ->get();

        // Anyone already paid for an overlapping period, so the screen can warn
        // instead of quietly paying twice.
        $branchId = $request->attributes->get('branch_id');
        $alreadyPaid = PayrollLine::whereHas('run', function ($q) use ($start, $end, $branchId) { $q
            ->whereIn('status', [PayrollRun::STATUS_APPROVED, PayrollRun::STATUS_POSTED, PayrollRun::STATUS_PAID])
            ->where('period_start', '<=', $end)
            ->where('period_end', '>=', $start)
            ->when($branchId !== null, fn ($run) => $run->where(function ($branch) use ($branchId) {
                $branch->where('branch_id', $branchId)->orWhereNull('branch_id');
            }));
        })
            ->pluck('employee_id')
            ->unique()
            ->flip();

        $outstanding = Advance::whereIn('employee_id', $employees->pluck('id'))
            ->where('status', Advance::STATUS_OUTSTANDING)
            ->get()
            ->groupBy('employee_id')
            ->map(fn ($rows) => (int) $rows->sum(fn (Advance $a) => $a->outstanding()));

        // A standing Bonus component is what a bonus run should start from.
        $bonuses = EmployeeSalaryComponent::where('salary_component_id', SalaryComponent::bonus($request->user()->tenant_id, $branchId)->id)
            ->when($branchId !== null, fn ($q) => $q->where(function ($branch) use ($branchId) {
                $branch->where('branch_id', $branchId)->orWhereNull('branch_id');
            }))
            ->when($branchId !== null, fn ($q) => $q->orderByRaw('branch_id = ? desc', [$branchId]))
            ->forPeriod($start, $end)
            ->pluck('value', 'employee_id');

        $rows = $employees->map(function (Employee $e) use ($end, $alreadyPaid, $outstanding, $bonuses) {
            $salary = $e->salaryFor($end);

            return [
                'id' => $e->id,
                'name' => $e->name,
                'position' => $e->position,
                'pay_type' => $salary?->pay_type,
                'salary_type' => $salary?->salary_type,
                'base_amount' => (int) ($salary?->base_amount ?? 0),
                // Informational only: without one there is simply no base pay.
                'has_salary' => (bool) $salary,
                'outstanding_advance' => (int) ($outstanding[$e->id] ?? 0),
                'standing_bonus' => (int) ($bonuses[$e->id] ?? 0),
                'already_paid' => $alreadyPaid->has($e->id),
            ];
        });

        return response()->json([
            'data' => $rows->all(),
            'meta' => [
                'period_start' => $start,
                'period_end' => $end,
                'totals' => [
                    'employees' => $rows->count(),
                    'without_salary' => $rows->where('has_salary', false)->count(),
                    'already_paid' => $rows->where('already_paid', true)->count(),
                    'base_total' => (int) $rows->sum('base_amount'),
                ],
            ],
        ]);
    }

    /** Rebuild a draft after attendance, salaries or commission were corrected. */
    public function recalculate(PayrollRun $payrollRun): JsonResponse
    {
        return $this->attempt(fn () => $this->payroll->calculate($payrollRun));
    }

    public function approve(Request $request, PayrollRun $payrollRun): JsonResponse
    {
        return $this->attempt(fn () => $this->payroll->approve($payrollRun, $request->user()->id));
    }

    /**
     * Mark an approved run as paid out. The method decides which account the
     * money leaves: anything bank-like posts against the bank, the rest cash.
     */
    public function markPaid(Request $request, PayrollRun $payrollRun): JsonResponse
    {
        $data = $request->validate([
            'payment_method' => ['nullable', 'string', 'max:30'],
        ]);

        // Salaries paid in cash come out of Cash in Hand.
        if ($payrollRun->isApproved()) {
            $this->ledger->assertCashCovers(
                $this->ledger->cashAccountFor($data['payment_method'] ?? null),
                (int) $payrollRun->net_total,
                $request->boolean('confirm_overdraw'),
                $request->user()->id,
                'payroll '.$payrollRun->number,
            );
        }

        return $this->attempt(fn () => $this->payroll->markPaid(
            $payrollRun,
            $request->user()->id,
            $data['payment_method'] ?? null,
        ));
    }

    public function cancel(PayrollRun $payrollRun): JsonResponse
    {
        return $this->attempt(fn () => $this->payroll->cancel($payrollRun));
    }

    public function destroy(PayrollRun $payrollRun): JsonResponse
    {
        abort_unless($payrollRun->isDraft(), 422, 'Only a draft payroll run can be deleted.');

        $payrollRun->delete();

        return response()->json(['message' => 'Draft payroll run deleted.']);
    }

    /** One person's payslip, with the commission that made it up. */
    public function payslip(PayrollRun $payrollRun, PayrollLine $line): JsonResponse
    {
        abort_unless((int) $line->payroll_run_id === (int) $payrollRun->id, 404);

        $commissions = Commission::with('commissionable')
            ->where('payroll_line_id', $line->id)
            ->orderBy('period_date')
            ->get();

        $components = $line->components()->orderBy('type')->orderBy('id')->get();

        return response()->json([
            'data' => [
                'run' => $this->summary($payrollRun),
                'line' => $this->line($line),
                'commissions' => $commissions->map(fn (Commission $c) => $this->commission($c))->all(),
                // Snapshotted at the time, so an old payslip still explains
                // itself after a component is renamed.
                'components' => $components->map(fn (PayrollLineComponent $c) => [
                    'id' => $c->id,
                    'name' => $c->name,
                    'type' => $c->type,
                    'calc_type' => $c->calc_type,
                    'value' => (int) $c->value,
                    'amount' => (int) $c->amount,
                ])->all(),
            ],
        ]);
    }

    /* ---- Settings --------------------------------------------------------- */

    public function settings(Request $request): JsonResponse
    {
        return response()->json(['data' => $this->settingsPayload($request)]);
    }

    public function updateSettings(Request $request): JsonResponse
    {
        $data = $request->validate([
            'working_days_per_month' => ['required', 'integer', 'min:1', 'max:31'],
            'working_hours_per_day' => ['required', 'numeric', 'min:1', 'max:24'],
            'overtime_multiplier' => ['required', 'numeric', 'min:1', 'max:5'],
            'pay_overtime' => ['required', 'boolean'],
            'pay_leave_days' => ['required', 'boolean'],
            'pay_day_off_days' => ['required', 'boolean'],
            'recover_advances' => ['required', 'boolean'],
            'auto_advance' => ['required', 'boolean'],
            'post_on_approval' => ['required', 'boolean'],
        ]);

        PayrollSetting::saveForTenant(
            $request->user()->tenant_id,
            $request->attributes->get('branch_id'),
            $data,
        );

        return response()->json([
            'data' => $this->settingsPayload($request),
            'message' => 'Payroll settings saved. Runs already approved are unchanged.',
        ]);
    }

    protected function settingsPayload(Request $request): array
    {
        $s = PayrollSetting::forTenant(
            $request->user()->tenant_id,
            $request->attributes->get('branch_id'),
        );

        return [
            'working_days_per_month' => (int) $s->working_days_per_month,
            'working_hours_per_day' => (float) $s->working_hours_per_day,
            'overtime_multiplier' => (float) $s->overtime_multiplier,
            'pay_overtime' => (bool) $s->pay_overtime,
            'pay_leave_days' => (bool) $s->pay_leave_days,
            'pay_day_off_days' => (bool) $s->pay_day_off_days,
            'recover_advances' => (bool) $s->recover_advances,
            'auto_advance' => (bool) $s->auto_advance,
            'post_on_approval' => (bool) $s->post_on_approval,
        ];
    }

    /* ---- Payload ---------------------------------------------------------- */

    /** Run a service call that may refuse, and answer with the fresh run. */
    protected function attempt(callable $action): JsonResponse
    {
        try {
            $run = $action();
        } catch (RuntimeException $e) {
            abort(422, $e->getMessage());
        }

        return response()->json(['data' => $this->payload($run)]);
    }

    protected function summary(PayrollRun $r): array
    {
        return [
            'id' => $r->id,
            'number' => $r->number,
            'run_type' => $r->run_type,
            'run_type_label' => PayrollRun::typeLabels()[$r->run_type] ?? 'Regular salary',
            'period_start' => optional($r->period_start)->toDateString(),
            'period_end' => optional($r->period_end)->toDateString(),
            'status' => $r->status,
            'status_label' => PayrollRun::statusLabels()[$r->status] ?? $r->status,
            'employees' => (int) ($r->lines_count ?? $r->lines()->count()),
            'gross_total' => (int) $r->gross_total,
            'deduction_total' => (int) $r->deduction_total,
            'net_total' => (int) $r->net_total,
            'posted_at' => BusinessDayService::localTime($r->posted_at),
            'paid_at' => BusinessDayService::localTime($r->paid_at),
            'notes' => $r->notes,
            'branch_id' => $r->branch_id,
            'branch' => $r->branch?->name,
        ];
    }

    protected function payload(PayrollRun $r): array
    {
        $r->loadMissing('lines');

        return $this->summary($r) + [
            'is_draft' => $r->isDraft(),
            'is_approved' => $r->isApproved(),
            'is_paid' => $r->isPaid(),
            'posts_on_approval' => (bool) PayrollSetting::forTenant($r->tenant_id, $r->branch_id)->post_on_approval,
            // What the edit screen needs to re-tick the same people.
            'target_scope' => $r->target_scope,
            'employee_ids' => (array) $r->employee_ids,
            'advance_opt_outs' => (array) $r->advance_opt_outs,
            'commission_total' => (int) $r->lines->sum('commission_pay'),
            'overtime_total' => (int) $r->lines->sum('overtime_pay'),
            // Anyone the run was told to pay who ended up with no payslip, so
            // an empty table always explains itself.
            'skipped' => $this->skipped($r),
            'lines' => $r->lines->map(fn (PayrollLine $l) => $this->line($l))->all(),
        ];
    }

    /**
     * Who was selected but got no payslip, and why.
     *
     * A bonus run skips anyone with no amount. A regular run pays everybody
     * it was given, so anything missing there is worth saying out loud rather
     * than leaving an empty table.
     *
     * @return array<int, array<string, mixed>>
     */
    protected function skipped(PayrollRun $r): array
    {
        if ($r->target_scope !== PayrollRun::SCOPE_SELECTED) {
            return [];
        }

        $paid = $r->lines->pluck('employee_id')->flip();

        return Employee::whereIn('id', (array) $r->employee_ids)
            ->when($r->branch_id !== null, fn ($q) => $q->where(function ($branch) use ($r) {
                $branch->where('employees.branch_id', (int) $r->branch_id)
                    ->orWhereNull('employees.branch_id')
                    ->orWhereHas('branches', fn ($branches) => $branches->whereKey((int) $r->branch_id));
            }))
            ->get()
            ->reject(fn (Employee $e) => $paid->has($e->id))
            ->map(fn (Employee $e) => [
                'employee_id' => $e->id,
                'name' => $e->name,
                'reason' => $r->isBonus() ? 'No bonus amount was set' : 'Nothing to pay for this period',
            ])
            ->values()
            ->all();
    }

    /** A branch payroll must never silently omit an employee from another branch. */
    protected function assertEmployeesBelongToBranch(Request $request, array $employeeIds): void
    {
        $branchId = $request->attributes->get('branch_id');
        $ids = array_values(array_unique(array_map('intval', array_filter($employeeIds))));

        if ($branchId === null || $ids === []) {
            return;
        }

        $visible = Employee::whereIn('id', $ids)
            ->where(function ($branch) use ($branchId) {
                $branch->where('employees.branch_id', (int) $branchId)
                    ->orWhereNull('employees.branch_id')
                    ->orWhereHas('branches', fn ($branches) => $branches->whereKey((int) $branchId));
            })
            ->count();

        abort_if($visible !== count($ids), 422, 'One or more selected employees are not assigned to this branch.');
    }

    protected function line(PayrollLine $l): array
    {
        return [
            'id' => $l->id,
            'employee_id' => $l->employee_id,
            'employee' => $l->employee_name,
            'pay_type' => $l->pay_type,
            'salary_type' => $l->salary_type,
            'working_days' => (float) $l->working_days,
            'days_worked' => (float) $l->days_worked,
            'days_absent' => (float) $l->days_absent,
            'days_leave' => (float) $l->days_leave,
            'days_off' => (float) $l->days_off,
            'hours_worked' => (float) $l->hours_worked,
            'overtime_hours' => (float) $l->overtime_hours,
            'base_rate' => (int) $l->base_rate,
            'hourly_rate' => (int) $l->hourly_rate,
            'base_pay' => (int) $l->base_pay,
            'overtime_pay' => (int) $l->overtime_pay,
            'overtime_multiplier' => (float) $l->overtime_multiplier,
            'commission_pay' => (int) $l->commission_pay,
            'earnings_total' => (int) $l->earnings_total,
            'deductions_total' => (int) $l->deductions_total,
            'minimum_topup' => (int) $l->minimum_topup,
            'allowances' => (int) $l->allowances,
            'gross_pay' => (int) $l->gross_pay,
            'advance_recovered' => (int) $l->advance_recovered,
            'deductions' => (int) $l->deductions,
            'net_pay' => (int) $l->net_pay,
            'notes' => $l->notes,
        ];
    }

    protected function commission(Commission $c): array
    {
        return [
            'id' => $c->id,
            'basis' => $c->basis,
            'basis_label' => Commission::basisLabels()[$c->basis] ?? $c->basis,
            'rate_type' => $c->rate_type,
            'rate_applied' => (int) $c->rate_applied,
            'basis_amount' => (int) $c->basis_amount,
            'amount' => (int) $c->amount,
            'period_date' => optional($c->period_date)->toDateString(),
            'reference' => $c->commissionable?->number
                ?? $c->commissionable?->order_number
                ?? $c->notes,
        ];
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
}