<?php

namespace Tests\Feature;

use App\Models\Category;
use App\Models\MenuItem;
use App\Models\MenuItemVariant;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\PriceRule;
use App\Models\Tenant;
use App\Models\User;
use App\Services\OrderService;
use App\Services\TenantProvisioningService;
use App\Support\TenantContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Price rules: what they cost, and whether they are firing.
 *
 * A rule does not write a discount onto the line — it lowers unit_price and
 * records itself — so what it GAVE AWAY is the gap from the menu price
 * snapshotted on the line at the sale. Every figure on these screens is built
 * from that.
 */
class PriceRuleTest extends TestCase
{
    use RefreshDatabase;

    protected Tenant $tenant;

    protected User $user;

    protected MenuItemVariant $variant;

    protected function setUp(): void
    {
        parent::setUp();

        $this->tenant = app(TenantProvisioningService::class)->provision([
            'name' => 'Pricing Test Restaurant',
            'slug' => 'pricing-test',
            'admin_name' => 'Admin',
            'admin_email' => 'admin@pricing.test',
            'admin_password' => 'password',
        ]);

        app(TenantContext::class)->set($this->tenant->id);

        $this->user = User::where('tenant_id', $this->tenant->id)->firstOrFail();

        $category = Category::firstOrCreate(['name' => 'Drinks'], ['sort_order' => 0, 'is_active' => true]);
        $item = MenuItem::create([
            'tenant_id' => $this->tenant->id,
            'category_id' => $category->id,
            'name' => 'Cola',
            'is_active' => true,
            'is_available' => true,
        ]);
        // Rs 100 a bottle keeps the arithmetic in these tests readable.
        $this->variant = MenuItemVariant::create([
            'tenant_id' => $this->tenant->id,
            'menu_item_id' => $item->id,
            'name' => 'Regular',
            'price' => 10000,
            'is_default' => true,
            'sort_order' => 0,
        ]);
    }

    protected function rule(array $attributes = [], array $conditions = []): PriceRule
    {
        $rule = PriceRule::create(array_merge([
            'tenant_id' => $this->tenant->id,
            'name' => 'Happy hour',
            'scope' => PriceRule::SCOPE_ITEM,
            'discount_type' => 'percent',
            'discount_value' => 20,
            'priority' => 100,
            'stackable' => false,
            'is_active' => true,
        ], $attributes));

        foreach ($conditions as $condition) {
            $rule->conditions()->create([
                'tenant_id' => $this->tenant->id,
                'type' => $condition['type'],
                'payload' => $condition['payload'],
            ]);
        }

        return $rule->fresh('conditions');
    }

    /** One completed sale of one bottle, priced through the rules. */
    protected function sellOne(): Order
    {
        $orders = app(OrderService::class);
        // open() takes the attrs only — the tenant comes from the context that
        // setUp() has already switched to.
        $order = $orders->open(['order_type' => 'dine_in']);
        $orders->syncItems($order, [[
            'variant_id' => $this->variant->id,
            'quantity' => 1,
        ]]);
        $order->refresh()->update(['status' => Order::STATUS_COMPLETED, 'completed_at' => now()]);

        return $order->fresh();
    }

    protected function index(string $query = ''): array
    {
        return $this->actingAs($this->user, 'user')
            ->getJson('/api/v1/pricing/price-rules'.($query ? "?{$query}" : ''))
            ->assertOk()
            ->json();
    }

    public function test_the_list_counts_rules_and_what_is_firing(): void
    {
        $this->rule(['name' => 'Happy hour']);
        // Off, so it can never fire.
        $this->rule(['name' => 'Old promo', 'is_active' => false]);
        // Live, but only on Sundays — firing depends on the day, so it is
        // conditioned on a day that cannot also be today.
        $this->rule(['name' => 'Weekend deal'], [[
            'type' => 'day_of_week',
            'payload' => ['days' => [(int) now()->isoWeekday() % 7 + 1]],
        ]]);

        $kpis = $this->index()['meta']['kpis'];

        $this->assertSame(3, $kpis['total']);
        $this->assertSame(2, $kpis['live']);
        // Only the unconditional live one is firing.
        $this->assertSame(1, $kpis['firing_now']);
        $this->assertSame(0, $kpis['used']);
        $this->assertSame(0, $kpis['given_away']);
    }

