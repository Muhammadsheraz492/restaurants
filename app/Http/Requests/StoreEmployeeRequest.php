<?php

namespace App\Http\Requests;

use App\Models\Employee;
use App\Models\CommissionRule;
use App\Models\SalaryStructure;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * An employee and the salary structure they are hired on, validated together.
 *
 * Employee fields sit at the top level; the pay arrangement is nested under
 * `salary_structure.*`. Money is whole paisa throughout.
 *
 * The salary_type decides what else is required:
 *   fixed       base_amount > 0; commission fields ignored
 *   hybrid      base_amount > 0; commission_type, _rate and _basis required
 *   commission  base_amount forced to 0; commission fields required
 */
class StoreEmployeeRequest extends FormRequest
{
    public function authorize(): bool
    {
        // The route's `perm:` middleware has already decided this.
        return true;
    }

    /** The employee being edited, when there is one (see UpdateEmployeeRequest). */
    protected function employeeId(): ?int
    {
        return null;
    }

    protected function prepareForValidation(): void
    {
        $this->merge([
            'mobile' => $this->normaliseMobile($this->input('mobile')),
            'national_id' => $this->normaliseNationalId($this->input('national_id')),
        ]);

        $salary = $this->input('salary_structure');

        if (is_array($salary) && ($salary['salary_type'] ?? null) === SalaryStructure::SALARY_COMMISSION) {
            // Commission-only has no base pay, whatever the form sent.
            $salary['base_amount'] = 0;
            $this->merge(['salary_structure' => $salary]);
        }
    }

    public function rules(): array
    {
        return $this->employeeRules() + $this->salaryRules();
    }

    /** @return array<string, mixed> */
    protected function employeeRules(): array
    {
        $tenantId = $this->user()->tenant_id;

        return [
            'first_name' => ['required', 'string', 'max:100'],
            'last_name' => ['required', 'string', 'max:100'],
            'email' => [
                'nullable', 'email', 'max:255',
                Rule::unique('employees', 'email')
                    ->where(fn ($q) => $q->where('tenant_id', $tenantId))
                    ->ignore($this->employeeId()),
            ],
            'mobile' => ['nullable', 'regex:/^\+92-3\d{2}-\d{7}$/'],
            'national_id' => ['nullable', 'regex:/^\d{5}-\d{7}-\d$/'],
            'date_of_birth' => ['nullable', 'date', 'before:today'],
            'gender' => ['nullable', Rule::in(['male', 'female', 'other'])],
            'city' => ['nullable', 'string', 'max:100'],
            'address' => ['nullable', 'string', 'max:1000'],
            'department' => ['nullable', 'string', 'max:100'],
            'position' => ['required', Rule::in(array_keys(Employee::positionOptions()))],
            'employee_type' => ['required', Rule::in(array_keys(Employee::employeeTypeOptions()))],
            'joining_date' => ['required', 'date'],
            'is_active' => ['sometimes', 'boolean'],
            'notes' => ['nullable', 'string', 'max:255'],
            'branch_ids' => ['sometimes', 'array', 'min:1'],
            'branch_ids.*' => ['integer', Rule::exists('branches', 'id')->where(fn ($q) => $q
                ->where('tenant_id', $tenantId)
                ->where('is_active', true))],

            // The login this person sells under. Everything except a delivery
            // is credited through the order's waiter or cashier, so without it
            // they can never earn on orders, shifts or a monthly target. One
            // user belongs to one employee.
            'user_id' => [
                'nullable', 'integer', Rule::exists('users', 'id')->where('tenant_id', $this->user()->tenant_id),
                Rule::unique('employees', 'user_id')->ignore($this->employeeId()),
            ],
        ];
    }

    /** @return array<string, mixed> */
    protected function salaryRules(): array
    {
        $type = $this->input('salary_structure.salary_type');
        $hasBase = in_array($type, [SalaryStructure::SALARY_FIXED, SalaryStructure::SALARY_HYBRID], true);
        $hasCommission = in_array($type, [SalaryStructure::SALARY_HYBRID, SalaryStructure::SALARY_COMMISSION], true);

        $s = 'salary_structure.';

        return [
            'salary_structure' => ['required', 'array'],
            $s.'pay_type' => ['required', Rule::in(array_keys(SalaryStructure::payTypeOptions()))],
            $s.'salary_type' => ['required', Rule::in(array_keys(SalaryStructure::salaryTypeOptions()))],

            $s.'base_amount' => $hasBase
                ? ['required', 'integer', 'min:1', 'max:1000000000']
                : ['nullable', 'integer', 'in:0'],

            // An employee can hold several rules at once — per delivery AND a
            // cut of the drinks — so this is a list, not three fields.
            $s.'commission_rules' => [Rule::requiredIf($hasCommission), 'array', $hasCommission ? 'min:1' : 'nullable'],
            $s.'commission_rules.*.basis' => ['required', Rule::in(array_keys(CommissionRule::basisOptions()))],
            $s.'commission_rules.*.rate_type' => ['required', Rule::in(array_keys(CommissionRule::rateTypeOptions()))],
            // A percentage is a whole number of percent; a flat amount is paisa.
            $s.'commission_rules.*.rate' => [
                'required', 'integer', 'min:1',
                function (string $attribute, $value, $fail) {
                    if ($this->input(str_replace('.rate', '.rate_type', $attribute)) === CommissionRule::RATE_PERCENTAGE
                        && (int) $value > 100) {
                        $fail('A percentage commission cannot be more than 100%.');
                    }
                },
            ],
            // A category and a target are each required for their own kind of
            // rule — checked in withValidator(), because a rule that is simply
            // missing from the payload never reaches a closure here.
            $s.'commission_rules.*.category_id' => ['nullable', 'integer', Rule::exists('categories', 'id')->where('tenant_id', $this->user()->tenant_id)],
            $s.'commission_rules.*.target_amount' => ['nullable', 'integer', 'min:1'],
            $s.'commission_rules.*.valid_from' => ['nullable', 'date'],
            $s.'commission_rules.*.valid_to' => ['nullable', 'date', 'after_or_equal:' . $s . 'commission_rules.*.valid_from'],
            $s.'commission_rules.*.is_active' => ['sometimes', 'boolean'],
            $s.'commission_rules.*.notes' => ['nullable', 'string', 'max:255'],
            $s.'minimum_guaranteed' => ['nullable', 'integer', 'min:0', 'max:1000000000'],

            $s.'bank_name' => ['nullable', 'string', 'max:100'],
            $s.'account_number' => ['nullable', 'string', 'max:100'],
            $s.'account_title' => ['nullable', 'string', 'max:100'],
        ];
    }

