<?php

namespace Tests\Feature;

use App\Models\Aggregator;
use App\Models\Category;
use App\Models\FiscalProfile;
use App\Models\MenuItem;
use App\Models\MenuItemVariant;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\Tenant;
use App\Models\User;
use App\Services\TenantProvisioningService;
use App\Support\TenantContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * PRC-001, PRC-002, RPT-002, INT-002 and INT-003 as QA found them.
 */
class PricingReportsIntegrationTest extends TestCase
{
    use RefreshDatabase;

    protected Tenant $tenant;

    protected User $user;

    protected Category $drinks;

    protected Category $burgers;

    protected MenuItemVariant $cola;

    protected MenuItemVariant $water;

    protected MenuItemVariant $burger;

    protected function setUp(): void
    {
        parent::setUp();

        $this->tenant = app(TenantProvisioningService::class)->provision([
            'name' => 'Pricing Restaurant',
            'slug' => 'pricing-test',
            'admin_name' => 'Admin',
            'admin_email' => 'admin@pricing.test',
            'admin_password' => 'password',
        ]);
        app(TenantContext::class)->set($this->tenant->id);
        $this->user = User::where('tenant_id', $this->tenant->id)->firstOrFail();

        $this->drinks = Category::create(['tenant_id' => $this->tenant->id, 'name' => 'Drinks', 'is_active' => true]);
        $this->burgers = Category::create(['tenant_id' => $this->tenant->id, 'name' => 'Burgers', 'is_active' => true]);
        $this->cola = $this->variant('Cola', 15000, $this->drinks);
        $this->water = $this->variant('Water', 8000, $this->drinks);
        $this->burger = $this->variant('Beef Burger', 65000, $this->burgers);
    }

    protected function variant(string $name, int $price, Category $category): MenuItemVariant
    {
        $item = MenuItem::create(['tenant_id' => $this->tenant->id, 'name' => $name, 'category_id' => $category->id, 'is_active' => true, 'is_available' => true]);

        return MenuItemVariant::create(['tenant_id' => $this->tenant->id, 'menu_item_id' => $item->id, 'name' => 'Regular', 'price' => $price, 'is_default' => true, 'is_active' => true]);
    }

    protected function combo(array $slots, int $price = 50000)
    {
        return $this->actingAs($this->user, 'user')->postJson('/api/v1/pricing/combos', [
            'name' => 'QA-CB '.uniqid(), 'price' => $price, 'is_active' => true, 'slots' => $slots,
        ]);
    }

    protected function slot(string $name, array $variants, int $min = 1, int $max = 1): array
    {
        return ['name' => $name, 'min_choices' => $min, 'max_choices' => $max, 'quantity' => 1,
            'options' => array_map(fn ($v) => ['menu_item_variant_id' => $v->id, 'price_delta' => 0], $variants)];
    }

    /* ---- PRC-001 --------------------------------------------------------- */

    public function test_a_combo_needs_sensible_slots(): void
    {
        // No slots at all.
        $this->combo([])->assertStatus(422);
        // Min above max.
        $this->combo([$this->slot('Drinks', [$this->cola, $this->water], 2, 1)])->assertStatus(422);
        // Max above the options on offer.
        $this->combo([$this->slot('Drinks', [$this->cola, $this->water], 1, 5)])->assertStatus(422);
        // A burger in the Drinks slot.
        $this->combo([$this->slot('Drinks', [$this->burger])])->assertStatus(422);

        // A proper one still saves.
        $this->combo([$this->slot('Drinks', [$this->cola, $this->water])])->assertCreated();
    }

    /* ---- PRC-002 --------------------------------------------------------- */

    public function test_a_price_rule_limited_to_a_category_needs_one_and_a_real_discount(): void
    {
        $rule = fn (array $extra) => $this->actingAs($this->user, 'user')->postJson('/api/v1/pricing/price-rules', $extra + [
            'name' => 'QA-Rule '.uniqid(), 'scope' => 'item', 'discount_type' => 'amount',
            'discount_value' => 5000, 'is_active' => true,
        ]);

        $rule(['target_type' => 'category', 'target_id' => null])->assertStatus(422)->assertJsonValidationErrors('target_id');
        $rule(['target_type' => 'category', 'target_id' => 999999])->assertStatus(422)->assertJsonValidationErrors('target_id');
        $rule(['target_type' => 'category', 'target_id' => $this->drinks->id, 'discount_value' => 0])
            ->assertStatus(422)->assertJsonValidationErrors('discount_value');

        $rule(['target_type' => 'category', 'target_id' => $this->drinks->id])->assertCreated();
    }

    /* ---- RPT-002 --------------------------------------------------------- */