    public function test_the_list_filters_by_search_scope_and_status(): void
    {
        $this->rule(['name' => 'Happy hour']);
        $this->rule(['name' => 'Big spender', 'scope' => PriceRule::SCOPE_ORDER, 'is_active' => false]);

        $this->assertSame(['Happy hour'], array_column($this->index('q=happy')['data'], 'name'));
        $this->assertSame(['Big spender'], array_column($this->index('scope=order')['data'], 'name'));
        $this->assertSame(['Happy hour'], array_column($this->index('is_active=1')['data'], 'name'));

        // KPIs are counted over every rule, not the filtered list.
        $this->assertSame(2, $this->index('is_active=1')['meta']['kpis']['total']);
    }

    public function test_a_rule_reports_what_it_gave_away(): void
    {
        $rule = $this->rule();
        $this->sellOne();

        $row = collect($this->index()['data'])->firstWhere('id', $rule->id);

        $this->assertSame(1, $row['usage']['orders']);
        $this->assertSame(1, $row['usage']['lines']);
        // Rs 100 sold at 20% off: charged Rs 80, gave away Rs 20.
        $this->assertSame(8000, $row['usage']['revenue']);
        $this->assertSame(2000, $row['usage']['giveaway']);
        $this->assertSame(2000, $this->index()['meta']['kpis']['given_away']);
    }

    public function test_the_rule_page_lists_the_orders_it_priced(): void
    {
        $rule = $this->rule();
        $order = $this->sellOne();

        $data = $this->actingAs($this->user, 'user')
            ->getJson("/api/v1/pricing/price-rules/{$rule->id}")
            ->assertOk()
            ->json('data');

        $this->assertSame(1, $data['usage']['orders']);
        $this->assertSame(2000, $data['usage']['giveaway']);
        $this->assertCount(1, $data['recent_orders']);
        $this->assertSame($order->order_number, $data['recent_orders'][0]['order_number']);
        $this->assertSame(2000, $data['recent_orders'][0]['giveaway']);
    }

    public function test_an_order_rule_lists_the_bills_it_discounted(): void
    {
        // Rs 20 off the whole bill — a rule that discounts the ORDER, never a
        // line, so only orders.price_rule_id can connect it to its sales.
        $rule = $this->rule([
            'name' => 'Big spender',
            'scope' => PriceRule::SCOPE_ORDER,
            'discount_type' => 'amount',
            'discount_value' => 2000,
        ]);
        $order = $this->sellOne();

        // The whole-bill deal is snapshotted onto the order, not its lines.
        $this->assertSame('rule', $order->discount_type);
        $this->assertSame($rule->id, $order->price_rule_id);
        $this->assertNull(OrderItem::where('price_rule_id', $rule->id)->first());

        $data = $this->actingAs($this->user, 'user')
            ->getJson("/api/v1/pricing/price-rules/{$rule->id}")
            ->assertOk()
            ->json('data');

        // Rs 100 bill less Rs 20: charged Rs 80, gave away Rs 20.
        $this->assertSame(1, $data['usage']['orders']);
        $this->assertSame(8000, $data['usage']['revenue']);
        $this->assertSame(2000, $data['usage']['giveaway']);
        $this->assertCount(1, $data['recent_orders']);
        $this->assertSame($order->order_number, $data['recent_orders'][0]['order_number']);
        $this->assertSame(8000, $data['recent_orders'][0]['revenue']);
        $this->assertSame(2000, $data['recent_orders'][0]['giveaway']);
    }

    public function test_the_list_reports_an_order_rules_usage_too(): void
    {
        $rule = $this->rule([
            'name' => 'Big spender',
            'scope' => PriceRule::SCOPE_ORDER,
            'discount_type' => 'amount',
            'discount_value' => 2000,
        ]);
        $this->sellOne();

        $row = collect($this->index()['data'])->firstWhere('id', $rule->id);

        $this->assertSame(1, $row['usage']['orders']);
        $this->assertSame(2000, $row['usage']['giveaway']);
        $this->assertSame(2000, $this->index()['meta']['kpis']['given_away']);
    }

