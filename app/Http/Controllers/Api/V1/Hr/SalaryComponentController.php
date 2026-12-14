<?php

namespace App\Http\Controllers\Api\V1\Hr;

use App\Http\Controllers\Controller;
use App\Models\Employee;
use App\Models\EmployeeSalaryComponent;
use App\Models\SalaryComponent;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use App\Support\Roles;

/**
 * Salary components: the catalogue of earnings and deductions, and who gets
 * which.
 *
 * A bonus is an earning assigned for one month; a fine is a deduction for one
 * month. There is no separate bonus machinery — the dates on an assignment are
 * what make it a one-off.
 */
class SalaryComponentController extends Controller
{
    /* ---- The catalogue ----------------------------------------------------- */

    public function index(Request $request): JsonResponse
    {
        $branchId = $this->activeBranchId($request);

        // Bonus exists for every branch, whether or not anybody made it.
        if ($branchId !== null) {
            SalaryComponent::bonus($request->user()->tenant_id, $branchId);
        }

        $rows = SalaryComponent::with('branch:id,name')->withCount('assignments')
            ->when($request->query('type'), fn ($q, $t) => $q->where('type', $t))
            ->when($request->boolean('active_only'), fn ($q) => $q->where('is_active', true))
            ->orderBy('type')
            ->orderBy('sort_order')
            ->orderBy('name')
            ->get();

        return response()->json([
            'data' => $rows->map(fn (SalaryComponent $c) => $this->payload($c))->all(),
            'meta' => [
                'types' => SalaryComponent::typeLabels(),
                'categories' => SalaryComponent::categoryLabels(),
                'calc_types' => EmployeeSalaryComponent::calcLabels(),
                'branch' => $this->branchContext($request),
                'totals' => [
                    'components' => $rows->count(),
                    'earnings' => $rows->where('type', SalaryComponent::TYPE_EARNING)->count(),
                    'deductions' => $rows->where('type', SalaryComponent::TYPE_DEDUCTION)->count(),
                    'assigned' => (int) $rows->sum('assignments_count'),
                ],
            ],
        ]);
    }

    public function store(Request $request): JsonResponse
    {
        $data = $this->validateComponent($request);
        $branchId = $this->requiredBranchId($request);

        $component = SalaryComponent::create($data + [
            'tenant_id' => $request->user()->tenant_id,
            'branch_id' => $branchId,
            'code' => $data['code'] ?? $this->codeFor($data['name'], $branchId),
        ]);

        return response()->json([
            'data' => $this->payload($component),
            'message' => "{$component->name} added.",
        ], 201);
    }

    public function update(Request $request, SalaryComponent $salaryComponent): JsonResponse
    {
        $salaryComponent->update($this->validateComponent($request, $salaryComponent));

        return response()->json(['data' => $this->payload($salaryComponent->fresh())]);
    }

    public function destroy(SalaryComponent $salaryComponent): JsonResponse
    {
        abort_if(
            $salaryComponent->isSystem(),
            422,
            'Bonus is the component every bonus run pays through, so it cannot be deleted.',
        );

        // Assigned components are switched off rather than removed, so old
        // payslips keep their meaning.
        if ($salaryComponent->assignments()->exists()) {
            $salaryComponent->update(['is_active' => false]);

            return response()->json(['message' => "{$salaryComponent->name} is in use, so it was switched off instead of deleted."]);
        }

        $salaryComponent->delete();

        return response()->json(['message' => 'Deleted.']);
    }

    /* ---- Who gets what ----------------------------------------------------- */

    /** Everything assigned to one employee. */
    public function forEmployee(Employee $employee): JsonResponse
    {
        $rows = EmployeeSalaryComponent::with('component')
            ->where('employee_id', $employee->id)
            ->orderByDesc('is_active')
            ->orderByDesc('id')
            ->get();

        return response()->json([
            'data' => $rows->map(fn (EmployeeSalaryComponent $a) => $this->assignmentPayload($a))->all(),
            'meta' => [
                'branch' => $this->branchContext(request()),
                'earnings' => (int) $rows->filter(fn ($a) => $a->is_active && $a->component?->isEarning())
                    ->sum(fn ($a) => $a->calc_type === EmployeeSalaryComponent::CALC_FIXED ? $a->value : 0),
                'deductions' => (int) $rows->filter(fn ($a) => $a->is_active && $a->component && ! $a->component->isEarning())
                    ->sum(fn ($a) => $a->calc_type === EmployeeSalaryComponent::CALC_FIXED ? $a->value : 0),
            ],
        ]);
    }

