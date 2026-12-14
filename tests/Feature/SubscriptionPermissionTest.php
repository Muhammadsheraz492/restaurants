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
 * The Subscription screen is a permission like any other, not open to all.
 */
class SubscriptionPermissionTest extends TestCase
{
    use RefreshDatabase;

    protected Tenant $tenant;
    protected User $user;

    protected function setUp(): void
    {
        parent::setUp();

        $this->tenant = app(TenantProvisioningService::class)->provision([
            'name' => 'Subscription Permission Restaurant',
            'slug' => 'subscription-permission-test',
            'admin_name' => 'Admin',
            'admin_email' => 'admin@subscription-permission.test',
            'admin_password' => 'password',
        ]);

        app(TenantContext::class)->set($this->tenant->id);
        $this->user = User::where('tenant_id', $this->tenant->id)->firstOrFail();
    }

    protected function grantOnly(array $permissions): void
    {
        $role = Role::create(['name' => 'Custom', 'guard_name' => Roles::GUARD, 'is_system' => false]);
        $role->syncPermissions($permissions);

        $this->user->syncRoles([$role]);
        app(PermissionRegistrar::class)->forgetCachedPermissions();
        $this->user->unsetRelation('roles')->unsetRelation('permissions');
    }

    public function test_the_billing_page_needs_the_subscription_permission(): void
    {
        $this->grantOnly(['reports.sales.view']);
        $this->actingAs($this->user, 'user')->getJson('/api/v1/billing')->assertForbidden();

        $this->user->roles()->first()->givePermissionTo('settings.subscription.view');
        app(PermissionRegistrar::class)->forgetCachedPermissions();
        $this->user->unsetRelation('roles')->unsetRelation('permissions');

        $this->actingAs($this->user, 'user')->getJson('/api/v1/billing')->assertOk();
    }

    public function test_it_is_its_own_row_and_managers_start_with_it(): void
    {
        $this->assertSame('settings', Permissions::modules()['settings.subscription']['group']);
        $this->assertContains('settings.subscription.view', Permissions::defaultsForRole(Roles::MANAGER));
        $this->assertNotContains('settings.subscription.view', Permissions::defaultsForRole(Roles::CASHIER));
        $this->assertContains('settings.users.view', Permissions::defaultsForRole(Roles::MANAGER));
        $this->assertNotContains('settings.branches.view', Permissions::defaultsForRole(Roles::MANAGER));
    }
}
