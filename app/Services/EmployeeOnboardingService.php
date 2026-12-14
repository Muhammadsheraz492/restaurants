<?php

namespace App\Services;

use App\Models\CommissionRule;
use App\Models\Employee;
use App\Models\SalaryStructure;
use Illuminate\Support\Facades\DB;

/**
 * Hiring: the employee and the salary structure they start on, together.
 * An employee never exists without a salary structure.
 *
 * The structure says WHETHER they earn commission (fixed / hybrid /
 * commission-only); the commission RULES say what on. Both are saved here, so
 * a new hire is complete in one go.
 */
class EmployeeOnboardingService
{
    public function createWithSalary(array $employeeData, array $salaryData, int $tenantId, ?int $branchId,
        ?array $branchIds = null,
    ): Employee
    {
        return DB::transaction(function () use ($employeeData, $salaryData, $tenantId, $branchId, $branchIds) {
            $employee = Employee::create($employeeData + [
                'tenant_id' => $tenantId,
                'branch_id' => $branchId,
                'is_active' => true,
            ]);

            $memberships = collect($branchIds ?? ($branchId !== null ? [$branchId] : []))
                ->map(fn ($id) => (int) $id)
                ->filter()
                ->unique()
                ->values()
                ->all();

            if ($memberships) {
                $employee->branches()->sync($memberships);
            }

            $employee->update(['code' => 'EMP-'.str_pad((string) $employee->id, 6, '0', STR_PAD_LEFT)]);

            $employee->salaryStructures()->create($this->salaryAttributes($salaryData) + [
                'tenant_id' => $tenantId,
                'effective_from' => $employee->joining_date->toDateString(),
                'effective_to' => null,
            ]);

            $this->syncRules($employee, $salaryData);

            return $employee->fresh(['salaryStructures', 'commissionRules', 'branch', 'branches']);
        });
    }

    /**
     * Salary input as it should be stored: base pay is 0 for commission-only,
     * and the wage floor only exists for commission-only.
     */
    public function salaryAttributes(array $data): array
    {
        $type = $data['salary_type'] ?? SalaryStructure::SALARY_FIXED;

        return [
            'pay_type' => $data['pay_type'],
            'salary_type' => $type,
            'base_amount' => $type === SalaryStructure::SALARY_COMMISSION ? 0 : (int) ($data['base_amount'] ?? 0),
            'minimum_guaranteed' => $type === SalaryStructure::SALARY_COMMISSION && ! empty($data['minimum_guaranteed'])
                ? (int) $data['minimum_guaranteed']
                : null,
            'bank_name' => $data['bank_name'] ?? null,
            'account_number' => $data['account_number'] ?? null,
            'account_title' => $data['account_title'] ?? null,
        ];
    }

    /**
     * Replace this employee's commission rules with the ones submitted.
     *
     * A fixed salary keeps none. Rules are rewritten rather than edited in
     * place because what was already earned is snapshotted in the ledger —
     * changing a rule can never change a payslip that has gone out.
     */
    public function syncRules(Employee $employee, array $salaryData): void
    {
        $type = $salaryData['salary_type'] ?? SalaryStructure::SALARY_FIXED;
        $earnsCommission = in_array($type, [SalaryStructure::SALARY_HYBRID, SalaryStructure::SALARY_COMMISSION], true);
        $rules = $earnsCommission ? ($salaryData['commission_rules'] ?? []) : [];

        $employee->commissionRules()->delete();

        foreach ($rules as $rule) {
            $employee->commissionRules()->create([
                'tenant_id' => $employee->tenant_id,
                'basis' => $rule['basis'],
                'rate_type' => $rule['rate_type'] ?? CommissionRule::RATE_PER_UNIT,
                'rate' => (int) ($rule['rate'] ?? 0),
                'category_id' => $rule['basis'] === CommissionRule::BASIS_CATEGORY_SALES
                    ? ($rule['category_id'] ?? null)
                    : null,
                'target_amount' => $rule['basis'] === CommissionRule::BASIS_MONTHLY_TARGET
                    ? (int) ($rule['target_amount'] ?? 0)
                    : null,
                'valid_from' => $rule['valid_from'] ?? null,
                'valid_to' => $rule['valid_to'] ?? null,
                'is_active' => $rule['is_active'] ?? true,
                'notes' => $rule['notes'] ?? null,
            ]);
        }
    }
}