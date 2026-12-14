<?php

namespace Tests\Feature;

use App\Models\Advance;
use App\Models\Attendance;
use App\Models\Branch;
use App\Models\Commission;
use App\Models\Employee;
use App\Models\PayrollRun;
use App\Models\SalaryComponent;
use App\Models\Shift;
use App\Models\ShiftAssignment;
use App\Models\Tenant;
use App\Models\User;
use App\Services\EmployeeOnboardingService;
use App\Services\TenantProvisioningService;
use App\Support\TenantContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** HR transaction screens follow the active branch context. */
class HrBranchScopeTest extends TestCase
{
    use RefreshDatabase;

    protected Tenant $tenant;
    protected User $admin;
    protected Branch $main;
    protected Branch $second;
    protected Employee $employee;

    protected function setUp(): void
    {
        parent::setUp();

        $this->tenant = app(TenantProvisioningService::class)->provision([
            'name' => 'HR Branch Restaurant',
            'slug' => 'hr-branch-test',
            'admin_name' => 'Admin',
            'admin_email' => 'admin@hr-branch.test',
            'admin_password' => 'password',
        ]);
        app(TenantContext::class)->set($this->tenant->id);

        $this->admin = User::where('tenant_id', $this->tenant->id)->firstOrFail();
        $this->main = Branch::where('tenant_id', $this->tenant->id)->firstOrFail();
        $this->second = Branch::create([
            'tenant_id' => $this->tenant->id,
            'name' => 'Second Branch',
            'code' => 'SECOND',
            'is_active' => true,
        ]);

        $this->employee = app(EmployeeOnboardingService::class)->createWithSalary(
            [
                'first_name' => 'Ayesha',
                'last_name' => 'Khan',
                'position' => 'waiter',
                'employee_type' => 'full_time',
                'joining_date' => '2026-01-01',
                'branch_id' => $this->main->id,
            ],
            [
                'pay_type' => 'monthly',
                'salary_type' => 'fixed',
                'base_amount' => 30_000_00,
            ],
            $this->tenant->id,
            $this->main->id,
            [$this->main->id, $this->second->id],
        );

        $this->seedBranchData();
        $this->select($this->main);
    }

    public function test_active_branch_filters_all_hr_transaction_lists(): void
    {
        $as = $this->actingAs($this->admin, 'user');

        $as->getJson('/api/v1/hr/attendance?date=2026-09-20')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.branch', 'Main Branch');

        $as->getJson('/api/v1/hr/shifts')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.branch', 'Main Branch');

        $as->getJson('/api/v1/hr/roster?week_start=2026-09-14')
            ->assertOk()
            ->assertJsonPath('data.schedule.'.$this->employee->id.'.2026-09-15.shift_id', $this->mainShift()->id);

        $as->getJson('/api/v1/hr/advances')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.branch', 'Main Branch');

        $as->getJson('/api/v1/hr/commissions/summary?from=2026-09-01&to=2026-09-30')
            ->assertOk()
            ->assertJsonPath('data.0.branch', 'Main Branch');

        $as->getJson('/api/v1/hr/payroll')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.branch', 'Main Branch');
    }

    public function test_all_branches_shows_only_the_admins_tenant_branches(): void
    {
        $this->select(null);
        $as = $this->actingAs($this->admin, 'user');

        $as->getJson('/api/v1/hr/attendance?date=2026-09-20')
            ->assertOk()
            ->assertJsonCount(2, 'data');
        $week = $as->getJson('/api/v1/hr/roster?week_start=2026-09-14')->assertOk()->json('data');
        $this->assertSame(
            [$this->employee->id.':'.$this->main->id, $this->employee->id.':'.$this->second->id],
            collect($week['employees'])->pluck('row_key')->sort()->values()->all(),
        );
        $this->assertSame(
            $this->mainShift()->id,
            $week['schedule'][$this->employee->id.':'.$this->main->id]['2026-09-15']['shift_id'],
        );
        $this->assertSame(
            $this->secondShift()->id,
            $week['schedule'][$this->employee->id.':'.$this->second->id]['2026-09-15']['shift_id'],
        );
        $as->getJson('/api/v1/hr/shifts')->assertOk()->assertJsonCount(2, 'data');
        $as->getJson('/api/v1/hr/advances')->assertOk()->assertJsonCount(2, 'data');
        $as->getJson('/api/v1/hr/payroll')->assertOk()->assertJsonCount(2, 'data');

        $this->assertSame(
            ['Main Branch', 'Second Branch'],
            collect($as->getJson('/api/v1/hr/commissions/summary?from=2026-09-01&to=2026-09-30')->json('data'))
                ->pluck('branch')->sort()->values()->all(),
        );
    }