    public function test_the_preview_says_which_condition_stopped_a_rule(): void
    {
        $this->rule(['name' => 'Happy hour'], [
            ['type' => 'time_window', 'payload' => ['from' => '15:00', 'to' => '18:00']],
            ['type' => 'order_type', 'payload' => ['types' => ['dine_in']]],
        ]);

        $data = $this->actingAs($this->user, 'user')
            ->getJson('/api/v1/pricing/price-rules/preview?at='.urlencode('2026-09-08 20:00:00').'&order_type=dine_in')
            ->assertOk()
            ->json();

        $rule = $data['data']['item'][0];

        $this->assertFalse($rule['fires']);
        // The window failed at 20:00; the order type still held.
        $this->assertFalse($rule['conditions'][0]['passes']);
        $this->assertTrue($rule['conditions'][1]['passes']);
        $this->assertSame(0, $data['meta']['firing']);
    }

    public function test_the_preview_can_be_asked_about_another_moment(): void
    {
        $this->rule(['name' => 'Happy hour'], [
            ['type' => 'time_window', 'payload' => ['from' => '15:00', 'to' => '18:00']],
        ]);

        $data = $this->actingAs($this->user, 'user')
            ->getJson('/api/v1/pricing/price-rules/preview?at='.urlencode('2026-09-08 16:30:00'))
            ->assertOk()
            ->json();

        $this->assertTrue($data['data']['item'][0]['fires']);
        $this->assertSame(1, $data['meta']['firing']);
    }

    public function test_a_rule_that_priced_a_sale_is_switched_off_rather_than_deleted(): void
    {
        $rule = $this->rule();
        $this->sellOne();

        $this->actingAs($this->user, 'user')
            ->deleteJson("/api/v1/pricing/price-rules/{$rule->id}")
            ->assertOk();

        // Still there — the sold lines point at it — but no longer live.
        $this->assertFalse($rule->fresh()->is_active);
    }

    public function test_an_unused_rule_is_deleted_outright(): void
    {
        $rule = $this->rule();

        $this->actingAs($this->user, 'user')
            ->deleteJson("/api/v1/pricing/price-rules/{$rule->id}")
            ->assertOk();

        $this->assertNull($rule->fresh());
    }

    public function test_a_manual_discount_stacks_on_top_of_the_order_rule_discount(): void
    {
        // Rs 20 off the whole bill — an order-scope rule.
        $rule = $this->rule([
            'name' => 'Big spender',
            'scope' => PriceRule::SCOPE_ORDER,
            'discount_type' => 'amount',
            'discount_value' => 2000,
        ]);

        $orders = app(OrderService::class);
        $order = $orders->open(['order_type' => 'dine_in']);
        $orders->syncItems($order, [['variant_id' => $this->variant->id, 'quantity' => 1]]);
        $order->refresh();

        // The rule has already priced the bill (Rs 20 off Rs 100).
        $this->assertSame('rule', $order->discount_type);
        $this->assertSame(2000, (int) $order->discount_total);
        $this->assertSame($rule->id, $order->price_rule_id);

        // A manager then adds Rs 30 on top — the rule's Rs 20 is NOT thrown
        // away; the guest gets both, capped at the subtotal.
        $orders->applyDiscount($order, 'amount', 3000, 'VIP guest');
        $order->refresh();

        $this->assertSame(5000, (int) $order->discount_total);
        $this->assertSame('amount', $order->discount_type);
        $this->assertSame('VIP guest', $order->discount_reason);
        $this->assertSame($rule->id, $order->price_rule_id);
        $this->assertSame(5000, (int) $order->total);
    }

    public function test_the_reports_count_what_the_rules_gave_away(): void
    {
        $this->rule();
        $order = $this->sellOne();
        // Keep the fixture representative of older sales, before the source
        // column was always populated on the order line.
        $order->items()->update(['discount_source' => null]);

        $today = now()->toDateString();

        $uptake = $this->actingAs($this->user, 'user')
            ->getJson("/api/v1/reports/promotion-uptake?from={$today}&to={$today}")
            ->assertOk()
            ->json();

        $this->assertSame(2000, $uptake['data'][0]['giveaway']);
        $this->assertSame(2000, $uptake['meta']['giveaway']);
        $this->assertSame(1, $uptake['meta']['orders']);

        $sources = $this->actingAs($this->user, 'user')
            ->getJson("/api/v1/reports/discounts-by-source?from={$today}&to={$today}")
            ->assertOk()
            ->json();

        // The rule row used to report 0: a rule writes no line_discount.
        $rules = collect($sources['data'])->firstWhere('source', 'rule');
        $this->assertSame(1, $rules['lines']);
        $this->assertSame(1, $rules['quantity']);
        $this->assertSame(8000, $rules['revenue']);
        $this->assertSame(2000, $rules['discount']);
        $this->assertSame(2000, $sources['meta']['total_discount']);
    }

