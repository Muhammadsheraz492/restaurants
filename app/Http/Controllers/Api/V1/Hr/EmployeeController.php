<?php

namespace App\Http\Controllers\Api\V1\Hr;

use App\Services\BusinessDayService;
use App\Http\Controllers\Controller;
use App\Http\Requests\StoreEmployeeRequest;
use App\Http\Requests\UpdateEmployeeRequest;
use App\Models\Advance;
use App\Models\Attendance;
use App\Models\Branch;
use App\Models\Category;
use App\Models\CommissionRule;
use App\Models\Deduction;
use App\Models\Employee;
use App\Models\Rider;
use App\Models\SalaryStructure;
use App\Models\User;
use App\Services\AdvanceService;
use App\Services\EmployeeOnboardingService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * Staff records, pay structures, advances and deductions (req Phase 10).
 * A salary change is a NEW effective-dated structure, never an edit, so past
 * payroll keeps the rate that applied at the time.
 */
class EmployeeController extends Controller
{
    public function __construct(protected EmployeeOnboardingService $onboarding)
    {
    }

    public function index(Request $request): JsonResponse
    {
        $query = Employee::with([
            'salaryStructures' => fn ($q) => $q->orderByDesc('effective_from'),
            'branch:id,name,code',
            'branches:id,name,code',
            'user:id,name,email',
        ])
            ->orderBy('first_name')
            ->orderBy('last_name');

        if ($request->boolean('active_only')) {
            $query->where('is_active', true);
        }
        if ($search = $request->query('q')) {
            $like = "%{$search}%";
            $query->where(fn ($q) => $q
                ->where('first_name', 'like', $like)
                ->orWhere('last_name', 'like', $like)
                ->orWhereRaw("CONCAT(first_name, ' ', last_name) like ?", [$like])
                ->orWhere('code', 'like', $like));
        }

        return response()->json(['data' => $query->get()->map(fn (Employee $e) => $this->payload($e))]);
    }

    /**
     * What the salary panel needs to build a commission rule. Served from HR
     * so setting someone's pay does not also require catalogue permissions.
     */
    public function formMeta(Request $request): JsonResponse
    {
        return response()->json([
            'data' => [
                'bases' => CommissionRule::basisOptions(),
                'rate_types' => CommissionRule::rateTypeOptions(),
                'categories' => Category::where('is_active', true)
                    ->orderBy('name')->get(['id', 'name'])
                    ->map(fn (Category $c) => ['id' => $c->id, 'name' => $c->name])->all(),
                'branches' => $request->user()->accessibleBranches()
                    ->map(fn (Branch $branch) => [
                        'id' => $branch->id,
                        'name' => $branch->name,
                        'code' => $branch->code,
                    ])->values()->all(),
                // Logins that are not already somebody else's. The employee
                // being edited keeps their own, which the form adds back.
                'users' => User::where('is_active', true)
                    ->whereNotIn('id', Employee::whereNotNull('user_id')->pluck('user_id'))
                    ->orderBy('name')
                    ->get(['id', 'name', 'email'])
                    ->map(fn (User $u) => ['id' => $u->id, 'name' => $u->name, 'email' => $u->email])
                    ->all(),
            ],
        ]);
    }

    public function show(Employee $employee): JsonResponse
    {
        return response()->json(['data' => $this->payload($employee, true, true)]);
    }

    /** Hire: the employee and their starting salary structure, in one go. */
    public function store(StoreEmployeeRequest $request): JsonResponse
    {
        $branchId = $this->branchId($request);
        $branchIds = $this->branchIds($request, $request->input('branch_ids', []), $branchId);

        $employee = $this->onboarding->createWithSalary(
            $request->employeeData(),
            $request->salaryData(),
            $request->user()->tenant_id,
            $branchId,
            $branchIds,
        );

        return response()->json([
            'message' => "{$employee->name} added.",
            'data' => $this->payload($employee, true),
        ], 201);
    }

