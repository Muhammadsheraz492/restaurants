<?php

namespace Tests\Feature;

use App\Models\Branch;
use App\Models\Tenant;
use App\Models\User;
use App\Services\PermissionService;
use App\Services\TenantProvisioningService;
use App\Support\TenantContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * A page a role may open must be able to load the lookup lists it is built
 * from — the floor picker on the floor plan, the category filter on recipes
 * and ingredients, the item picker on stock movements. Reading those lists is
 * not the same as managing them.
 */
class RolePageLookupsTest extends TestCase
{
    use RefreshDatabase;

    protected Tenant $tenant;

    protected function setUp(): void
    {
        parent::setUp();

        $this->tenant = app(TenantProvisioningService::class)->provision([
            'name' => 'Lookup Restaurant',
            'slug' => 'lookup-test',
            'admin_name' => 'Admin',
            'admin_email' => 'admin@lookup.test',
            'admin_password' => 'password',
        ]);

        app(TenantContext::class)->set($this->tenant->id);
    }

    protected function as(string $role): User
    {
        $user = User::create([
            'tenant_id' => $this->tenant->id,
            'branch_id' => Branch::where('tenant_id', $this->tenant->id)->firstOrFail()->id,
            'name' => ucfirst($role),
            'email' => "{$role}@lookup.test",
            'password' => 'password',
            'is_active' => true,
        ]);
        app(PermissionService::class)->assignRoles($user, [$role]);

        return $user;
    }

    /** @return array<string, array{string, string, string}> */
    public static function lookups(): array
    {
        return [
            'waiter: floor plan floors' => ['waiter', 'tables.plan.view', '/api/v1/tables/floors?active_only=1'],
            'cashier: floor plan floors' => ['cashier', 'tables.plan.view', '/api/v1/tables/floors?active_only=1'],
            'kitchen: recipe categories' => ['kitchen', 'catalogue.recipes.view', '/api/v1/catalogue/categories'],
            'storekeeper: recipe categories' => ['storekeeper', 'catalogue.recipes.view', '/api/v1/catalogue/categories'],
            'storekeeper: ingredient categories' => ['storekeeper', 'catalogue.inventory.view', '/api/v1/catalogue/categories'],
            'kitchen: stock movement items' => ['kitchen', 'inventory.stock.view', '/api/v1/catalogue/inventory-items'],
        ];
    }

    /** @dataProvider lookups */
    public function test_a_page_the_role_may_open_can_load_its_lookups(string $role, string $page, string $url): void
    {
        $user = $this->as($role);

        // The role really is allowed on the page...
        $this->assertTrue($user->can($page), "{$role} should have {$page}");

        // ...so the list the page is built from must load.
        $this->actingAs($user, 'user')->getJson($url)->assertOk();
    }
}
