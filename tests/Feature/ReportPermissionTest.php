<?php

namespace Tests\Feature;

use App\Models\Tenant;
use App\Models\User;
use App\Services\TenantProvisioningService;
use App\Support\Permissions;
use App\Support\Roles;
use App\Support\TenantContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

/**
 * Reports are their own permission group: a report is reached through its
 * `reports.*` permission and nothing else.
 */
class ReportPermissionTest extends TestCase
{
    use RefreshDatabase;

    protected Tenant $tenant;
    protected User $user;

    protected function setUp(): void
    {
        parent::setUp();

        $this->tenant = app(TenantProvisioningService::class)->provision([
            'name' => 'Report Permission Restaurant',
            'slug' => 'report-permission-test',
            'admin_name' => 'Admin',
            'admin_email' => 'admin@report-permission.test',
            'admin_password' => 'password',
        ]);

        app(TenantContext::class)->set($this->tenant->id);
        $this->user = User::where('tenant_id', $this->tenant->id)->firstOrFail();
    }

    /** Swap the admin for a role holding exactly these permissions. */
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

    public function test_every_report_permission_lives_in_the_reports_group(): void
    {
        foreach (Permissions::modules() as $module => $definition) {
            if (str_starts_with($module, 'reports.')) {
                $this->assertSame('reports', $definition['group'], "{$module} sits outside Reports");
            }
        }

        $this->assertNotContains('kds.reports.view', Permissions::all());
    }

    public function test_a_report_permission_opens_its_report_alone(): void
    {
        $this->grantOnly(['reports.customers.view', 'reports.menu.view']);

        $this->actingAs($this->user, 'user')->getJson('/api/v1/reports/customer-reports')->assertOk();
        $this->actingAs($this->user, 'user')->getJson('/api/v1/reports/menu-reports')->assertOk();

        // Neither the screens behind them nor the other reports come with it.
        $this->actingAs($this->user, 'user')->getJson('/api/v1/customers')->assertForbidden();
        $this->actingAs($this->user, 'user')->getJson('/api/v1/reports/sales-overview')->assertForbidden();
        $this->actingAs($this->user, 'user')->getJson('/api/v1/reports/supplier-reports')->assertForbidden();
    }

    public function test_other_sections_permissions_no_longer_open_reports(): void
    {
        $this->grantOnly([
            'customers.index.view', 'customers.index.view_ledger',
            'purchasing.suppliers.view', 'purchasing.suppliers.view_ledger',
            'purchasing.receipts.view', 'purchasing.returns.view',
            'reports.sales.view',
        ]);

        $this->actingAs($this->user, 'user')->getJson('/api/v1/reports/customer-reports')->assertForbidden();
        $this->actingAs($this->user, 'user')->getJson('/api/v1/reports/supplier-reports')->assertForbidden();
        $this->actingAs($this->user, 'user')->getJson('/api/v1/reports/purchase-reports')->assertForbidden();
        $this->actingAs($this->user, 'user')->getJson('/api/v1/reports/menu-reports')->assertForbidden();
    }
}