    public function update(UpdateEmployeeRequest $request, Employee $employee): JsonResponse
    {
        if ($request->filled('joining_date')) {
            $joined = \Carbon\CarbonImmutable::parse($request->input('joining_date'))->toDateString();
            $was = $employee->joining_date?->toDateString();
            $first = \App\Models\Attendance::where('employee_id', $employee->id)
                ->where('business_date', '<', $joined)
                ->when($was !== null, fn ($q) => $q->where('business_date', '>=', $was))
                ->min('business_date');

            if ($first) {
                throw \Illuminate\Validation\ValidationException::withMessages([
                    'joining_date' => 'Attendance is recorded on '.\Carbon\CarbonImmutable::parse($first)->format('j M Y')
                        .', before this date. Move or remove that attendance first.',
                ]);
            }
        }

        $branchIds = $request->has('branch_ids')
            ? $this->branchIds($request, $request->input('branch_ids', []), $this->branchId($request))
            : null;

        DB::transaction(function () use ($request, $employee, $branchIds) {
            $employee->update($request->employeeData());

            if ($branchIds !== null) {
                $primaryBranchId = (int) $employee->branch_id;

                if (! in_array($primaryBranchId, $branchIds, true)) {
                    $primaryBranchId = $branchIds[0];
                }

                $employee->forceFill(['branch_id' => $primaryBranchId])->save();
                $employee->branches()->sync($branchIds);
            }

            $this->syncLinkedRiderStatus($employee);
            $this->syncCurrentSalary($employee, $request->salaryData());
            $this->onboarding->syncRules($employee, $request->salaryData());
        });

        return response()->json(['data' => $this->payload($employee->fresh(['salaryStructures', 'commissionRules', 'branch', 'branches']), true)]);
    }

    public function destroy(Employee $employee): JsonResponse
    {
        // Payroll history points at the employee, so retire rather than delete.
        DB::transaction(function () use ($employee): void {
            $employee->update(['is_active' => false, 'left_on' => $employee->left_on ?? BusinessDayService::today()]);
            $this->syncLinkedRiderStatus($employee);
        });

        return response()->json(['message' => 'Employee marked as left; linked rider deactivated.']);
    }

    public function activate(Employee $employee): JsonResponse
    {
        DB::transaction(function () use ($employee): void {
            $employee->update(['is_active' => true, 'left_on' => null]);
            $this->syncLinkedRiderStatus($employee);
        });

        return response()->json(['message' => 'Employee and linked rider activated.']);
    }

    /**
     * Point an employee at a login, or take one away.
     *
     * It lives here rather than on the edit form because it is an account
     * decision, not a detail of the person: everything except a delivery is
     * credited through the order's waiter or cashier, so this is what lets
     * somebody earn on orders, shift sales and a monthly target.
     */
    public function assignUser(Request $request, Employee $employee): JsonResponse
    {
        $data = $request->validate([
            'user_id' => [
                'nullable', 'integer',
                Rule::exists('users', 'id')->where('tenant_id', $request->user()->tenant_id),
                Rule::unique('employees', 'user_id')->ignore($employee->id),
            ],
        ], [
            'user_id.unique' => 'That login is already linked to another employee.',
        ]);

        $user = $data['user_id'] ? User::find($data['user_id']) : null;

        $employee->update([
            'user_id' => $user?->id,
            // An employee with no email on file takes the login's, so the two
            // do not drift apart.
            'email' => $employee->email ?: $user?->email,
        ]);

        return response()->json([
            'data' => $this->payload($employee->fresh(['user', 'salaryStructures', 'branch', 'branches']), true),
            'message' => $user
                ? "{$employee->name} now signs in as {$user->email}."
                : 'The login was unlinked.',
        ]);
    }

    /** The logins that are free to link, for the assign dialog. */
    public function assignableUsers(Employee $employee): JsonResponse
    {
        $taken = Employee::whereNotNull('user_id')->whereKeyNot($employee->id)->pluck('user_id');

        return response()->json([
            'data' => User::where('is_active', true)
                ->whereNotIn('id', $taken)
                ->orderBy('name')
                ->get(['id', 'name', 'email'])
                ->map(fn (User $u) => ['id' => $u->id, 'name' => $u->name, 'email' => $u->email])
                ->all(),
        ]);
    }

    /** Add a pay structure. Closes off the previous one the day before. */
    public function storeSalary(Request $request, Employee $employee): JsonResponse
    {
        $data = $request->validate([
            'pay_type' => ['required', Rule::in([SalaryStructure::PAY_MONTHLY, SalaryStructure::PAY_DAILY, SalaryStructure::PAY_HOURLY])],
            'base_amount' => ['required', 'integer', 'min:0', 'max:1000000000'],
            'bank_name' => ['nullable', 'string', 'max:100'],
            'account_number' => ['nullable', 'string', 'max:100'],
            'account_title' => ['nullable', 'string', 'max:100'],
            'effective_from' => ['required', 'date'],
        ], [
            'base_amount.max' => 'The base pay cannot be more than Rs 10,000,000.',
        ]);

        // The old structure ends the day before the new one starts, so the two
        // never overlap and salaryOn() always resolves to exactly one.
        $employee->salaryStructures()
            ->whereNull('effective_to')
            ->where('effective_from', '<', $data['effective_from'])
            ->update(['effective_to' => \Carbon\CarbonImmutable::parse($data['effective_from'])->subDay()->toDateString()]);

        $employee->salaryStructures()->create($data + ['tenant_id' => $employee->tenant_id]);

        return response()->json(['data' => $this->payload($employee->fresh('salaryStructures'), true)], 201);
    }