    public function assign(Request $request, Employee $employee): JsonResponse
    {
        $data = $request->validate([
            'salary_component_id' => ['required', 'integer', Rule::exists('salary_components', 'id')->where('tenant_id', $request->user()->tenant_id)],
            'calc_type' => ['required', Rule::in(array_keys(EmployeeSalaryComponent::calcLabels()))],
            'value' => ['required', 'integer', 'min:1'],
            'valid_from' => ['nullable', 'date'],
            'valid_to' => ['nullable', 'date', 'after_or_equal:valid_from'],
            'is_active' => ['sometimes', 'boolean'],
            'notes' => ['nullable', 'string', 'max:255'],
        ]);

        if ($data['calc_type'] === EmployeeSalaryComponent::CALC_PERCENTAGE && $data['value'] > 100) {
            abort(422, 'A percentage cannot be more than 100%.');
        }

        $branchId = $this->requiredBranchId($request);
        $component = SalaryComponent::whereKey($data['salary_component_id'])->firstOrFail();
        abort_unless($component->branch_id === null || (int) $component->branch_id === $branchId, 422, 'The salary component belongs to another branch.');

        $assignment = EmployeeSalaryComponent::create($data + [
            'tenant_id' => $employee->tenant_id,
            'branch_id' => $branchId,
            'employee_id' => $employee->id,
            'assigned_by' => $request->user()->id,
            // Stated rather than left to the column default, so the row that
            // comes back reads "active" instead of waiting for a reload.
            'is_active' => true,
        ]);

        return response()->json([
            'data' => $this->assignmentPayload($assignment->load('component')),
            'message' => 'Added to the payslip.',
        ], 201);
    }

    /**
     * Put one component on many people at once — the usual way an allowance or
     * a bonus is handed out, rather than opening thirty employee pages.
     *
     * Somebody who already has it is updated rather than given a second copy.
     */
    public function assignMany(Request $request, SalaryComponent $salaryComponent): JsonResponse
    {
        $data = $request->validate([
            'employee_ids' => ['required', 'array', 'min:1'],
            'employee_ids.*' => ['integer', Rule::exists('employees', 'id')->where('tenant_id', $request->user()->tenant_id)],
            'calc_type' => ['required', Rule::in(array_keys(EmployeeSalaryComponent::calcLabels()))],
            'value' => ['required', 'integer', 'min:1'],
            'valid_from' => ['nullable', 'date'],
            'valid_to' => ['nullable', 'date', 'after_or_equal:valid_from'],
            'notes' => ['nullable', 'string', 'max:255'],
        ]);

        if ($data['calc_type'] === EmployeeSalaryComponent::CALC_PERCENTAGE && $data['value'] > 100) {
            abort(422, 'A percentage cannot be more than 100%.');
        }

        $branchId = $this->requiredBranchId($request);

        $employees = Employee::whereIn('id', $data['employee_ids'])->get();
        $added = 0;
        $updated = 0;

        foreach ($employees as $employee) {
            $existing = EmployeeSalaryComponent::where('employee_id', $employee->id)
                ->where('salary_component_id', $salaryComponent->id)
                ->where(function ($branch) use ($branchId) {
                    $branch->where('branch_id', $branchId)->orWhereNull('branch_id');
                })
                ->orderByRaw('branch_id = ? desc', [$branchId])
                ->first();

            $attributes = [
                'calc_type' => $data['calc_type'],
                'value' => $data['value'],
                'valid_from' => $data['valid_from'] ?? null,
                'valid_to' => $data['valid_to'] ?? null,
                'notes' => $data['notes'] ?? null,
                'is_active' => true,
                'assigned_by' => $request->user()->id,
            ];

            if ($existing) {
                $existing->update($attributes);
                $updated++;

                continue;
            }

            EmployeeSalaryComponent::create($attributes + [
                'tenant_id' => $employee->tenant_id,
                'branch_id' => $branchId,
                'employee_id' => $employee->id,
                'salary_component_id' => $salaryComponent->id,
            ]);
            $added++;
        }

        return response()->json([
            'message' => trim(sprintf(
                '%s%s',
                $added ? "{$salaryComponent->name} added to {$added} staff. " : '',
                $updated ? "{$updated} already had it and were updated." : '',
            )),
            'meta' => ['added' => $added, 'updated' => $updated],
        ]);
    }

    /** Who already has this component, for the bulk screen to tick. */
    public function assignees(SalaryComponent $salaryComponent): JsonResponse
    {
        return response()->json([
            'data' => EmployeeSalaryComponent::where('salary_component_id', $salaryComponent->id)
                ->pluck('value', 'employee_id'),
        ]);
    }

