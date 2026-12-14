<?php

namespace Tests\Feature;

use App\Models\Category;
use App\Models\InventoryItem;
use App\Models\MenuItem;
use App\Models\MenuItemVariant;
use App\Models\StockMovement;
use App\Models\Tenant;
use App\Models\Unit;
use App\Models\User;
use App\Services\TenantProvisioningService;
use App\Support\TenantContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class RecipeReportTest extends TestCase
{
    use RefreshDatabase;

    protected Tenant $tenant;

    protected User $user;

    protected function setUp(): void
    {
        parent::setUp();

        $this->tenant = app(TenantProvisioningService::class)->provision([
            'name' => 'Recipe Report Restaurant',
            'slug' => 'recipe-report-test',
            'admin_name' => 'Admin',
            'admin_email' => 'admin@recipe-report.test',
            'admin_password' => 'password',
        ]);

        app(TenantContext::class)->set($this->tenant->id);
        $this->user = User::where('tenant_id', $this->tenant->id)->firstOrFail();
    }

    public function test_all_recipe_report_tabs_return_cost_usage_and_history_data(): void
    {
        $category = Category::create([
            'tenant_id' => $this->tenant->id,
            'name' => 'Mains',
            'is_active' => true,
        ]);
        $menuItem = MenuItem::create([
            'tenant_id' => $this->tenant->id,
            'category_id' => $category->id,
            'name' => 'Report Pizza',
            'is_active' => true,
            'is_available' => true,
        ]);
        $variant = MenuItemVariant::create([
            'tenant_id' => $this->tenant->id,
            'menu_item_id' => $menuItem->id,
            'name' => 'Regular',
            'price' => 10000,
            'is_active' => true,
        ]);
        $flour = InventoryItem::create([
            'tenant_id' => $this->tenant->id,
            'base_unit_id' => Unit::where('code', 'g')->firstOrFail()->id,
            'name' => 'Report Flour',
            'cost_per_base_unit' => 100,
            'is_active' => true,
        ]);

        $this->actingAs($this->user, 'user')
            ->putJson("/api/v1/catalogue/variants/{$variant->id}/recipe", [
                'lines' => [[
                    'inventory_item_id' => $flour->id,
                    'unit_id' => $flour->base_unit_id,
                    'quantity' => 2,
                    'waste_pct' => 0,
                ]],
            ])
            ->assertOk();

        StockMovement::create([
            'tenant_id' => $this->tenant->id,
            'inventory_item_id' => $flour->id,
            'type' => StockMovement::TYPE_PURCHASE,
            'quantity_base' => 10,
            'unit_cost' => 100,
            'value' => 1000,
            'business_date' => now()->toDateString(),
        ]);
        StockMovement::create([
            'tenant_id' => $this->tenant->id,
            'inventory_item_id' => $flour->id,
            'type' => StockMovement::TYPE_SALE,
            'quantity_base' => -2,
            'unit_cost' => 100,
            'value' => -200,
            'source_type' => 'order',
            'source_id' => 'order-report-1',
            'business_date' => now()->toDateString(),
        ]);

        $response = $this->actingAs($this->user, 'user')
            ->getJson('/api/v1/reports/recipe-reports?from='.now()->toDateString().'&to='.now()->toDateString())
            ->assertOk();

        $response->assertJsonPath('data.overview.0.recipe_cost', 200);
        $response->assertJsonPath('data.breakdown.0.ingredient', 'Report Flour');
        $response->assertJsonPath('data.usage.0.quantity_used', 2);
        $response->assertJsonPath('data.usage.0.consumed_cost', 200);
        $response->assertJsonPath('data.profitability.0.margin', 9800);
        $response->assertJsonFragment(['event' => 'Purchase']);
        $response->assertJsonFragment(['event' => 'Cost changed']);
        $response->assertJsonPath('meta.kpis.recipes', 1);
    }

    public function test_ingredient_usage_leaves_out_stock_a_void_put_back(): void
    {
        // Run 2: #1016 was sold, then voided - its stock came back to the shelf.
        $flour = InventoryItem::create([
            'tenant_id' => $this->tenant->id,
            'base_unit_id' => Unit::where('code', 'g')->firstOrFail()->id,
            'name' => 'Usage Flour',
            'cost_per_base_unit' => 100,
            'is_active' => true,
        ]);
        $move = fn (string $type, float $qty, string $order) => StockMovement::create([
            'tenant_id' => $this->tenant->id, 'inventory_item_id' => $flour->id, 'type' => $type,
            'quantity_base' => $qty, 'unit_cost' => 100, 'value' => (int) round($qty * 100),
            'source_type' => 'order', 'source_id' => $order, 'business_date' => now()->toDateString(),
        ]);
        $move(StockMovement::TYPE_SALE, -2, 'order-kept');
        $move(StockMovement::TYPE_SALE, -3, 'order-voided');
        $move(StockMovement::TYPE_SALE_REVERSAL, 3, 'order-voided');

        $response = $this->actingAs($this->user, 'user')
            ->getJson('/api/v1/reports/recipe-reports?from='.now()->toDateString().'&to='.now()->toDateString())
            ->assertOk();

        // Only what was really consumed: the kept sale.
        $usage = collect($response->json('data.usage'))->firstWhere('ingredient', 'Usage Flour');
        $this->assertEquals(2, $usage['quantity_used']);
        $this->assertSame(200, $usage['consumed_cost']);
        $this->assertSame(1, $usage['orders']);
        $response->assertJsonPath('meta.kpis.ingredient_usage_cost', 200);
    }

    public function test_recipe_report_filters_by_menu_category_and_ingredient(): void
    {
        $category = Category::create([
            'tenant_id' => $this->tenant->id,
            'name' => 'Filtered mains',
            'is_active' => true,
        ]);
        $menuItem = MenuItem::create([
            'tenant_id' => $this->tenant->id,
            'category_id' => $category->id,
            'name' => 'Filtered dish',
            'is_active' => true,
            'is_available' => true,
        ]);
        $variant = MenuItemVariant::create([
            'tenant_id' => $this->tenant->id,
            'menu_item_id' => $menuItem->id,
            'name' => 'Regular',
            'price' => 10000,
            'is_active' => true,
        ]);
        $flour = InventoryItem::create([
            'tenant_id' => $this->tenant->id,
            'base_unit_id' => Unit::where('code', 'g')->firstOrFail()->id,
            'name' => 'Filtered flour',
            'cost_per_base_unit' => 100,
            'is_active' => true,
        ]);

        $this->actingAs($this->user, 'user')
            ->putJson("/api/v1/catalogue/variants/{$variant->id}/recipe", [
                'lines' => [[
                    'inventory_item_id' => $flour->id,
                    'unit_id' => $flour->base_unit_id,
                    'quantity' => 1,
                ]],
            ])
            ->assertOk();

        $this->actingAs($this->user, 'user')
            ->getJson('/api/v1/reports/recipe-reports?category_id='.$category->id.'&inventory_item_id='.$flour->id)
            ->assertOk()
            ->assertJsonCount(1, 'data.overview')
            ->assertJsonCount(1, 'data.breakdown');
    }
}