    /* ---- Advances & deductions ------------------------------------------ */

    /** The quick version from the employee page; the full form is AdvanceController. */
    public function storeAdvance(Request $request, Employee $employee, AdvanceService $advances): JsonResponse
    {
        $data = $request->validate([
            'advanced_on' => ['required', 'date'],
            'amount' => ['required', 'integer', 'min:1'],
            'kind' => ['nullable', Rule::in(array_keys(Advance::kindLabels()))],
            'recovery_type' => ['nullable', Rule::in(array_keys(Advance::recoveryLabels()))],
            'installments_total' => ['nullable', 'integer', 'min:1', 'max:60'],
            'starts_on' => ['nullable', 'date'],
            'reason' => ['nullable', 'string', 'max:255'],
        ]);

        $branchId = $request->attributes->get('branch_id');
        abort_unless($branchId, 422, 'Select a specific branch before issuing an advance or loan.');

        $advances->issue($employee, $data + [
            'branch_id' => (int) $branchId,
            'created_by' => $request->user()->id,
        ]);

        return response()->json(['data' => $this->payload($employee->fresh(), true)], 201);
    }

    public function storeDeduction(Request $request, Employee $employee): JsonResponse
    {
        $data = $request->validate([
            'type' => ['required', 'string', 'max:50'],
            'description' => ['nullable', 'string', 'max:255'],
            'amount' => ['required', 'integer', 'min:1'],
            'effective_on' => ['required', 'date'],
            'is_recurring' => ['boolean'],
        ]);

        $employee->deductions()->create($data + ['tenant_id' => $employee->tenant_id, 'is_active' => true]);

        return response()->json(['data' => $this->payload($employee->fresh(), true)], 201);
    }

    protected function payload(Employee $e, bool $full = false, bool $currentContext = false): array
    {
        $e->loadMissing(['salaryStructures', 'branch', 'branches']);
        $branches = $e->branches;
        $visibleBranchIds = $currentContext
            ? auth()->user()?->branchIdsForCurrentContext()
            : auth()->user()?->accessibleBranchIds();
        if ($visibleBranchIds !== null) {
            $branches = $branches->whereIn('id', $visibleBranchIds->all())->values();
        }
        $primaryBranch = $branches->firstWhere('id', (int) $e->branch_id) ?? $branches->first();
        $current = $e->salaryOn(BusinessDayService::today())
            ?? $e->salaryStructures->sortByDesc('effective_from')->first();

        $data = [
            'id' => $e->id,
            'code' => $e->code,
            'name' => $e->name,
            'first_name' => $e->first_name,
            'last_name' => $e->last_name,
            'email' => $e->email,
            'mobile' => $e->mobile,
            'national_id' => $e->national_id,
            'date_of_birth' => optional($e->date_of_birth)->toDateString(),
            'gender' => $e->gender,
            'city' => $e->city,
            'address' => $e->address,
            'position' => $e->position,
            'position_label' => Employee::positionOptions()[$e->position] ?? ($e->position ? ucfirst(str_replace('_', ' ', $e->position)) : null),
            'department' => $e->department,
            'employee_type' => $e->employee_type,
            'joining_date' => optional($e->joining_date)->toDateString(),
            'left_on' => optional($e->left_on)->toDateString(),
            'is_active' => (bool) $e->is_active,
            'user_id' => $e->user_id,
            'user' => $e->user?->only(['id', 'name', 'email']),
            'pay_type' => $current?->pay_type,
            'salary_type' => $current?->salary_type,
            'base_amount' => (int) ($current?->base_amount ?? 0),
            'salary_structure' => $current ? $this->salaryPayload($current) : null,
            'branch_id' => $primaryBranch?->id,
            'branch' => $primaryBranch?->only(['id', 'name', 'code']),
            'branches' => $branches->map(fn (Branch $branch) => [
                'id' => $branch->id,
                'name' => $branch->name,
                'code' => $branch->code,
            ])->values()->all(),
            'branch_ids' => $branches->pluck('id')->map(fn ($id) => (int) $id)->values()->all(),
        ];

        if (! $full) {
            return $data;
        }

        return $data + [
            'notes' => $e->notes,
            // Only the full payload carries the rules: the index would run a
            // query per row for something no list column shows.
            'commission_rules' => $this->rulesPayload($e),
            'salary_structures' => $e->salaryStructures->sortByDesc('effective_from')->values()
                ->map(fn (SalaryStructure $s) => $this->salaryPayload($s))->all(),
            'advances' => $e->advances()->orderByDesc('advanced_on')->get()->map(fn (Advance $a) => [
                'id' => $a->id,
                'advanced_on' => optional($a->advanced_on)->toDateString(),
                'amount' => (int) $a->amount,
                'recovered_amount' => (int) $a->recovered_amount,
                'outstanding' => $a->outstanding(),
                'status' => $a->status,
                'reason' => $a->reason,
            ])->all(),
            'deductions' => $e->deductions()->where('is_active', true)->get()->map(fn (Deduction $d) => [
                'id' => $d->id,
                'type' => $d->type,
                'description' => $d->description,
                'amount' => (int) $d->amount,
                'effective_on' => optional($d->effective_on)->toDateString(),
                'is_recurring' => (bool) $d->is_recurring,
            ])->all(),
            'recent_attendance' => Attendance::where('employee_id', $e->id)
                ->orderByDesc('business_date')
                ->limit(30)
                ->get()
                ->map(fn (Attendance $a) => [
                    'business_date' => optional($a->business_date)->toDateString(),
                    'status' => $a->status,
                    'hours_worked' => (float) $a->hours_worked,
                    'overtime_hours' => (float) $a->overtime_hours,
                    'late_minutes' => (int) $a->late_minutes,
                ])->all(),
        ];
    }

