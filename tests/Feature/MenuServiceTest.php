<?php

namespace Tests\Feature;

use App\Models\Category;
use App\Models\MenuItem;
use App\Models\MenuItemVariant;
use App\Models\Modifier;
use App\Models\ModifierGroup;
use App\Models\Tenant;
use App\Models\User;
use App\Services\MenuService;
use App\Services\TenantProvisioningService;
use App\Support\TenantContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class MenuServiceTest extends TestCase
{
    use RefreshDatabase;

    protected Tenant $tenant;

    protected function setUp(): void
    {
        parent::setUp();

        $this->tenant = app(TenantProvisioningService::class)->provision([
            'name' => 'Menu Service Test Restaurant',
            'slug' => 'menu-service-test',
            'admin_name' => 'Admin',
            'admin_email' => 'admin@menu-service.test',
            'admin_password' => 'password',
        ]);

        app(TenantContext::class)->set($this->tenant->id);
    }

    protected function item(string $name): MenuItem
    {
        $category = Category::firstOrCreate([
            'name' => 'Mains',
        ], [
            'sort_order' => 0,
            'is_active' => true,
        ]);

        $item = MenuItem::create([
            'category_id' => $category->id,
            'name' => $name,
            'is_active' => true,
            'is_available' => true,
        ]);

        MenuItemVariant::create([
            'menu_item_id' => $item->id,
            'name' => 'Regular',
            'price' => 10000,
            'is_default' => true,
            'is_active' => true,
            'sort_order' => 0,
        ]);

        return $item;
    }

    protected function group(string $name, bool $appliesToAll = false): ModifierGroup
    {
        $group = ModifierGroup::create([
            'name' => $name,
            'selection_type' => ModifierGroup::SELECTION_SINGLE,
            'applies_to_all' => $appliesToAll,
            'is_active' => true,
        ]);

        Modifier::create([
            'modifier_group_id' => $group->id,
            'name' => 'Extra option',
            'price_delta' => 1000,
            'is_active' => true,
            'is_default' => false,
            'sort_order' => 0,
        ]);

        return $group;
    }

    public function test_an_add_on_is_only_in_the_menu_for_the_product_it_is_attached_to(): void
    {
        $withAddOn = $this->item('Pizza');
        $withoutAddOn = $this->item('Salad');
        $group = $this->group('Toppings');

        $withAddOn->modifierGroups()->attach($group->id, [
            'tenant_id' => $this->tenant->id,
            'min_selections' => 1,
            'max_selections' => 1,
            'is_required' => true,
            'sort_order' => 0,
        ]);

        // The legacy flag must not leak this group to every product.
        $this->group('Legacy all-products group', true);

        app(MenuService::class)->flush($this->tenant->id);
        $items = collect(app(MenuService::class)->forTenant($this->tenant)['categories'])
            ->flatMap(fn ($category) => $category['items']);

        $this->assertCount(1, $items->firstWhere('name', 'Pizza')['modifier_groups']);
        $this->assertSame([], $items->firstWhere('name', 'Salad')['modifier_groups']->all());
    }

    public function test_groups_without_active_options_are_not_sent_to_the_till(): void
    {
        $item = $this->item('Pizza');
        $group = ModifierGroup::create([
            'name' => 'Empty toppings',
            'selection_type' => ModifierGroup::SELECTION_SINGLE,
            'is_active' => true,
        ]);

        $item->modifierGroups()->attach($group->id, [
            'tenant_id' => $this->tenant->id,
            'min_selections' => 0,
            'is_required' => false,
            'sort_order' => 0,
        ]);

        app(MenuService::class)->flush($this->tenant->id);
        $menu = app(MenuService::class)->forTenant($this->tenant);
        $pizza = collect($menu['categories'])->flatMap(fn ($category) => $category['items'])->firstWhere('name', 'Pizza');

        $this->assertSame([], $pizza['modifier_groups']->all());
    }

    public function test_a_disabled_assignment_stays_assigned_but_is_hidden_from_the_till(): void
    {
        $item = $this->item('Pizza');
        $group = $this->group('Toppings');

        $item->modifierGroups()->attach($group->id, [
            'tenant_id' => $this->tenant->id,
            'min_selections' => 1,
            'is_required' => true,
            'is_enabled' => false,
            'sort_order' => 0,
        ]);

        app(MenuService::class)->flush($this->tenant->id);
        $menu = app(MenuService::class)->forTenant($this->tenant);
        $pizza = collect($menu['categories'])->flatMap(fn ($category) => $category['items'])->firstWhere('name', 'Pizza');

        $this->assertSame([], $pizza['modifier_groups']->all());
        $this->assertDatabaseHas('menu_item_modifier_group', [
            'menu_item_id' => $item->id,
            'modifier_group_id' => $group->id,
            'is_enabled' => false,
        ]);
    }
}
