<?php

namespace Tests\Feature;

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
 * The terminal embeds small table and delivery pickers. Those reads belong to
 * the terminal permission, while the full floor plan and delivery board stay
 * behind their own screen permissions.
 */
class EmbeddedFrontOfHousePermissionTest extends TestCase
{
    use RefreshDatabase;

    protected Tenant $tenant;
    protected User $user;

    protected function setUp(): void
    {
        parent::setUp();

        $this->tenant = app(TenantProvisioningService::class)->provision([
            'name' => 'Embedded Permission Restaurant',
            'slug' => 'embedded-permission-test',
            'admin_name' => 'Admin',
            'admin_email' => 'admin@embedded-permission.test',
            'admin_password' => 'password',
        ]);

        app(TenantContext::class)->set($this->tenant->id);
        $this->user = User::where('tenant_id', $this->tenant->id)->firstOrFail();

        $role = Role::create([
            'name' => 'Terminal only',
            'guard_name' => Roles::GUARD,
            'is_system' => false,
        ]);
        $role->syncPermissions(['pos.register.view']);
        $this->user->syncRoles([$role]);

        app(PermissionRegistrar::class)->forgetCachedPermissions();
        $this->user->unsetRelation('roles')->unsetRelation('permissions');
    }

    public function test_terminal_can_read_embedded_tables_and_delivery_options(): void
    {
        $this->actingAs($this->user, 'user')
            ->getJson('/api/v1/tables')
            ->assertOk();

        $this->actingAs($this->user, 'user')
            ->getJson('/api/v1/delivery/zones')
            ->assertOk();

        $this->actingAs($this->user, 'user')
            ->getJson('/api/v1/delivery/riders')
            ->assertOk();

        $this->actingAs($this->user, 'user')
            ->getJson('/api/v1/customers?active_only=1')
            ->assertOk();
    }

    public function test_terminal_does_not_open_the_standalone_floor_or_delivery_board(): void
    {
        $this->actingAs($this->user, 'user')
            ->getJson('/api/v1/tables/plan')
            ->assertForbidden();

        $this->actingAs($this->user, 'user')
            ->getJson('/api/v1/delivery/runs')
            ->assertForbidden();

        $this->actingAs($this->user, 'user')
            ->getJson('/api/v1/customers/filters')
            ->assertOk();
    }
}
