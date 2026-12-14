<?php

namespace Tests\Feature;

use App\Models\Supplier;
use App\Models\Tenant;
use App\Models\User;
use App\Services\TenantProvisioningService;
use App\Support\Roles;
use App\Support\TenantContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

/**
 * Screens that used to inherit a broad parent permission now have their own
 * boundary. The UI hides the controls, but the API must enforce it too.
 */
class PermissionBoundaryTest extends TestCase
{
    use RefreshDatabase;

    protected Tenant $tenant;
    protected User $user;
    protected Supplier $supplier;

    protected function setUp(): void
    {
        parent::setUp();

        $this->tenant = app(TenantProvisioningService::class)->provision([
            'name' => 'Permission Boundary Restaurant',
            'slug' => 'permission-boundary-test',
            'admin_name' => 'Admin',
            'admin_email' => 'admin@permission-boundary.test',
            'admin_password' => 'password',
        ]);

        app(TenantContext::class)->set($this->tenant->id);
        $this->user = User::where('tenant_id', $this->tenant->id)->firstOrFail();
        $this->supplier = Supplier::create([
            'tenant_id' => $this->tenant->id,
            'name' => 'Boundary Supplier',
            'code' => 'SUP-BOUNDARY',
            'is_active' => true,
            'current_balance' => 0,
        ]);
    }

    protected function grantOnly(array $permissions): void
    {
        $role = Role::create([
            'name' => 'Only '.implode(', ', $permissions),
            'guard_name' => Roles::GUARD,
            'is_system' => false,
        ]);
        $role->syncPermissions($permissions);
        $this->user->syncRoles([$role]);

        app(PermissionRegistrar::class)->forgetCachedPermissions();
        $this->user->unsetRelation('roles')->unsetRelation('permissions');
    }

    public function test_supplier_payment_is_not_available_without_record_permission(): void
    {
        $this->grantOnly([
            'purchasing.suppliers.view',
            'purchasing.suppliers.view_ledger',
            'purchasing.payments.view',
        ]);

        $this->actingAs($this->user, 'user')
            ->getJson('/api/v1/purchasing/suppliers/'.$this->supplier->id.'/documents')
            ->assertOk();

        $this->actingAs($this->user, 'user')
            ->postJson('/api/v1/purchasing/supplier-payments', [])
            ->assertForbidden();

        $this->grantOnly([
            'purchasing.suppliers.view',
            'purchasing.suppliers.view_ledger',
        ]);

        $this->actingAs($this->user, 'user')
            ->getJson('/api/v1/purchasing/suppliers/'.$this->supplier->id.'/documents')
            ->assertOk()
            ->assertJsonPath('data.payments', []);
    }

    public function test_salary_components_and_advances_have_separate_permissions(): void
    {
        $this->grantOnly(['hr.salary-components.view']);

        $this->actingAs($this->user, 'user')->getJson('/api/v1/hr/salary-components')->assertOk();
        $this->actingAs($this->user, 'user')->postJson('/api/v1/hr/salary-components', [])->assertForbidden();
        $this->actingAs($this->user, 'user')->getJson('/api/v1/hr/advances')->assertForbidden();

        $this->grantOnly(['hr.advances.view']);

        $this->actingAs($this->user, 'user')->getJson('/api/v1/hr/advances')->assertOk();
        $this->actingAs($this->user, 'user')->getJson('/api/v1/hr/salary-components')->assertForbidden();
        $this->actingAs($this->user, 'user')->postJson('/api/v1/hr/advances', [])->assertForbidden();
    }

    public function test_accounting_reports_are_separate_from_the_ledger_screen(): void
    {
        $this->grantOnly(['accounting.reports.view']);

        $this->actingAs($this->user, 'user')
            ->getJson('/api/v1/accounting/reports/profit-loss?from=2026-09-01&to=2026-09-28')
            ->assertOk();
        $this->actingAs($this->user, 'user')->getJson('/api/v1/accounting/accounts')->assertForbidden();

        $this->grantOnly(['accounting.ledger.view']);

        $this->actingAs($this->user, 'user')
            ->getJson('/api/v1/accounting/reports/profit-loss?from=2026-09-01&to=2026-09-28')
            ->assertForbidden();
    }
}