    public function test_shift_and_salary_catalogues_are_unique_and_assigned_per_branch(): void
    {
        $as = $this->actingAs($this->admin, 'user');

        $as->postJson('/api/v1/hr/shifts', [
            'name' => 'Opening shift',
            'starts_at' => '08:00',
            'ends_at' => '16:00',
            'break_minutes' => 60,
        ])->assertCreated();

        $this->select($this->second);
        $as->postJson('/api/v1/hr/shifts', [
            'name' => 'Opening shift',
            'starts_at' => '08:00',
            'ends_at' => '16:00',
            'break_minutes' => 60,
        ])->assertCreated();
        $as->postJson('/api/v1/hr/shifts', [
            'name' => 'Opening shift',
            'starts_at' => '09:00',
            'ends_at' => '17:00',
            'break_minutes' => 60,
        ])->assertUnprocessable()->assertJsonValidationErrors('name');

        $secondComponent = $as->postJson('/api/v1/hr/salary-components', [
            'name' => 'Meal allowance',
            'type' => SalaryComponent::TYPE_EARNING,
            'category' => 'allowance',
        ])->assertCreated()->json('data');

        $as->postJson('/api/v1/hr/employees/'.$this->employee->id.'/components', [
            'salary_component_id' => $secondComponent['id'],
            'calc_type' => 'fixed',
            'value' => 2_000,
        ])->assertCreated();

        $this->select($this->main);
        $mainComponent = $as->postJson('/api/v1/hr/salary-components', [
            'name' => 'Meal allowance',
            'type' => SalaryComponent::TYPE_EARNING,
            'category' => 'allowance',
        ])->assertCreated()->json('data');

        $as->postJson('/api/v1/hr/employees/'.$this->employee->id.'/components', [
            'salary_component_id' => $mainComponent['id'],
            'calc_type' => 'fixed',
            'value' => 1_000,
        ])->assertCreated();

        $as->getJson('/api/v1/hr/employees/'.$this->employee->id.'/components')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.branch', 'Main Branch');

        $this->select($this->second);
        $as->getJson('/api/v1/hr/employees/'.$this->employee->id.'/components')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.branch', 'Second Branch');
    }

    protected function seedBranchData(): void
    {
        $mainShift = Shift::create([
            'tenant_id' => $this->tenant->id,
            'branch_id' => $this->main->id,
            'name' => 'Main morning',
            'code' => 'MM',
            'starts_at' => '09:00',
            'ends_at' => '17:00',
            'break_minutes' => 60,
            'is_active' => true,
        ]);
        $secondShift = Shift::create([
            'tenant_id' => $this->tenant->id,
            'branch_id' => $this->second->id,
            'name' => 'Second morning',
            'code' => 'SM',
            'starts_at' => '10:00',
            'ends_at' => '18:00',
            'break_minutes' => 60,
            'is_active' => true,
        ]);

        ShiftAssignment::create([
            'tenant_id' => $this->tenant->id,
            'branch_id' => $this->main->id,
            'employee_id' => $this->employee->id,
            'shift_id' => $mainShift->id,
            'business_date' => '2026-09-15',
            'is_day_off' => false,
        ]);
        ShiftAssignment::create([
            'tenant_id' => $this->tenant->id,
            'branch_id' => $this->second->id,
            'employee_id' => $this->employee->id,
            'shift_id' => $secondShift->id,
            'business_date' => '2026-09-15',
            'is_day_off' => false,
        ]);

        foreach ([$this->main, $this->second] as $branch) {
            Attendance::create([
                'tenant_id' => $this->tenant->id,
                'branch_id' => $branch->id,
                'employee_id' => $this->employee->id,
                'business_date' => '2026-09-20',
                'status' => Attendance::STATUS_PRESENT,
                'hours_worked' => 8,
            ]);
            Commission::create([
                'tenant_id' => $this->tenant->id,
                'branch_id' => $branch->id,
                'employee_id' => $this->employee->id,
                'basis' => Commission::BASIS_ORDER,
                'rate_type' => 'per_unit',
                'rate_applied' => 100,
                'basis_amount' => 10_000,
                'amount' => 100,
                'period_date' => '2026-09-20',
                'status' => Commission::STATUS_PENDING,
            ]);
            Advance::create([
                'tenant_id' => $this->tenant->id,
                'branch_id' => $branch->id,
                'employee_id' => $this->employee->id,
                'reference' => 'ADV-'.$branch->id,
                'kind' => Advance::KIND_ADVANCE,
                'recovery_type' => Advance::RECOVERY_FULL,
                'advanced_on' => '2026-09-20',
                'amount' => 1_000,
                'status' => Advance::STATUS_OUTSTANDING,
            ]);
            PayrollRun::create([
                'tenant_id' => $this->tenant->id,
                'branch_id' => $branch->id,
                'number' => 'PAY-'.$branch->id,
                'period_start' => '2026-09-01',
                'period_end' => '2026-09-30',
                'status' => PayrollRun::STATUS_DRAFT,
                'run_type' => PayrollRun::TYPE_REGULAR,
            ]);
        }
    }

    protected function mainShift(): Shift
    {
        return Shift::withoutGlobalScopes()->where('branch_id', $this->main->id)->firstOrFail();
    }

    protected function secondShift(): Shift
    {
        return Shift::withoutGlobalScopes()->where('branch_id', $this->second->id)->firstOrFail();
    }

    protected function select(?Branch $branch): void
    {
        $this->assertTrue($this->admin->setCurrentBranch($branch));
        $this->admin->refresh();
    }
}
