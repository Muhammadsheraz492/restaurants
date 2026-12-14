# Employee & Salary Architecture — Restaurant Management SaaS

## 1. Overview

One system covers every employee position (manager, waiter, cashier, rider, kitchen staff, etc.) with a single flexible pay model — no position-based branching anywhere in the salary/payroll logic. Rider commission is just one instance of a generic commission mechanism any employee can use.

```
Employee ──1:many──> SalaryStructure (effective-dated)
                              │
              ┌───────────────┼───────────────┬───────────────┐
              ▼               ▼               ▼               ▼
        Attendance      Commission       Advance          Deduction
        (shifts,       (ledger, per      
         hrs/days)      event)
              │               │               │               │
              └───────────────┴───────┬───────┴───────────────┘
                                       ▼
                                PayrollService
                              calculateGross()
                                       │
                                       ▼
                                   Payslip
```

Order (existing) ──1:1──> Delivery (extended with rider tracking) ──belongsTo──> Employee (rider)
Delivery, on completion, calls CommissionService::record() → writes a Commission row.

---

## 2. Employee

### Fields (deduped)

Removed duplicate columns — one canonical field per concept:

| Kept | Dropped |
|---|---|
| `first_name`, `last_name` | `name` |
| `mobile` | `phone` |
| `national_id` | `cnic` |
| `position` | `designation` |
| `joining_date` | `joined_on` |

`name()` accessor added to replace the dropped `name` column: `trim("{$first_name} {$last_name}")`.

### Relations

- `salaryStructures(): HasMany` — full history of pay changes.
- `salaryOn(string $date): ?SalaryStructure` — the structure in force on a given date (effective-dating lookup). Payroll always calls this, never grabs the latest row directly.
- `attendance()`, `advances()`, `deductions()` — unchanged.
- `commissions(): HasMany` — added, points at the Commission ledger.

### Key design decision

Position (`rider`, `waiter`, `cashier`, etc.) is a **label only** — it never gates which pay options are available. Any employee can be fixed, hybrid, or pure-commission regardless of position.

---

## 3. SalaryStructure

