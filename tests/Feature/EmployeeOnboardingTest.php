<?php

namespace Tests\Feature;

use App\Models\Attendance;
use App\Models\Branch;
use App\Models\Category;
use App\Models\CommissionRule;
use App\Models\Employee;
use App\Models\SalaryStructure;
use App\Models\Tenant;
use App\Models\User;
use App\Services\EmployeeOnboardingService;
use App\Services\TenantProvisioningService;
use App\Support\TenantContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class EmployeeOnboardingTest extends TestCase
{
    use RefreshDatabase;

    protected Tenant $tenant;
    protected User $user;

    protected function setUp(): void
    {
        parent::setUp();

        $this->tenant = app(TenantProvisioningService::class)->provision([
            'name' => 'Employee Onboarding Restaurant',
            'slug' => 'employee-onboarding-test',
            'admin_name' => 'Admin',
            'admin_email' => 'admin@employee-onboarding.test',
            'admin_password' => 'password',
        ]);

        app(TenantContext::class)->set($this->tenant->id);
        $this->user = User::where('tenant_id', $this->tenant->id)->firstOrFail();
    }

    protected function payload(array $salary = [], array $employee = []): array
    {
        return $employee + [
            'first_name' => 'Ayesha',
            'last_name' => 'Khan',
            'mobile' => '0300 1234567',
            'national_id' => '3420124743687',
            'position' => 'rider',
            'employee_type' => 'full_time',
            'joining_date' => '2026-09-01',
            'salary_structure' => $salary + [
                'pay_type' => 'monthly',
                'salary_type' => 'fixed',
                'base_amount' => 45_000_00,
            ],
        ];
    }

    protected function create(array $payload)
    {
        return $this->actingAs($this->user, 'user')->postJson('/api/v1/hr/employees', $payload);
    }

    public function test_a_fixed_salary_employee_is_created_with_their_structure(): void
    {
        $response = $this->create($this->payload())->assertCreated();

        $employee = Employee::findOrFail($response->json('data.id'));
        $salary = $employee->salaryStructures()->sole();

        $this->assertSame('Ayesha Khan', $employee->name);
        $this->assertSame('+92-300-1234567', $employee->mobile);
        $this->assertSame('34201-2474368-7', $employee->national_id);
        $this->assertStringStartsWith('EMP-', $employee->code);
        $this->assertSame(Branch::where('tenant_id', $this->tenant->id)->value('id'), $employee->branch_id);

        $this->assertSame(SalaryStructure::SALARY_FIXED, $salary->salary_type);
        $this->assertSame(45_000_00, $salary->base_amount);
        // A fixed salary earns no commission, so it holds no rules.
        $this->assertSame(0, CommissionRule::where('employee_id', $employee->id)->count());
        $this->assertSame('2026-09-01', $salary->effective_from->toDateString());
        $this->assertNull($salary->effective_to);
        $this->assertSame($salary->id, $employee->salaryOn('2026-09-15')->id);

        $response->assertJsonPath('data.salary_structure.salary_type', 'fixed')
            ->assertJsonPath('data.name', 'Ayesha Khan');
    }

    public function test_a_hybrid_salary_keeps_base_pay_and_commission(): void
    {
        $response = $this->create($this->payload([
            'salary_type' => 'hybrid',
            'commission_rules' => [
                ['basis' => 'delivery', 'rate_type' => 'per_unit', 'rate' => 50_00],
            ],
            'minimum_guaranteed' => 10_000_00, // only for commission-only; dropped
        ]))->assertCreated();

        $id = $response->json('data.id');
        $salary = SalaryStructure::where('employee_id', $id)->sole();

        $this->assertTrue($salary->isHybrid());
        $this->assertTrue($salary->isCommissionBased());
        $this->assertSame(45_000_00, $salary->base_amount);
        $this->assertNull($salary->minimum_guaranteed);

        $rule = CommissionRule::where('employee_id', $id)->sole();
        $this->assertSame('delivery', $rule->basis);
        $this->assertSame(50_00, $rule->rate);
    }

    public function test_one_employee_can_hold_several_commission_rules(): void
    {
        $category = Category::create(['tenant_id' => $this->tenant->id, 'name' => 'Drinks', 'is_active' => true]);

        $response = $this->create($this->payload([
            'salary_type' => 'hybrid',
            'commission_rules' => [
                ['basis' => 'delivery', 'rate_type' => 'per_unit', 'rate' => 50_00],
                ['basis' => 'category_sales', 'rate_type' => 'percentage', 'rate' => 5, 'category_id' => $category->id],
            ],
        ]))->assertCreated();

        $rules = CommissionRule::where('employee_id', $response->json('data.id'))->orderBy('id')->get();

        $this->assertCount(2, $rules);
        $this->assertSame('delivery', $rules[0]->basis);
        $this->assertSame($category->id, $rules[1]->category_id);
    }

    public function test_commission_only_forces_base_pay_to_zero(): void
    {
        $response = $this->create($this->payload([
            'salary_type' => 'commission',
            'base_amount' => 30_000_00,
            'commission_rules' => [
                ['basis' => 'shift_sales', 'rate_type' => 'percentage', 'rate' => 5],
            ],
            'minimum_guaranteed' => 20_000_00,
        ]))->assertCreated();

        $salary = SalaryStructure::where('employee_id', $response->json('data.id'))->sole();

        $this->assertTrue($salary->isPureCommission());
        $this->assertSame(0, $salary->base_amount);
        $this->assertSame(20_000_00, $salary->minimum_guaranteed);
        $this->assertSame(5, CommissionRule::where('employee_id', $response->json('data.id'))->sole()->rate);
    }

    public function test_the_salary_type_decides_what_is_required(): void
    {
        // Fixed and hybrid need base pay.
        $this->create($this->payload(['base_amount' => 0]))
            ->assertUnprocessable()
            ->assertJsonValidationErrors('salary_structure.base_amount');

        // Hybrid and commission-only need at least one rule.
        $this->create($this->payload(['salary_type' => 'hybrid', 'commission_rules' => []]))
            ->assertUnprocessable()
            ->assertJsonValidationErrors('salary_structure.commission_rules');

        // A percentage is a whole number up to 100.
        $this->create($this->payload([
            'salary_type' => 'commission',
            'commission_rules' => [
                ['basis' => 'order', 'rate_type' => 'percentage', 'rate' => 150],
            ],
        ]))->assertUnprocessable()->assertJsonValidationErrors('salary_structure.commission_rules.0.rate');

        // A category rule has to name its category.
        $this->create($this->payload([
            'salary_type' => 'commission',
            'commission_rules' => [
                ['basis' => 'category_sales', 'rate_type' => 'percentage', 'rate' => 5],
            ],
        ]))->assertUnprocessable()->assertJsonValidationErrors('salary_structure.commission_rules.0.category_id');

        // Salary type is one of the three.
        $this->create($this->payload(['salary_type' => 'bonus']))
            ->assertUnprocessable()
            ->assertJsonValidationErrors('salary_structure.salary_type');

        $this->create(collect($this->payload())->except('salary_structure')->all())
            ->assertUnprocessable()
            ->assertJsonValidationErrors('salary_structure');

        $this->assertSame(0, Employee::count());
    }

    public function test_an_employee_never_exists_without_a_salary_structure(): void
    {
        $service = app(EmployeeOnboardingService::class);
        $failed = false;

        try {
            // pay_type is NOT NULL: the structure insert fails after the employee's.
            $service->createWithSalary(
                ['first_name' => 'Bilal', 'last_name' => 'Ahmed', 'position' => 'waiter', 'employee_type' => 'full_time', 'joining_date' => '2026-09-01'],
                ['pay_type' => null, 'salary_type' => 'fixed', 'base_amount' => 100],
                $this->tenant->id,
                null,
            );
        } catch (\Illuminate\Database\QueryException) {
            $failed = true;
        }

        $this->assertTrue($failed, 'The salary structure insert should have failed.');
        $this->assertSame(0, Employee::count());
        $this->assertSame(0, SalaryStructure::count());
    }

    public function test_editing_updates_the_employee_and_current_structure(): void
    {
        $id = $this->create($this->payload())->assertCreated()->json('data.id');

        $this->actingAs($this->user, 'user')->putJson("/api/v1/hr/employees/{$id}", $this->payload([
            'salary_type' => 'commission',
            'commission_rules' => [
                ['basis' => 'delivery', 'rate_type' => 'per_unit', 'rate' => 75_00],
            ],
        ], ['last_name' => 'Malik']))->assertOk()
            ->assertJsonPath('data.name', 'Ayesha Malik')
            ->assertJsonPath('data.salary_structure.salary_type', 'commission')
            ->assertJsonPath('data.salary_structure.base_amount', 0);

        $this->assertSame(1, SalaryStructure::where('employee_id', $id)->count());
    }

    public function test_an_employee_can_be_assigned_to_multiple_branches_and_follows_the_active_branch(): void
    {
        $main = Branch::where('tenant_id', $this->tenant->id)->where('code', 'MAIN')->firstOrFail();
        $second = Branch::create([
            'tenant_id' => $this->tenant->id,
            'name' => 'Second Kitchen',
            'code' => 'SECOND',
            'is_active' => true,
        ]);

        $this->create($this->payload(employee: [
            'first_name' => 'Main',
            'last_name' => 'Only',
        ]))->assertCreated();

        $shared = $this->create($this->payload(employee: [
            'first_name' => 'Shared',
            'last_name' => 'Employee',
            'branch_ids' => [$main->id, $second->id],
        ]))->assertCreated();

        $sharedId = $shared->json('data.id');

        $this->assertEqualsCanonicalizing(
            [$main->id, $second->id],
            $shared->json('data.branch_ids'),
        );
        $this->assertDatabaseHas('branch_employee', [
            'employee_id' => $sharedId,
            'branch_id' => $main->id,
        ]);
        $this->assertDatabaseHas('branch_employee', [
            'employee_id' => $sharedId,
            'branch_id' => $second->id,
        ]);

        $this->actingAs($this->user, 'user')
            ->postJson('/api/v1/me/branch', ['branch_id' => $second->id])
            ->assertOk();

        $this->getJson('/api/v1/hr/employees')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.name', 'Shared Employee')
            ->assertJsonPath('data.0.branch_ids.1', $second->id);
    }

    public function test_screens_that_read_employees_still_work_without_the_old_columns(): void
    {
        $this->create($this->payload())->assertCreated();
        $as = $this->actingAs($this->user, 'user');

        $as->getJson('/api/v1/hr/attendance')->assertOk()
            ->assertJsonPath('meta.employees.0.name', 'Ayesha Khan')
            ->assertJsonPath('meta.employees.0.position', 'rider');

        $as->getJson('/api/v1/delivery/rider-employees')->assertOk()
            ->assertJsonPath('data.0.name', 'Ayesha Khan')
            ->assertJsonPath('data.0.mobile', '+92-300-1234567');

        // Base pay follows attendance, so Ayesha works a full 26-day month.
        foreach (range(1, 26) as $d) {
            Attendance::create([
                'tenant_id' => $this->tenant->id,
                'employee_id' => Employee::firstOrFail()->id,
                'business_date' => sprintf('2026-09-%02d', $d),
                'status' => Attendance::STATUS_PRESENT,
                'hours_worked' => 8,
                'overtime_hours' => 0,
            ]);
        }

        $as->postJson('/api/v1/hr/payroll', ['period_start' => '2026-09-01', 'period_end' => '2026-09-30'])
            ->assertSuccessful();
        // Gross is base pay alone: allowances and overtime are gone.
        $this->assertDatabaseHas('payroll_lines', [
            'employee_name' => 'Ayesha Khan',
            'gross_pay' => 45_000_00,
            'allowances' => 0,
            'overtime_pay' => 0,
        ]);
    }

    public function test_the_backfill_command_is_a_no_op_once_the_old_columns_are_gone(): void
    {
        $this->artisan('employees:backfill-fields')
            ->expectsOutputToContain('already gone')
            ->assertSuccessful();
    }

    public function test_the_list_searches_and_sorts_on_the_split_name(): void
    {
        $this->create($this->payload())->assertCreated();
        $this->create($this->payload(employee: ['first_name' => 'Bilal', 'last_name' => 'Ahmed', 'mobile' => null, 'national_id' => null]))->assertCreated();

        $this->actingAs($this->user, 'user')->getJson('/api/v1/hr/employees')
            ->assertOk()
            ->assertJsonPath('data.0.name', 'Ayesha Khan')
            ->assertJsonPath('data.1.name', 'Bilal Ahmed');

        $this->actingAs($this->user, 'user')->getJson('/api/v1/hr/employees?q=Bilal Ahm')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.first_name', 'Bilal');
    }
}