    /**
     * What a rule of each kind still needs.
     *
     * These live here rather than in rules() because a key that is absent from
     * the payload — the usual way a rule arrives half-filled — never reaches a
     * per-field closure. The error is added under the exact field so the form
     * can point at the right row.
     */
    public function withValidator($validator): void
    {
        $validator->after(function ($validator) {
            foreach ((array) $this->input('salary_structure.commission_rules', []) as $i => $rule) {
                $basis = $rule['basis'] ?? null;
                $key = "salary_structure.commission_rules.{$i}";

                if ($basis === CommissionRule::BASIS_CATEGORY_SALES && empty($rule['category_id'])) {
                    $validator->errors()->add("{$key}.category_id", 'Choose the menu category this rule pays on.');
                }

                if ($basis === CommissionRule::BASIS_MONTHLY_TARGET && empty($rule['target_amount'])) {
                    $validator->errors()->add("{$key}.target_amount", 'Enter the sales target that has to be beaten.');
                }
            }
        });
    }

    public function messages(): array
    {
        return [
            'salary_structure.base_amount.required' => 'Enter the base pay for a fixed or base + commission salary.',
            'salary_structure.base_amount.min' => 'The base pay must be more than zero.',
            'salary_structure.base_amount.max' => 'The base pay cannot be more than Rs 10,000,000.',
            'salary_structure.minimum_guaranteed.max' => 'The minimum guaranteed pay cannot be more than Rs 10,000,000.',
            'salary_structure.base_amount.in' => 'A commission-only salary has no base pay.',
            'salary_structure.commission_rules.required' => 'Add at least one commission rule.',
            'salary_structure.commission_rules.min' => 'Add at least one commission rule.',
            'salary_structure.commission_rules.*.basis.required' => 'Choose what earns the commission.',
            'salary_structure.commission_rules.*.rate.required' => 'Enter the commission rate.',
            'user_id.unique' => 'That user account is already linked to another employee.',
            'mobile.regex' => 'Enter the mobile as +92-3XX-XXXXXXX.',
            'national_id.regex' => 'Enter the CNIC as XXXXX-XXXXXXX-X.',
        ];
    }

    public function attributes(): array
    {
        return [
            'salary_structure.pay_type' => 'pay type',
            'salary_structure.salary_type' => 'salary type',
            'salary_structure.base_amount' => 'base pay',
            'salary_structure.commission_rules' => 'commission rules',
            'salary_structure.commission_rules.*.rate' => 'commission rate',
            'salary_structure.commission_rules.*.basis' => 'commission basis',
            'salary_structure.minimum_guaranteed' => 'minimum guaranteed pay',
            'user_id' => 'user account',
            'national_id' => 'CNIC',
        ];
    }

    /** The employee fields, ready for Employee::create / update. */
    public function employeeData(): array
    {
        return collect($this->validated())->except(['salary_structure', 'branch_ids'])->all();
    }

    /** The salary structure fields, as sent. */
    public function salaryData(): array
    {
        return $this->validated('salary_structure');
    }

    /** "0300 1234567", "923001234567" … → "+92-300-1234567"; anything else as typed. */
    protected function normaliseMobile(mixed $value): ?string
    {
        $raw = trim((string) $value);
        $digits = preg_replace('/\D+/', '', $raw);

        if ($digits === '') {
            return null;
        }

        if (str_starts_with($digits, '0092')) {
            $digits = substr($digits, 4);
        } elseif (str_starts_with($digits, '92')) {
            $digits = substr($digits, 2);
        } elseif (str_starts_with($digits, '0')) {
            $digits = substr($digits, 1);
        }

        return strlen($digits) === 10 && str_starts_with($digits, '3')
            ? '+92-'.substr($digits, 0, 3).'-'.substr($digits, 3)
            : $raw;
    }

    /** "3420124743687" → "34201-2474368-7"; anything else as typed. */
    protected function normaliseNationalId(mixed $value): ?string
    {
        $raw = trim((string) $value);
        $digits = preg_replace('/\D+/', '', $raw);

        if ($digits === '') {
            return null;
        }

        return strlen($digits) === 13
            ? substr($digits, 0, 5).'-'.substr($digits, 5, 7).'-'.substr($digits, 12, 1)
            : $raw;
    }
}
