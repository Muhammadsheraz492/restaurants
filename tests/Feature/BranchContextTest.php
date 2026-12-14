<?php

namespace Tests\Feature;

use App\Models\Branch;
use App\Models\AttendanceSetting;
use App\Models\Customer;
use App\Models\CustomerTransaction;
use App\Models\Employee;
use App\Models\Floor;
use App\Models\PayrollSetting;
use App\Models\Setting;
use App\Models\Supplier;
use App\Models\SupplierTransaction;
use App\Models\User;
use App\Services\BusinessDayService;
use App\Services\BrandingService;
use App\Services\PosSettingsService;
use App\Services\TenantProvisioningService;
use App\Support\Roles;
use App\Support\TenantContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class BranchContextTest extends TestCase
{
    use RefreshDatabase;

    protected User $user;

    protected Branch $mainBranch;

    protected function setUp(): void
    {
        parent::setUp();

        $tenant = app(TenantProvisioningService::class)->provision([
            'name' => 'Branch Context Restaurant',
            'slug' => 'branch-context',
            'admin_name' => 'Admin',
            'admin_email' => 'admin@branch-context.test',
            'admin_password' => 'password',
        ]);

        app(TenantContext::class)->set($tenant->id);
        $this->user = User::where('tenant_id', $tenant->id)->firstOrFail();
        $this->mainBranch = Branch::where('tenant_id', $tenant->id)->where('code', 'MAIN')->firstOrFail();
    }

    public function test_session_exposes_branches_and_switching_updates_the_active_context(): void
    {
        $second = Branch::create([
            'tenant_id' => $this->mainBranch->tenant_id,
            'name' => 'Second Kitchen',
            'code' => 'SECOND',
            'is_active' => true,
        ]);

        $this->actingAs($this->user, 'user')
            ->getJson('/api/v1/me')
            ->assertOk()
            ->assertJsonPath('user.current_branch_id', $this->mainBranch->id)
            ->assertJsonCount(2, 'user.branches');

        $this->actingAs($this->user->fresh(), 'user')
            ->postJson('/api/v1/me/branch', ['branch_id' => $second->id])
            ->assertOk()
            ->assertJsonPath('data.branch_id', $second->id)
            ->assertJsonPath('toast.type', 'success');

        $this->assertDatabaseHas('users', [
            'id' => $this->user->id,
            'branch_id' => $second->id,
            'current_branch_id' => $second->id,
        ]);
    }

    public function test_branch_owned_queries_are_filtered_to_the_active_branch(): void
    {
        $second = Branch::create([
            'tenant_id' => $this->mainBranch->tenant_id,
            'name' => 'Second Kitchen',
            'code' => 'SECOND',
            'is_active' => true,
        ]);

        $this->actingAs($this->user, 'user');

        Floor::create([
            'tenant_id' => $this->mainBranch->tenant_id,
            'branch_id' => $this->mainBranch->id,
            'name' => 'Main Floor',
            'sort_order' => 1,
            'is_active' => true,
        ]);
        Floor::create([
            'tenant_id' => $this->mainBranch->tenant_id,
            'branch_id' => $second->id,
            'name' => 'Second Floor',
            'sort_order' => 1,
            'is_active' => true,
        ]);

        $this->postJson('/api/v1/me/branch', ['branch_id' => $second->id])->assertOk();

        $this->getJson('/api/v1/tables/floors')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.name', 'Second Floor');
    }

    public function test_user_index_follows_the_active_branch(): void
    {
        $second = Branch::create([
            'tenant_id' => $this->mainBranch->tenant_id,
            'name' => 'Second Kitchen',
            'code' => 'SECOND',
            'is_active' => true,
        ]);

        $secondBranchUser = User::create([
            'tenant_id' => $this->mainBranch->tenant_id,
            'branch_id' => $second->id,
            'current_branch_id' => $second->id,
            'name' => 'Second Branch Cashier',
            'email' => 'second-cashier@branch-context.test',
            'password' => 'password',
            'is_active' => true,
        ]);
        $secondBranchUser->syncBranchMemberships([$second->id], $second->id);

        $this->actingAs($this->user, 'user')
            ->getJson('/api/v1/settings/users')
            ->assertOk()
            ->assertJsonPath('meta.shown', 1)
            ->assertJsonMissing(['email' => 'second-cashier@branch-context.test']);

        $this->postJson('/api/v1/me/branch', ['branch_id' => $second->id])
            ->assertOk();

        $this->getJson('/api/v1/settings/users')
            ->assertOk()
            ->assertJsonPath('meta.shown', 1)
            ->assertJsonFragment(['email' => 'second-cashier@branch-context.test'])
            ->assertJsonMissing(['email' => 'admin@branch-context.test']);
    }

    public function test_a_client_cannot_override_the_active_branch_filter(): void
    {
        $second = Branch::create([
            'tenant_id' => $this->mainBranch->tenant_id,
            'name' => 'Second Kitchen',
            'code' => 'SECOND',
            'is_active' => true,
        ]);

        $this->actingAs($this->user, 'user')
            ->getJson('/api/v1/tables/floors?branch_id='.$second->id)
            ->assertStatus(422)
            ->assertJsonPath('toast.type', 'error');
    }

    public function test_branch_codes_are_generated_and_client_codes_are_ignored(): void
    {
        $response = $this->actingAs($this->user, 'user')
            ->postJson('/api/v1/settings/branches', [
                'name' => 'Second Kitchen',
                'code' => 'MANUAL-CODE',
            ])
            ->assertCreated()
            ->assertJsonPath('data.code', 'BR-002');

        $branchId = $response->json('data.id');

        $this->putJson('/api/v1/settings/branches/'.$branchId, [
            'name' => 'Renamed Kitchen',
            'code' => 'CHANGED-CODE',
        ])
            ->assertOk()
            ->assertJsonPath('data.code', 'BR-002');
    }

    public function test_branch_creation_can_create_a_manager_login(): void
    {
        $response = $this->actingAs($this->user, 'user')
            ->postJson('/api/v1/settings/branches', [
                'name' => 'Manager Branch',
                'manager_name' => 'Branch Manager',
                'manager_email' => 'manager@branch-context.test',
                'manager_password' => 'Password-123!',
            ])
            ->assertCreated();

        $manager = User::where('email', 'manager@branch-context.test')->firstOrFail();

        $this->assertTrue($manager->hasRole(Roles::MANAGER));
        $this->assertTrue($manager->can('settings.users.view'));
        $this->assertFalse($manager->can('settings.branches.view'));
        $this->assertDatabaseHas('branch_user', [
            'user_id' => $manager->id,
            'branch_id' => $response->json('data.id'),
            'is_default' => 1,
        ]);
    }

    public function test_main_branch_is_marked_and_cannot_be_closed(): void
    {
        $this->assertTrue($this->mainBranch->is_main);

        $this->actingAs($this->user, 'user')
            ->deleteJson('/api/v1/settings/branches/'.$this->mainBranch->id)
            ->assertStatus(422)
            ->assertJsonPath('message', 'The main branch cannot be closed.');

        $this->putJson('/api/v1/settings/branches/'.$this->mainBranch->id, [
            'name' => $this->mainBranch->name,
            'is_active' => false,
        ])
            ->assertStatus(422)
            ->assertJsonPath('message', 'The main branch cannot be closed.');
    }

    public function test_an_admin_can_view_all_branches_but_must_select_one_to_mutate(): void
    {
        $second = Branch::create([
            'tenant_id' => $this->mainBranch->tenant_id,
            'name' => 'Second Kitchen',
            'code' => 'SECOND',
            'is_active' => true,
        ]);

        Floor::create([
            'tenant_id' => $this->mainBranch->tenant_id,
            'branch_id' => $this->mainBranch->id,
            'name' => 'Main Floor',
            'sort_order' => 1,
            'is_active' => true,
        ]);
        Floor::create([
            'tenant_id' => $this->mainBranch->tenant_id,
            'branch_id' => $second->id,
            'name' => 'Second Floor',
            'sort_order' => 1,
            'is_active' => true,
        ]);

        $this->actingAs($this->user, 'user')
            ->postJson('/api/v1/me/branch', ['branch_id' => null])
            ->assertOk()
            ->assertJsonPath('data.branch_id', null)
            ->assertJsonPath('toast.type', 'success');

        $this->assertDatabaseHas('users', [
            'id' => $this->user->id,
            'current_branch_id' => null,
        ]);

        $this->getJson('/api/v1/me')
            ->assertOk()
            ->assertJsonPath('user.current_branch_id', null);

        $this->getJson('/api/v1/tables/floors')
            ->assertOk()
            ->assertJsonCount(2, 'data');

        $this->postJson('/api/v1/tables/floors', [
            'name' => 'Unsafe Floor',
            'sort_order' => 1,
            'is_active' => true,
        ])
            ->assertStatus(422)
            ->assertJsonPath('toast.type', 'error')
            ->assertJsonPath('message', 'Select a specific branch before creating or updating records.');
    }

    public function test_branch_transaction_lists_remain_readable_but_writes_require_a_specific_branch(): void
    {
        $this->actingAs($this->user, 'user')
            ->postJson('/api/v1/me/branch', ['branch_id' => null])
            ->assertOk();

        foreach ([
            '/api/v1/purchasing/purchase-orders',
            '/api/v1/purchasing/goods-receipts',
            '/api/v1/purchasing/purchase-returns',
        ] as $url) {
            $this->getJson($url)
                ->assertOk();
        }

        foreach ([
            '/api/v1/purchasing/purchase-orders',
            '/api/v1/purchasing/goods-receipts',
            '/api/v1/purchasing/purchase-returns',
        ] as $url) {
            $this->postJson($url, [])
                ->assertStatus(422)
                ->assertJsonPath('toast.type', 'error')
                ->assertJsonPath('message', 'Select a specific branch before creating or updating records.');
        }
    }

    public function test_a_non_admin_user_can_be_assigned_multiple_branches(): void
    {
        $second = Branch::create([
            'tenant_id' => $this->mainBranch->tenant_id,
            'name' => 'Second Kitchen',
            'code' => 'SECOND',
            'is_active' => true,
        ]);
        $third = Branch::create([
            'tenant_id' => $this->mainBranch->tenant_id,
            'name' => 'Third Kitchen',
            'code' => 'THIRD',
            'is_active' => true,
        ]);

        $response = $this->actingAs($this->user, 'user')
            ->postJson('/api/v1/settings/users', [
                'name' => 'Branch Cashier',
                'email' => 'cashier@branch-context.test',
                'password' => 'Password-123!',
                'roles' => [Roles::CASHIER],
                'branch_id' => $this->mainBranch->id,
                'branch_ids' => [$this->mainBranch->id, $second->id],
            ])
            ->assertCreated()
            ->assertJsonCount(2, 'data.branch_ids');

        $this->assertEqualsCanonicalizing(
            [$this->mainBranch->id, $second->id],
            $response->json('data.branch_ids'),
        );

        $cashier = User::findOrFail($response->json('data.id'));

        $this->assertDatabaseHas('branch_user', [
            'user_id' => $cashier->id,
            'branch_id' => $this->mainBranch->id,
            'is_default' => 1,
        ]);
        $this->assertDatabaseHas('branch_user', [
            'user_id' => $cashier->id,
            'branch_id' => $second->id,
            'is_default' => 0,
        ]);

        $this->actingAs($cashier->fresh(), 'user')
            ->postJson('/api/v1/me/branch', ['branch_id' => $second->id])
            ->assertOk()
            ->assertJsonPath('data.branch_id', $second->id);

        $this->actingAs($cashier->fresh(), 'user')
            ->postJson('/api/v1/me/branch', ['branch_id' => $third->id])
            ->assertStatus(403)
            ->assertJsonPath('toast.type', 'error');
    }

    public function test_a_multi_branch_user_all_view_is_limited_to_assigned_branches(): void
    {
        $second = Branch::create([
            'tenant_id' => $this->mainBranch->tenant_id,
            'name' => 'Second Kitchen',
            'code' => 'SECOND',
            'is_active' => true,
        ]);
        $third = Branch::create([
            'tenant_id' => $this->mainBranch->tenant_id,
            'name' => 'Third Kitchen',
            'code' => 'THIRD',
            'is_active' => true,
        ]);

        $shared = Customer::create([
            'tenant_id' => $this->mainBranch->tenant_id,
            'branch_id' => $this->mainBranch->id,
            'code' => 'CUS-SHARED',
            'phone' => '03001234567',
            'name' => 'Shared Customer',
        ]);
        $shared->syncBranchMemberships([$this->mainBranch->id, $second->id, $third->id], $this->mainBranch->id);

        $adminCustomerShow = $this->actingAs($this->user->fresh(), 'user')
            ->getJson('/api/v1/customers/'.$shared->id)
            ->assertOk();
        $adminCustomerShow->assertJsonCount(1, 'data.branch_ids');
        $adminCustomerShow->assertJsonPath('data.branch_ids.0', $this->mainBranch->id);

        $hidden = Customer::create([
            'tenant_id' => $this->mainBranch->tenant_id,
            'branch_id' => $third->id,
            'code' => 'CUS-HIDDEN',
            'phone' => '03007654321',
            'name' => 'Third Branch Customer',
        ]);
        $hidden->syncBranchMemberships([$third->id], $third->id);

        CustomerTransaction::create([
            'tenant_id' => $this->mainBranch->tenant_id,
            'branch_id' => $this->mainBranch->id,
            'customer_id' => $shared->id,
            'type' => CustomerTransaction::TYPE_DEBIT,
            'event' => CustomerTransaction::EVENT_SALE,
            'amount' => 1000,
            'balance_after' => 1000,
            'transaction_date' => now()->toDateString(),
        ]);
        CustomerTransaction::create([
            'tenant_id' => $this->mainBranch->tenant_id,
            'branch_id' => $third->id,
            'customer_id' => $shared->id,
            'type' => CustomerTransaction::TYPE_DEBIT,
            'event' => CustomerTransaction::EVENT_SALE,
            'amount' => 3000,
            'balance_after' => 4000,
            'transaction_date' => now()->toDateString(),
        ]);

        $cashier = User::create([
            'tenant_id' => $this->mainBranch->tenant_id,
            'branch_id' => $this->mainBranch->id,
            'current_branch_id' => $this->mainBranch->id,
            'name' => 'Multi Branch Cashier',
            'email' => 'multi-branch-cashier@branch-context.test',
            'password' => 'password',
            'is_active' => true,
        ]);
        $cashier->syncBranchMemberships([$this->mainBranch->id, $second->id], $this->mainBranch->id);
        $cashier->assignRole(Roles::CASHIER);

        $this->actingAs($cashier->fresh(), 'user')
            ->postJson('/api/v1/me/branch', ['branch_id' => null])
            ->assertOk()
            ->assertJsonPath('data.branch_id', null);

        $visibleCustomerIds = Customer::query()->pluck('id')->all();

        $this->assertContains($shared->id, $visibleCustomerIds);
        $this->assertNotContains($hidden->id, $visibleCustomerIds);
        $this->assertCount(2, $cashier->fresh()->accessibleBranches());

        $customerResponse = $this->getJson('/api/v1/customers')->assertOk();
        $customerIds = collect($customerResponse->json('data'))->pluck('id')->all();
        $sharedRow = collect($customerResponse->json('data'))->firstWhere('id', $shared->id);

        $this->assertContains($shared->id, $customerIds);
        $this->assertNotContains($hidden->id, $customerIds);
        $this->assertEqualsCanonicalizing(
            [$this->mainBranch->id, $second->id],
            $sharedRow['branch_ids'],
        );
        $this->assertSame(1000, $customerResponse->json('meta.kpis.receivable'));

        $statement = $this->getJson('/api/v1/customers/'.$shared->id.'/statement')->assertOk();
        $this->assertCount(1, $statement->json('data'));
        $this->assertSame($this->mainBranch->name, $statement->json('data.0.branch'));

        $customerShow = $this->getJson('/api/v1/customers/'.$shared->id)->assertOk();
        $this->assertEqualsCanonicalizing(
            [$this->mainBranch->id, $second->id],
            $customerShow->json('data.branch_ids'),
        );
        $this->assertSame(1000, $customerShow->json('data.kpis.balance'));

        $thirdEmployee = Employee::create([
            'tenant_id' => $this->mainBranch->tenant_id,
            'branch_id' => $third->id,
            'first_name' => 'Ayesha',
            'last_name' => 'Third Branch',
            'position' => 'cashier',
            'employee_type' => Employee::TYPE_FULL_TIME,
            'joining_date' => '2026-01-01',
            'is_active' => true,
        ]);
        $sharedEmployee = Employee::create([
            'tenant_id' => $this->mainBranch->tenant_id,
            'branch_id' => $this->mainBranch->id,
            'first_name' => 'Shared',
            'last_name' => 'Employee',
            'position' => 'cashier',
            'employee_type' => Employee::TYPE_FULL_TIME,
            'joining_date' => '2026-01-01',
            'is_active' => true,
        ]);
        $sharedEmployee->branches()->sync([$this->mainBranch->id, $second->id, $third->id]);

        $adminEmployeeShow = $this->actingAs($this->user->fresh(), 'user')
            ->getJson('/api/v1/hr/employees/'.$sharedEmployee->id)
            ->assertOk();
        $adminEmployeeShow->assertJsonCount(1, 'data.branch_ids');
        $adminEmployeeShow->assertJsonPath('data.branch_ids.0', $this->mainBranch->id);
        $manager = User::create([
            'tenant_id' => $this->mainBranch->tenant_id,
            'branch_id' => $this->mainBranch->id,
            'current_branch_id' => $this->mainBranch->id,
            'name' => 'Assigned Manager',
            'email' => 'assigned-manager@branch-context.test',
            'password' => 'password',
            'is_active' => true,
        ]);
        $manager->syncBranchMemberships([$this->mainBranch->id, $second->id], $this->mainBranch->id);
        $manager->assignRole(Roles::MANAGER);

        $thirdUser = User::create([
            'tenant_id' => $this->mainBranch->tenant_id,
            'branch_id' => $third->id,
            'current_branch_id' => $third->id,
            'name' => 'Third Branch User',
            'email' => 'third-branch-user@branch-context.test',
            'password' => 'password',
            'is_active' => true,
        ]);
        $thirdUser->syncBranchMemberships([$third->id], $third->id);
        $thirdUser->assignRole(Roles::CASHIER);

        $sharedUser = User::create([
            'tenant_id' => $this->mainBranch->tenant_id,
            'branch_id' => $this->mainBranch->id,
            'current_branch_id' => $this->mainBranch->id,
            'name' => 'Shared Branch User',
            'email' => 'shared-branch-user@branch-context.test',
            'password' => 'password',
            'is_active' => true,
        ]);
        $sharedUser->syncBranchMemberships([$this->mainBranch->id, $second->id, $third->id], $this->mainBranch->id);
        $sharedUser->assignRole(Roles::CASHIER);

        $adminUserShow = $this->actingAs($this->user->fresh(), 'user')
            ->getJson('/api/v1/settings/users/'.$sharedUser->id)
            ->assertOk();
        $adminUserShow->assertJsonCount(1, 'data.branch_ids');
        $adminUserShow->assertJsonPath('data.branch_ids.0', $this->mainBranch->id);

        $supplier = Supplier::create([
            'tenant_id' => $this->mainBranch->tenant_id,
            'code' => 'SUP-TEST-001',
            'name' => 'Assigned Supplier',
            'is_active' => true,
            'current_balance' => 4000,
        ]);
        SupplierTransaction::create([
            'tenant_id' => $this->mainBranch->tenant_id,
            'branch_id' => $this->mainBranch->id,
            'supplier_id' => $supplier->id,
            'type' => SupplierTransaction::TYPE_CREDIT,
            'event' => SupplierTransaction::EVENT_GOODS_RECEIPT,
            'amount' => 1000,
            'balance_after' => 1000,
            'transaction_date' => now()->toDateString(),
        ]);
        SupplierTransaction::create([
            'tenant_id' => $this->mainBranch->tenant_id,
            'branch_id' => $third->id,
            'supplier_id' => $supplier->id,
            'type' => SupplierTransaction::TYPE_CREDIT,
            'event' => SupplierTransaction::EVENT_GOODS_RECEIPT,
            'amount' => 3000,
            'balance_after' => 4000,
            'transaction_date' => now()->toDateString(),
        ]);

        $this->actingAs($manager->fresh(), 'user')
            ->postJson('/api/v1/me/branch', ['branch_id' => null])
            ->assertOk();

        $users = $this->getJson('/api/v1/settings/users')->assertOk();
        $employeeIds = collect($users->json('meta.employees'))->pluck('id')->all();
        $this->assertNotContains($thirdEmployee->id, $employeeIds);
        $sharedUserRow = collect($users->json('data'))->firstWhere('id', $sharedUser->id);
        $this->assertEqualsCanonicalizing(
            [$this->mainBranch->id, $second->id],
            $sharedUserRow['branch_ids'],
        );

        $this->getJson('/api/v1/settings/users/'.$thirdUser->id)->assertNotFound();
        $this->getJson('/api/v1/settings/users/'.$sharedUser->id)
            ->assertOk()
            ->assertJsonCount(2, 'data.branch_ids');

        $suppliers = $this->getJson('/api/v1/purchasing/suppliers')->assertOk();
        $supplierRow = collect($suppliers->json('data'))->firstWhere('id', $supplier->id);
        $this->assertSame(1000, $supplierRow['current_balance']);
        $this->assertSame(1000, $suppliers->json('meta.kpis.payable'));
        $this->assertSame(0, $suppliers->json('meta.kpis.receivable'));

        $this->getJson('/api/v1/purchasing/suppliers/'.$supplier->id)
            ->assertOk()
            ->assertJsonPath('data.kpis.balance', 1000);
    }

    public function test_receipt_and_pos_settings_override_the_tenant_default_per_branch(): void
    {
        $second = Branch::create([
            'tenant_id' => $this->mainBranch->tenant_id,
            'name' => 'Second Kitchen',
            'code' => 'SECOND',
            'is_active' => true,
        ]);

        $branding = app(BrandingService::class);
        $branding->saveReceipt(['footer' => 'Tenant footer']);
        $branding->saveReceipt(['footer' => 'Main footer'], $this->mainBranch->id);
        $branding->saveReceipt(['footer' => 'Second footer'], $second->id);

        $this->assertSame('Main footer', $branding->receipt($this->mainBranch->tenant_id, $this->mainBranch->id)['footer']);
        $this->assertSame('Second footer', $branding->receipt($this->mainBranch->tenant_id, $second->id)['footer']);
        $this->assertSame('Tenant footer', $branding->receipt($this->mainBranch->tenant_id, 999_999)['footer']);

        $pos = app(PosSettingsService::class);
        $pos->save(['kitchen_dispatch' => PosSettingsService::DISPATCH_PRINT]);
        $pos->save(['kitchen_dispatch' => PosSettingsService::DISPATCH_BOARD], $second->id);

        $this->assertSame(
            PosSettingsService::DISPATCH_PRINT,
            $pos->forTenant($this->mainBranch->tenant_id, $this->mainBranch->id)['kitchen_dispatch'],
        );
        $this->assertSame(
            PosSettingsService::DISPATCH_BOARD,
            $pos->forTenant($this->mainBranch->tenant_id, $second->id)['kitchen_dispatch'],
        );
    }

    public function test_hr_settings_override_tenant_defaults_per_branch(): void
    {
        $second = Branch::create([
            'tenant_id' => $this->mainBranch->tenant_id,
            'name' => 'Second Kitchen',
            'code' => 'SECOND',
            'is_active' => true,
        ]);

        AttendanceSetting::saveForTenant($this->mainBranch->tenant_id, null, [
            'business_start_time' => '09:00',
            'business_end_time' => '17:00',
            'working_hours' => 8,
            'grace_minutes' => 15,
            'overtime_after_minutes' => 30,
            'allow_early_checkin' => true,
            'allow_early_checkout' => true,
            'calculate_overtime' => true,
        ]);
        PayrollSetting::saveForTenant($this->mainBranch->tenant_id, null, [
            'working_days_per_month' => 26,
            'working_hours_per_day' => 8,
            'overtime_multiplier' => 1.5,
            'pay_overtime' => true,
            'pay_leave_days' => true,
            'pay_day_off_days' => true,
            'recover_advances' => true,
            'auto_advance' => true,
            'post_on_approval' => false,
        ]);

        $this->actingAs($this->user, 'user')
            ->getJson('/api/v1/hr/attendance/settings')
            ->assertOk()
            ->assertJsonPath('data.business_start_time', '09:00');

        $this->getJson('/api/v1/hr/payroll/settings')
            ->assertOk()
            ->assertJsonPath('data.working_days_per_month', 26);

        $this->postJson('/api/v1/me/branch', ['branch_id' => $second->id])->assertOk();

        $this->getJson('/api/v1/hr/attendance/settings')
            ->assertOk()
            ->assertJsonPath('data.business_start_time', '09:00');
        $this->getJson('/api/v1/hr/payroll/settings')
            ->assertOk()
            ->assertJsonPath('data.working_days_per_month', 26);

        $this->putJson('/api/v1/hr/attendance/settings', [
            'business_start_time' => '08:00',
            'business_end_time' => '16:00',
            'working_hours' => 8,
            'grace_minutes' => 10,
            'overtime_after_minutes' => 20,
            'allow_early_checkin' => false,
            'allow_early_checkout' => true,
            'calculate_overtime' => true,
        ])->assertOk()->assertJsonPath('data.business_start_time', '08:00');

        $this->putJson('/api/v1/hr/payroll/settings', [
            'working_days_per_month' => 25,
            'working_hours_per_day' => 8,
            'overtime_multiplier' => 2,
            'pay_overtime' => true,
            'pay_leave_days' => true,
            'pay_day_off_days' => false,
            'recover_advances' => true,
            'auto_advance' => true,
            'post_on_approval' => true,
        ])->assertOk()->assertJsonPath('data.working_days_per_month', 25);

        $this->assertDatabaseHas('attendance_settings', [
            'tenant_id' => $this->mainBranch->tenant_id,
            'branch_id' => $second->id,
            'business_start_time' => '08:00:00',
        ]);
        $this->assertDatabaseHas('payroll_settings', [
            'tenant_id' => $this->mainBranch->tenant_id,
            'branch_id' => $second->id,
            'working_days_per_month' => 25,
        ]);

        $this->postJson('/api/v1/me/branch', ['branch_id' => null])->assertOk();
        $this->getJson('/api/v1/hr/attendance/settings')
            ->assertOk()
            ->assertJsonPath('data.business_start_time', '09:00');
        $this->getJson('/api/v1/hr/payroll/settings')
            ->assertOk()
            ->assertJsonPath('data.working_days_per_month', 26);

        $this->putJson('/api/v1/hr/attendance/settings', [
            'business_start_time' => '07:00',
            'business_end_time' => '15:00',
            'working_hours' => 8,
            'grace_minutes' => 10,
            'overtime_after_minutes' => 20,
            'allow_early_checkin' => false,
            'allow_early_checkout' => true,
            'calculate_overtime' => true,
        ])->assertStatus(422)->assertJsonPath('toast.type', 'error');
    }

    public function test_business_timezone_is_tenant_wide_not_branch_specific(): void
    {
        $second = Branch::create([
            'tenant_id' => $this->mainBranch->tenant_id,
            'name' => 'Second Kitchen',
            'code' => 'SECOND',
            'is_active' => true,
        ]);

        Setting::withoutGlobalScopes()->updateOrCreate(
            ['tenant_id' => $this->mainBranch->tenant_id, 'branch_id' => null, 'key' => BusinessDayService::TIMEZONE_SETTING_KEY],
            ['value' => ['value' => 'Asia/Karachi']],
        );
        Setting::withoutGlobalScopes()->updateOrCreate(
            ['tenant_id' => $this->mainBranch->tenant_id, 'branch_id' => $second->id, 'key' => BusinessDayService::TIMEZONE_SETTING_KEY],
            ['value' => ['value' => 'Europe/London']],
        );

        $businessDays = app(BusinessDayService::class);

        $this->assertSame('Asia/Karachi', $businessDays->timezoneFor($this->mainBranch->tenant_id, $this->mainBranch->id));
        $this->assertSame('Asia/Karachi', $businessDays->timezoneFor($this->mainBranch->tenant_id, $second->id));
    }
}