    public function test_sales_report_columns_add_up(): void
    {
        // Rs 100 of lines (Rs 60 + Rs 40), Rs 10 off the order, 16% tax on the
        // Rs 90, a Rs 2.50 delivery fee and 10 paisa of rounding: Rs 107.
        $completedAt = now()->setTime(12, 0);
        $order = Order::create([
            'tenant_id' => $this->tenant->id, 'order_number' => 1001, 'order_type' => 'delivery',
            'status' => 'completed', 'cashier_id' => $this->user->id,
            'subtotal' => 10000, 'discount_total' => 1000, 'tax_total' => 1440,
            'delivery_fee' => 250, 'rounding_adjustment' => 10, 'total' => 10700,
            'completed_at' => $completedAt,
        ]);
        foreach ([[$this->cola, 6000], [$this->water, 4000]] as [$variant, $lineTotal]) {
            OrderItem::create([
                'tenant_id' => $this->tenant->id, 'order_id' => $order->id,
                'menu_item_id' => $variant->menu_item_id, 'name' => $variant->menuItem->name,
                'unit_price' => $lineTotal, 'unit_cost' => 0, 'quantity' => 1,
                'line_discount' => 0, 'line_total' => $lineTotal,
            ]);
        }
        $date = $completedAt->toDateString();

        $row = $this->actingAs($this->user, 'user')
            ->getJson("/api/v1/reports/sales-overview?from={$date}&to={$date}")->assertOk()->json('data.0');
        $this->assertSame(9000, $row['net_sales']);
        $this->assertSame(
            $row['total'],
            $row['net_sales'] + $row['tax'] + $row['delivery_fees'] + $row['rounding'],
            'Net + tax + delivery fee + rounding must equal the total',
        );

        // The order's Rs 10 discount is shared across its lines.
        $items = collect($this->actingAs($this->user, 'user')
            ->getJson("/api/v1/reports/sales-by-menu-item?from={$date}&to={$date}")->assertOk()->json('data'))
            ->keyBy('menu_item');
        $this->assertSame(600, $items['Cola']['discount']);
        $this->assertSame(400, $items['Water']['discount']);
        $this->assertSame(9000, $items->sum('net_sales'));
    }

    /* ---- INT-002 --------------------------------------------------------- */

    public function test_an_aggregator_code_is_made_by_the_server_and_names_are_unique(): void
    {
        $post = fn (array $data) => $this->actingAs($this->user, 'user')->postJson('/api/v1/aggregators', $data);

        // The code is made from the name; whatever was typed is ignored.
        $post(['name' => 'Food Panda', 'code' => 'qa agg!!'])->assertCreated();
        $this->assertSame('food-panda', Aggregator::where('name', 'Food Panda')->value('code'));

        $post(['name' => 'Food Panda'])->assertStatus(422)->assertJsonValidationErrors('name');
        // A different name making the same code gets a suffix.
        $post(['name' => 'Food-Panda'])->assertCreated();
        $this->assertSame('food-panda-2', Aggregator::where('name', 'Food-Panda')->value('code'));
    }

    public function test_an_unused_aggregator_can_be_deleted_and_a_used_one_cannot(): void
    {
        $unused = $this->actingAs($this->user, 'user')->postJson('/api/v1/aggregators', ['name' => 'Test Agg'])->json('data.id');
        $this->actingAs($this->user, 'user')->deleteJson("/api/v1/aggregators/{$unused}")->assertOk();
        $this->assertNull(Aggregator::find($unused));

        $used = $this->actingAs($this->user, 'user')->postJson('/api/v1/aggregators', ['name' => 'Busy Agg'])->json('data.id');
        Order::create(['tenant_id' => $this->tenant->id, 'order_number' => 2, 'order_type' => 'delivery', 'status' => 'completed', 'aggregator_id' => $used]);
        $this->actingAs($this->user, 'user')->deleteJson("/api/v1/aggregators/{$used}")->assertStatus(422);
        $this->assertNotNull(Aggregator::find($used));
    }

    /* ---- INT-003 --------------------------------------------------------- */

    public function test_fiscal_settings_need_a_real_url_and_credentials_before_going_live(): void
    {
        $save = fn (array $data) => $this->actingAs($this->user, 'user')->putJson('/api/v1/fiscal/profile', $data + [
            'provider' => 'fbr', 'environment' => 'sandbox', 'is_enabled' => false,
        ]);

        $save(['endpoint' => 'not a url'])->assertStatus(422)->assertJsonValidationErrors('endpoint');
        // Live filing with the authority needs a POS id and credentials.
        $save(['environment' => 'production', 'is_enabled' => true, 'pos_id' => null])
            ->assertStatus(422)->assertJsonValidationErrors(['pos_id', 'credentials']);
        // Filing cannot be switched on without a provider.
        $save(['provider' => 'none', 'is_enabled' => true])->assertStatus(422)->assertJsonValidationErrors('provider');

        $save(['endpoint' => 'https://esp.fbr.gov.pk/api', 'environment' => 'production', 'is_enabled' => true,
            'pos_id' => '123456', 'credentials' => ['token' => 'secret']])->assertOk();
        $this->assertTrue((bool) FiscalProfile::firstOrFail()->is_enabled);
    }
}
