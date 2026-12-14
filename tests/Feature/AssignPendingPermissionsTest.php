<?php

namespace Tests\Feature;

use App\Models\Tenant;
use App\Services\TenantProvisioningService;
use App\Support\TenantContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

class AssignPendingPermissionsTest extends TestCase
{
    use RefreshDatabase;

    protected Tenant $tenant;

    protected function setUp(): void
    {
        parent::setUp();

        $this->tenant = app(TenantProvisioningService::class)->provision([
            'name' => 'Pending Permissions Restaurant',
            'slug' => 'pending-permissions-test',
            'admin_name' => 'Admin',
            'admin_email' => 'admin@pending-permissions.test',
            'admin_password' => 'password',
        ]);

        app(TenantContext::class)->set($this->tenant->id);
    }

    protected function held(string $role): array
    {
        app(PermissionRegistrar::class)->forgetCachedPermissions();

        return Role::where('name', $role)->where('tenant_id', $this->tenant->id)->firstOrFail()
            ->permissions()->pluck('name')->all();
    }

    /** Put the database back the way it was before reports got their own group. */
    protected function rollBackToOldCatalogue(): void
    {
        DB::table('permissions')->where('name', 'reports.kitchen.view')->update(['name' => 'kds.reports.view']);
        DB::table('permissions')->whereIn('name', [
            'reports.menu.view', 'reports.customers.view', 'reports.suppliers.view',
            'reports.purchases.view', 'settings.subscription.view',
        ])->delete();
        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }

    public function test_it_carries_old_grants_over_and_fills_in_missing_defaults(): void
    {
        $this->rollBackToOldCatalogue();

        $accounts = Role::create(['name' => 'Accounts', 'guard_name' => 'web', 'is_system' => false]);
        $accounts->syncPermissions(['customers.index.view_ledger']);

        $this->artisan('permissions:assign')->assertSuccessful();

        // Carried over from the permission that used to open the report.
        $this->assertContains('reports.kitchen.view', $this->held('kitchen'));
        $this->assertContains('reports.customers.view', $this->held('Accounts'));
        $this->assertContains('reports.customers.view', $this->held('cashier'));
        $this->assertNotContains('reports.suppliers.view', $this->held('Accounts'));
        $this->assertSame(0, Permission::where('name', 'kds.reports.view')->count());

        // Missing defaults filled in.
        $this->assertContains('settings.subscription.view', $this->held('manager'));
        $this->assertContains('reports.suppliers.view', $this->held('storekeeper'));
        $this->assertNotContains('settings.subscription.view', $this->held('cashier'));

        // Custom roles only ever get carried-over grants, never defaults.
        $this->assertEqualsCanonicalizing(
            ['customers.index.view_ledger', 'reports.customers.view'],
            $this->held('Accounts'),
        );
    }

    public function test_a_second_run_changes_nothing_and_respects_edits_to_custom_roles(): void
    {
        $this->rollBackToOldCatalogue();

        $accounts = Role::create(['name' => 'Accounts', 'guard_name' => 'web', 'is_system' => false]);
        $accounts->syncPermissions(['customers.index.view_ledger']);

        $this->artisan('permissions:assign')->assertSuccessful();

        // The admin then takes the report away again on purpose.
        $accounts->revokePermissionTo('reports.customers.view');

        $this->artisan('permissions:assign')
            ->expectsOutputToContain('Added 0 permission grant(s)')
            ->assertSuccessful();

        $this->assertNotContains('reports.customers.view', $this->held('Accounts'));
    }

    public function test_dry_run_changes_nothing(): void
    {
        $manager = Role::where('name', 'manager')->where('tenant_id', $this->tenant->id)->firstOrFail();
        $manager->revokePermissionTo('settings.subscription.view');

        $this->artisan('permissions:assign', ['--dry-run' => true])
            ->expectsOutputToContain('settings.subscription.view')
            ->assertSuccessful();

        $this->assertNotContains('settings.subscription.view', $this->held('manager'));

        $this->artisan('permissions:assign', ['--role' => ['manager']])->assertSuccessful();

        $this->assertContains('settings.subscription.view', $this->held('manager'));
    }
}
