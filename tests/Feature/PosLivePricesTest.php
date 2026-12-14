<?php

namespace Tests\Feature;

use App\Models\Category;
use App\Models\MenuItem;
use App\Models\MenuItemVariant;
use App\Models\PriceRule;
use App\Models\Tenant;
use App\Models\User;
use App\Services\TenantProvisioningService;
use App\Support\TenantContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * POS-006: the till's cart has to show what the bill will actually charge.
 * A live price rule changes a variant's price; the till reads today's prices
 * from the server instead of pricing the cart off the menu's list prices.
 */
class PosLivePricesTest extends TestCase
{
    use RefreshDatabase;

    protected Tenant $tenant;

    protected User $user;

    protected MenuItemVariant $cola;

    protected MenuItemVariant $burger;

    protected function setUp(): void
    {
        parent::setUp();

        $this->tenant = app(TenantProvisioningService::class)->provision([
            'name' => 'Live Price Restaurant',
            'slug' => 'live-price-test',
            'admin_name' => 'Admin',
            'admin_email' => 'admin@live-price.test',
            'admin_password' => 'password',
        ]);
        app(TenantContext::class)->set($this->tenant->id);
        $this->user = User::where('tenant_id', $this->tenant->id)->firstOrFail();

        $drinks = Category::create(['tenant_id' => $this->tenant->id, 'name' => 'Drinks', 'is_active' => true]);
        $mains = Category::create(['tenant_id' => $this->tenant->id, 'name' => 'Mains', 'is_active' => true]);

        $this->cola = $this->variant('Cola', 15000, $drinks->id);
        $this->burger = $this->variant('Burger', 50000, $mains->id);

        // QA-Rule Drinks 10%: live, on the Drinks category.
        PriceRule::create([
            'tenant_id' => $this->tenant->id,
            'name' => 'Drinks 10%',
            'scope' => PriceRule::SCOPE_ITEM,
            'target_type' => PriceRule::TARGET_CATEGORY,
            'target_id' => $drinks->id,
            'discount_type' => PriceRule::TYPE_PERCENT,
            'discount_value' => 10,
            'priority' => 100,
            'stackable' => false,
            'is_active' => true,
        ]);
    }

    protected function variant(string $name, int $price, int $categoryId): MenuItemVariant
    {
        $item = MenuItem::create([
            'tenant_id' => $this->tenant->id, 'name' => $name, 'category_id' => $categoryId,
            'is_active' => true, 'is_available' => true,
        ]);

        return MenuItemVariant::create([
            'tenant_id' => $this->tenant->id, 'menu_item_id' => $item->id, 'name' => 'Regular',
            'price' => $price, 'is_default' => true, 'is_active' => true,
        ]);
    }

    public function test_the_till_gets_todays_prices_with_live_rules_applied(): void
    {
        $prices = $this->actingAs($this->user, 'user')
            ->getJson('/api/v1/menu/prices?order_type=takeaway')
            ->assertOk()
            ->json('data');

        // Cola 150 less 10% = 135; the burger has no rule and stays 500.
        $this->assertSame(13500, $prices[(string) $this->cola->id]);
        $this->assertSame(50000, $prices[(string) $this->burger->id]);
    }
}