    /** @return array<string, mixed> */
    protected function salaryPayload(SalaryStructure $s): array
    {
        return [
            'id' => $s->id,
            'pay_type' => $s->pay_type,
            'salary_type' => $s->salary_type,
            'salary_type_label' => SalaryStructure::salaryTypeOptions()[$s->salary_type] ?? $s->salary_type,
            'base_amount' => (int) $s->base_amount,
            'minimum_guaranteed' => $s->minimum_guaranteed,
            'bank_name' => $s->bank_name,
            'account_number' => $s->account_number,
            'account_title' => $s->account_title,
            'effective_from' => optional($s->effective_from)->toDateString(),
            'effective_to' => optional($s->effective_to)->toDateString(),
        ];
    }

    /**
     * What this employee earns commission on. One person can hold several
     * rules, so the salary panel shows a list.
     *
     * @return array<int, array<string, mixed>>
     */
    protected function rulesPayload(Employee $employee): array
    {
        return $employee->commissionRules()->with('category:id,name')->orderBy('id')->get()
            ->map(fn (CommissionRule $r) => [
                'id' => $r->id,
                'basis' => $r->basis,
                'basis_label' => CommissionRule::basisOptions()[$r->basis] ?? $r->basis,
                'rate_type' => $r->rate_type,
                'rate' => (int) $r->rate,
                'category_id' => $r->category_id,
                'category' => $r->category?->name,
                'target_amount' => $r->target_amount,
                'valid_from' => optional($r->valid_from)->toDateString(),
                'valid_to' => optional($r->valid_to)->toDateString(),
                'is_active' => (bool) $r->is_active,
                'notes' => $r->notes,
            ])->all();
    }

    /** Corrects the salary structure in force now (a raise is storeSalary). */
    protected function syncCurrentSalary(Employee $employee, array $data): void
    {
        $attributes = $this->onboarding->salaryAttributes($data);

        $salary = $employee->salaryStructures()
            ->whereNull('effective_to')
            ->orderByDesc('effective_from')
            ->first();

        if ($salary) {
            $salary->update($attributes);

            return;
        }

        $employee->salaryStructures()->create($attributes + [
            'tenant_id' => $employee->tenant_id,
            'effective_from' => optional($employee->joining_date)->toDateString() ?? BusinessDayService::today(),
        ]);
    }

    protected function syncLinkedRiderStatus(Employee $employee): void
    {
        Rider::query()
            ->where('tenant_id', $employee->tenant_id)
            ->where('employee_id', $employee->id)
            ->update(['is_active' => (bool) $employee->is_active]);
    }

    protected function branchId(Request $request): int
    {
        $branchId = $request->attributes->get('branch_id');
        abort_unless($branchId, 422, 'Select a specific branch before creating or updating an employee.');

        return (int) $branchId;
    }

    /** @return list<int> */
    protected function branchIds(Request $request, array $requested, int $currentBranchId): array
    {
        $ids = collect($requested)
            ->map(fn ($id) => (int) $id)
            ->filter()
            ->unique()
            ->values();
        $allowed = $request->user()->accessibleBranches()->pluck('id')->map(fn ($id) => (int) $id);
        $invalid = $ids->diff($allowed);

        if ($invalid->isNotEmpty()) {
            throw ValidationException::withMessages([
                'branch_ids' => 'One or more selected branches are not available to you.',
            ]);
        }

        return collect([$currentBranchId])
            ->merge($ids)
            ->unique()
            ->values()
            ->all();
    }
}