    public function updateAssignment(Request $request, EmployeeSalaryComponent $assignment): JsonResponse
    {
        $data = $request->validate([
            'calc_type' => ['sometimes', Rule::in(array_keys(EmployeeSalaryComponent::calcLabels()))],
            'value' => ['sometimes', 'integer', 'min:1'],
            'valid_from' => ['nullable', 'date'],
            'valid_to' => ['nullable', 'date', 'after_or_equal:valid_from'],
            'is_active' => ['sometimes', 'boolean'],
            'notes' => ['nullable', 'string', 'max:255'],
        ]);

        $assignment->update($data);

        return response()->json(['data' => $this->assignmentPayload($assignment->fresh()->load('component'))]);
    }

    public function removeAssignment(EmployeeSalaryComponent $assignment): JsonResponse
    {
        $assignment->delete();

        return response()->json(['message' => 'Removed from the payslip.']);
    }

    /* ---- Payload ----------------------------------------------------------- */

    protected function validateComponent(Request $request, ?SalaryComponent $existing = null): array
    {
        $branchId = $request->attributes->get('branch_id');

        return $request->validate([
            'name' => ['required', 'string', 'max:100',
                Rule::unique('salary_components', 'name')
                    ->where(fn ($q) => $q->where('tenant_id', $request->user()->tenant_id)->where('branch_id', $branchId))
                    ->ignore($existing?->id)],
            'code' => [
                'nullable', 'string', 'max:30',
                Rule::unique('salary_components', 'code')
                    ->where('tenant_id', $request->user()->tenant_id)
                    ->where('branch_id', $branchId)
                    ->ignore($existing?->id),
            ],
            'type' => ['required', Rule::in(array_keys(SalaryComponent::typeLabels()))],
            'category' => ['required', 'string', 'max:30'],
            'description' => ['nullable', 'string', 'max:255'],
            'is_active' => ['sometimes', 'boolean'],
            'sort_order' => ['nullable', 'integer', 'min:0', 'max:999'],
        ]);
    }

    /** HOUSE_RENT from "House rent", uniquified if that is taken. */
    protected function codeFor(string $name, ?int $branchId = null): string
    {
        $base = Str::upper(Str::slug(Str::limit($name, 24, ''), '_')) ?: 'COMPONENT';
        $code = $base;
        $i = 2;

        while (SalaryComponent::withTrashed()
            ->where('code', $code)
            ->when($branchId === null, fn ($q) => $q->whereNull('branch_id'))
            ->when($branchId !== null, fn ($q) => $q->where('branch_id', $branchId))
            ->exists()) {
            $code = Str::limit($base, 26, '')."_{$i}";
            $i++;
        }

        return $code;
    }

    protected function payload(SalaryComponent $c): array
    {
        return [
            'id' => $c->id,
            'branch_id' => $c->branch_id,
            'branch' => $c->branch?->name,
            'name' => $c->name,
            'code' => $c->code,
            'type' => $c->type,
            'type_label' => SalaryComponent::typeLabels()[$c->type] ?? $c->type,
            'category' => $c->category,
            'category_label' => SalaryComponent::categoryLabels()[$c->category] ?? $c->category,
            'description' => $c->description,
            'is_active' => (bool) $c->is_active,
            'sort_order' => (int) $c->sort_order,
            'assigned_count' => (int) ($c->assignments_count ?? 0),
            // The Bonus component is the system's; it can be assigned but not removed.
            'is_system' => $c->isSystem(),
        ];
    }

    protected function assignmentPayload(EmployeeSalaryComponent $a): array
    {
        return [
            'id' => $a->id,
            'branch_id' => $a->branch_id,
            'branch' => $a->branch?->name,
            'employee_id' => $a->employee_id,
            'salary_component_id' => $a->salary_component_id,
            'name' => $a->component?->name,
            'type' => $a->component?->type,
            'type_label' => SalaryComponent::typeLabels()[$a->component?->type] ?? null,
            'category' => $a->component?->category,
            'calc_type' => $a->calc_type,
            'value' => (int) $a->value,
            'valid_from' => optional($a->valid_from)->toDateString(),
            'valid_to' => optional($a->valid_to)->toDateString(),
            // Dated on both sides: a bonus or a fine for one period only.
            'is_one_off' => (bool) ($a->valid_from && $a->valid_to),
            'is_active' => (bool) $a->is_active,
            'notes' => $a->notes,
        ];
    }

    protected function activeBranchId(Request $request): ?int
    {
        $branchId = $request->attributes->get('branch_id');

        return $branchId === null ? null : (int) $branchId;
    }

    protected function requiredBranchId(Request $request): int
    {
        $branchId = $this->activeBranchId($request);
        abort_unless($branchId, 422, 'Select a specific branch before creating or assigning salary components.');

        return $branchId;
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