**Separate table from Employee — not merged.** Reason: effective-dating. A raise is a new row (`effective_from` = change date, previous row's `effective_to` closed out), so re-running an old payroll period still uses the rate that applied back then. This is impossible if salary fields lived on `Employee` (one row per person, no history).

### Fields

| Field | Purpose |
|---|---|
| `pay_type` | `monthly` / `daily` / `hourly` — drives base pay calc AND payroll cycle |
| `salary_type` | `fixed` / `hybrid` / `commission` — single field replacing a boolean + toggle, keeps the form to one dropdown |
| `base_amount` | Fixed pay amount (forced 0 when `salary_type = commission`) |
| `housing_allowance`, `transport_allowance`, `other_allowance` | Fixed add-ons |
| `commission_type` | `per_unit` (flat amount per event) or `percentage` (% of sale value) — used when `salary_type` is `hybrid`/`commission` |
| `commission_rate` | Flat amount or whole-number % |
| `commission_basis` | What generates commission — `delivery`, `shift_sales`, `order`, `custom` |
| `minimum_guaranteed` | Optional wage floor, only meaningful when `salary_type = commission` |
| `effective_from`, `effective_to` | Effective-dating window |

### The three salary types — one field, no checkbox state

| salary_type | base_amount | commission fields |
|---|---|---|
| `fixed` | required, > 0 | not used |
| `hybrid` | required, > 0 | required |
| `commission` | forced 0 | required |

```php
public const SALARY_FIXED = 'fixed';
public const SALARY_HYBRID = 'hybrid';
public const SALARY_COMMISSION = 'commission';

public function isHybrid(): bool { return $this->salary_type === self::SALARY_HYBRID; }
public function isPureCommission(): bool { return $this->salary_type === self::SALARY_COMMISSION; }
public function isCommissionBased(): bool
{
    return in_array($this->salary_type, [self::SALARY_HYBRID, self::SALARY_COMMISSION]);
}

public static function salaryTypeOptions(): array
{
    return [
        self::SALARY_FIXED => 'Fixed salary',
        self::SALARY_HYBRID => 'Base + Commission',
        self::SALARY_COMMISSION => 'Commission only',
    ];
}
```

Gross pay (future PayrollService) still falls out of one formula, no special-casing:

```php
$base = match ($pay_type) {
    'monthly' => $base_amount,
    'daily', 'hourly' => $base_amount * $unitsWorked,
    default => 0,
};
$commission = $employee->commissions()->whereBetween('period_date', [$from, $to])->sum('amount');
$gross = $base + $commission + totalAllowances();

if (isPureCommission() && $gross < $minimum_guaranteed) {
    $gross = $minimum_guaranteed;
}
```

*(Note: commission events are recorded via the Commission model below, not computed inline — SalaryStructure only defines the rules, Commission is the record of what actually happened. Commission is a future phase, not part of this create flow.)*

---

## 4. Commission — generic ledger (future phase, not rider-specific)

Works identically for any employee/position. A row is created per commissionable event.

### Table: `commissions`

| Field | Purpose |
|---|---|
| `employee_id` | Who earned it |
| `salary_structure_id` | Which rate applied |
| `commissionable_type/id` (morph) | Source event — `Delivery`, `Attendance` (shift), `Order`, etc. |
| `basis_amount` | Sale value or unit count that earned it |
| `rate_applied` | Rate at time of calculation (snapshot, survives future rate changes) |
| `amount` | Computed payout for this event |
| `status` | `pending` / `approved` / `paid` |
| `period_date` | Groups it into a payroll period |

### CommissionService

```php
record(Employee $employee, Model $source, int $basisAmount): ?Commission
```

- Reads `$employee->salaryOn(now())`.
- Returns `null` if `is_commission_based = false` — safe no-op for non-commission employees.
- Computes `per_unit` (flat) or `percentage` (of basisAmount).
- Same one-liner call from any source event:

```php
app(CommissionService::class)->record($delivery->rider, $delivery, $delivery->order->total);
app(CommissionService::class)->record($shift->employee, $shift, $shift->sales_total);
```

---

## 5. Delivery — rider tracking (extends existing table, not a new one)

**Decision: extend the existing `Delivery` model — do not create a separate `DeliveryLog`.** `Order::delivery(): HasOne` already exists; a second delivery-tracking table would duplicate it and desync over time.

Order (money, customer, zone) stays on `Order`. Rider execution (who, when picked up/dropped, outcome) goes on `Delivery`.

### Added fields on `deliveries`

| Field | Purpose |
|---|---|
| `rider_id` | FK to `employees` |
| `status` | `assigned` / `picked_up` / `delivered` / `failed` / `cancelled` |
| `assigned_at`, `picked_up_at`, `delivered_at` | Timestamps |
| `commission_id` | Linked once commission is recorded |

`markDelivered()` on the model sets status + timestamp, then calls `CommissionService::record()` and links the resulting `commission_id` back.

---

## 6. Employee creation flow (current phase — implemented now)

Single-page form, one submit, two sections created in one DB transaction. `salary_type` is a plain dropdown — no checkbox/toggle state on the frontend; JS just shows/hides `base_amount` vs. commission fields based on the selected value.

```
User fills form
   │
   ├── Section A: Employee details (personal info, position, employee_type)
   └── Section B: Salary structure
         - pay_type (monthly/daily/hourly)
         - salary_type (fixed / hybrid / commission) — one dropdown
         - base_amount, allowances
         - commission_type/rate/basis — shown only when salary_type is hybrid or commission
   │
   ▼
StoreEmployeeRequest (validates both sections together)
   │  - base_amount required & > 0 when salary_type is fixed or hybrid
   │  - base_amount forced to 0 when salary_type is commission
   │  - commission_type/rate/basis required_if salary_type in [hybrid, commission]
   ▼
EmployeeController@store
   │
   ▼
EmployeeOnboardingService::createWithSalary()
   │  DB::transaction():
   │    1. Create Employee
   │    2. Create SalaryStructure (effective_from = joining_date, effective_to = null)
   │    3. Rollback both on any failure — Employee never exists without a SalaryStructure
   ▼
Employee created, redirect to show/index with success message
```

### Explicitly NOT built in this phase

- Edit/update flow for Employee or SalaryStructure (raises, re-effective-dating)
- Commission ledger, CommissionService, Delivery rider tracking implementation
- PayrollService / calculateGross() execution
- Payslip generation

These are documented above as the target architecture but scheduled for later phases.

---

## 6a. Prompt to give Claude to implement this flow

```markdown
## Task: Employee create flow with SalaryStructure (salary_type enum, no checkboxes)

Scope: Employee creation only, including its SalaryStructure at time of hire.
Do NOT build: Commission ledger, CommissionService, Delivery rider tracking,
PayrollService, Payslip, or an edit/update flow. Reference them only as future
phases in comments where relevant.

### 1. Employee — dedupe fields
Drop duplicate columns, keep the first of each pair:
- keep `first_name`/`last_name`, drop `name` (add `name()` accessor)
- keep `mobile`, drop `phone`
- keep `national_id`, drop `cnic`
- keep `position`, drop `designation`
- keep `joining_date`, drop `joined_on`
Edit the original migration in place if it hasn't run beyond local dev;
otherwise create a new migration `remove_duplicate_fields_from_employees_table`.

### 2. SalaryStructure — add salary_type enum (not a boolean/checkbox)
Add fields: `salary_type` enum (`fixed`/`hybrid`/`commission`, default `fixed`),
`commission_type` (`per_unit`/`percentage`, nullable), `commission_rate` (nullable
integer), `commission_basis` (nullable string), `minimum_guaranteed` (nullable
integer). Edit the original migration in place if safe, otherwise create
`add_salary_type_fields_to_salary_structures_table`.

Add model constants + helpers: `SALARY_FIXED`, `SALARY_HYBRID`, `SALARY_COMMISSION`,
`isHybrid()`, `isPureCommission()`, `isCommissionBased()`, `salaryTypeOptions()`.

Validation rule to enforce in the request, not just the DB:
- `salary_type = fixed` or `hybrid` → `base_amount` required, must be > 0
- `salary_type = commission` → `base_amount` forced/validated to 0
- `salary_type = hybrid` or `commission` → `commission_type`, `commission_rate`,
  `commission_basis` required (`required_if`)

### 3. StoreEmployeeRequest
Single request validating Employee fields + nested `salary_structure.*` fields
together, with the salary_type-conditional rules above.

### 4. EmployeeOnboardingService
`createWithSalary(array $employeeData, array $salaryData, int $tenantId, ?int $branchId): Employee`
- Wrap in `DB::transaction()`.
- Create Employee, then SalaryStructure with `effective_from = joining_date`,
  `effective_to = null`.
- Roll back both on failure — Employee must never exist without a SalaryStructure.

### 5. EmployeeController@store
Accepts the request, calls the service, redirects with a success message.
No validation or model logic inline in the controller.

### 6. Routes
Resourceful routes for `employees` (at least index/create/store/show), scoped
under whatever tenant/branch middleware group this app's other resources use.

### 7. Frontend — single form, one dropdown
Match this repo's existing stack/pattern (check whether it's Vue 3 + Inertia or
Livewire — don't assume). One form, two sections, one submit:
- Section A: employee details, position + employee_type dropdowns.
- Section B: pay_type dropdown, salary_type dropdown (fixed/hybrid/commission),
  base_amount + allowances, and commission fields that show/hide purely based
  on the selected salary_type value — no separate toggle/checkbox element.

### 8. Deliverables
- Migration file(s) — state whether edited existing or newly created, and why
- `app/Models/Employee.php` — full file
- `app/Models/SalaryStructure.php` — full file
- `app/Http/Requests/StoreEmployeeRequest.php` — full file
- `app/Services/EmployeeOnboardingService.php` — full file
- `app/Http/Controllers/EmployeeController.php` — store method (full file if new)
- Route additions
- Frontend create form file(s) matching this repo's existing pattern
```

---

## 7. Full payroll flow (future phase — for reference only)

```
PayrollService::calculateGross($employee, $from, $to):
  1. $structure = $employee->salaryOn($to)
  2. $base = computed from pay_type + attendance (days/hours) or flat monthly
  3. $commission = sum of Commission rows in period
  4. $gross = $base + $commission + allowances (+ minimum_guaranteed floor if pure commission)
  5. $net = $gross - advances - deductions
  6. Write immutable Payslip row (base, commission, allowances, advances, deductions, net)
```

Payslip is a snapshot — once written, later SalaryStructure edits never retroactively change a paid slip.

---

## 8. Migration notes

- Employee dedupe and SalaryStructure commission fields: edit the original migration in place if it hasn't run beyond local dev; otherwise create a new migration rather than altering a migration that's already run elsewhere.
- Commission, Delivery rider-tracking fields: new migrations (`deliveries` table already exists, only new columns added; `commissions` is a new table).