    public function test_the_promotion_report_includes_whole_bill_rules(): void
    {
        $rule = $this->rule([
            'name' => 'Big spender',
            'scope' => PriceRule::SCOPE_ORDER,
            'discount_type' => 'amount',
            'discount_value' => 2000,
        ]);
        $this->sellOne();

        $today = now()->toDateString();
        $report = $this->actingAs($this->user, 'user')
            ->getJson("/api/v1/reports/promotion-uptake?from={$today}&to={$today}")
            ->assertOk()
            ->json();

        $row = collect($report['data'])->firstWhere('price_rule_id', $rule->id);

        $this->assertSame('Big spender', $row['rule']);
        $this->assertSame(1, $row['orders']);
        $this->assertSame(1, $row['lines']);
        $this->assertSame(8000, $row['revenue']);
        $this->assertSame(2000, $row['giveaway']);
        $this->assertSame(100, $report['meta']['uptake_pct']);

        $sources = $this->actingAs($this->user, 'user')
            ->getJson("/api/v1/reports/discounts-by-source?from={$today}&to={$today}")
            ->assertOk()
            ->json();
        $orderLevel = collect($sources['data'])->firstWhere('source', 'order_level');

        $this->assertSame(1, $orderLevel['lines']);
        $this->assertSame(1, $orderLevel['quantity']);
        $this->assertSame(8000, $orderLevel['revenue']);
        $this->assertSame(2000, $orderLevel['discount']);
    }

    public function test_conditions_are_checked_by_their_type(): void
    {
        $save = fn (array $conditions) => $this->actingAs($this->user, 'user')->postJson('/api/v1/pricing/price-rules', [
            'name' => 'Rule '.uniqid(),
            'scope' => 'item',
            'discount_type' => 'percent',
            'discount_value' => 10,
            'conditions' => $conditions,
        ]);

        // A promotion that could never run, and a time that does not exist.
        $save([
            ['type' => 'date_range', 'payload' => ['from' => '2026-10-10', 'to' => '2026-10-01']],
            ['type' => 'time_window', 'payload' => ['from' => '25:99', 'to' => '18:00']],
        ])->assertStatus(422)->assertJsonValidationErrors(['conditions.0.payload.to', 'conditions.1.payload.from']);

        $save([['type' => 'day_of_week', 'payload' => ['days' => [0, 8]]]])
            ->assertStatus(422)->assertJsonValidationErrors('conditions.0.payload.days.0');
        $save([['type' => 'order_type', 'payload' => ['types' => ['drive_thru']]]])
            ->assertStatus(422)->assertJsonValidationErrors('conditions.0.payload.types.0');
        $save([['type' => 'min_spend', 'payload' => ['amount' => 0]]])
            ->assertStatus(422)->assertJsonValidationErrors('conditions.0.payload.amount');

        // Real ones save — including a happy hour that runs past midnight.
        $save([
            ['type' => 'date_range', 'payload' => ['from' => '2026-10-01', 'to' => '2026-10-10']],
            ['type' => 'time_window', 'payload' => ['from' => '22:00', 'to' => '02:00']],
            ['type' => 'day_of_week', 'payload' => ['days' => [5, 6, 7]]],
            ['type' => 'order_type', 'payload' => ['types' => ['dine_in', 'takeaway']]],
            ['type' => 'min_spend', 'payload' => ['amount' => 150000]],
        ])->assertCreated();
    }

    public function test_a_percentage_rule_cannot_take_off_more_than_everything(): void
    {
        $save = fn (string $type, $value) => $this->actingAs($this->user, 'user')->postJson('/api/v1/pricing/price-rules', [
            'name' => 'Rule '.uniqid(),
            'scope' => 'item',
            'discount_type' => $type,
            'discount_value' => $value,
        ]);

        // 150% off would price the item at nothing.
        $save('percent', 150)->assertStatus(422)->assertJsonValidationErrors('discount_value');
        $save('percent', 100)->assertCreated();

        // An amount is money, not a share — 150 there is just Rs 1.50.
        $save('amount', 150)->assertCreated();
    }
}
