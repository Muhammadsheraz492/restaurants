<?php

namespace Tests\Feature;

use App\Models\Branch;
use App\Models\Combo;
use App\Models\ComboSlot;
use App\Models\ComboSlotOption;
use App\Models\MenuItem;
use App\Models\MenuItemVariant;
use App\Models\Order;
use App\Models\RegisterSession;
use App\Models\Station;
use App\Models\Tenant;
use App\Models\User;
use App\Services\ComboService;
use App\Services\OrderService;
use App\Services\TenantProvisioningService;
use App\Support\TenantContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * The name on an order line — and so on the kitchen slip and the receipt —
 * only carries the size in brackets when the product has sizes to choose from.
 */
class OrderLineNameTest extends TestCase
{
    use RefreshDatabase;

    protected Tenant $tenant;

    protected User $user;

    protected function setUp(): void
    {
        parent::setUp();

        $this->tenant = app(TenantProvisioningService::class)->provision([
            'name' => 'Line Name Restaurant',
            'slug' => 'line-name',
            'admin_name' => 'Admin',
            'admin_email' => 'admin@line-name.test',
            'admin_password' => 'password',
        ]);
        app(TenantContext::class)->set($this->tenant->id);

        $this->user = User::where('tenant_id', $this->tenant->id)->firstOrFail();
        $branch = Branch::where('tenant_id', $this->tenant->id)->firstOrFail();

        RegisterSession::create([
            'tenant_id' => $this->tenant->id,
            'branch_id' => $branch->id,
            'cashier_id' => $this->user->id,
            'opened_by' => $this->user->id,
            'business_date' => now()->toDateString(),
            'status' => RegisterSession::STATUS_OPEN,
            'opening_float' => 0,
            'opened_at' => now(),
        ]);
        Station::firstOrCreate(
            ['tenant_id' => $this->tenant->id, 'branch_id' => $branch->id, 'name' => 'Kitchen'],
            ['code' => 'KITCHEN', 'is_active' => true, 'is_default' => true],
        );
    }

    /** @param  array<string, bool>  $variants  name => active */
    private function product(string $name, array $variants): MenuItem
    {
        $item = MenuItem::create(['tenant_id' => $this->tenant->id, 'name' => $name, 'is_active' => true, 'is_available' => true]);
        $i = 0;
        foreach ($variants as $variant => $active) {
            MenuItemVariant::create([
                'tenant_id' => $this->tenant->id, 'menu_item_id' => $item->id, 'name' => $variant,
                'price' => 50000 + $i * 10000, 'is_default' => $i === 0, 'is_active' => $active, 'sort_order' => $i++,
            ]);
        }

        return $item;
    }

    private function lineName(MenuItem $item, string $variant): string
    {
        $variantId = MenuItemVariant::where('menu_item_id', $item->id)->where('name', $variant)->value('id');

        $id = $this->actingAs($this->user, 'user')
            ->postJson('/api/v1/orders', ['order_type' => 'takeaway'])
            ->assertCreated()
            ->json('data.id');

        $this->actingAs($this->user, 'user')
            ->putJson("/api/v1/orders/{$id}", ['items' => [['variant_id' => $variantId, 'quantity' => 1]]])
            ->assertOk();

        return Order::findOrFail($id)->items()->firstOrFail()->name;
    }

    public function test_a_product_with_one_variant_prints_just_its_name(): void
    {
        $item = $this->product('Zinger Burger', ['Single' => true]);

        $this->assertSame('Zinger Burger', $this->lineName($item, 'Single'));
    }

    public function test_a_variant_named_after_its_product_is_not_repeated(): void
    {
        $item = $this->product('Zinger Burger', ['Zinger Burger' => true, 'Double' => true]);

        $this->assertSame('Zinger Burger', $this->lineName($item, 'Zinger Burger'));
    }

    public function test_an_inactive_variant_does_not_count_as_a_choice(): void
    {
        $item = $this->product('Patty Burger', ['Single' => true, 'Double' => false]);

        $this->assertSame('Patty Burger', $this->lineName($item, 'Single'));
    }

    public function test_a_deal_part_with_one_variant_is_not_repeated(): void
    {
        // The receipt that prompted this: "Deal 12 · Small - Shawarma (Small - Shawarma)".
        $item = $this->product('Small - Shawarma', ['Small - Shawarma' => true]);
        $variant = MenuItemVariant::where('menu_item_id', $item->id)->sole();

        $combo = Combo::create(['tenant_id' => $this->tenant->id, 'name' => 'Deal 12', 'price' => 75000, 'is_active' => true]);
        $slot = ComboSlot::create([
            'tenant_id' => $this->tenant->id, 'combo_id' => $combo->id, 'name' => 'Main',
            'min_choices' => 1, 'max_choices' => 1, 'quantity' => 1, 'sort_order' => 0,
        ]);
        ComboSlotOption::create([
            'tenant_id' => $this->tenant->id, 'combo_slot_id' => $slot->id,
            'menu_item_variant_id' => $variant->id, 'price_delta' => 0, 'sort_order' => 0,
        ]);

        $this->actingAs($this->user, 'user');
        $order = app(OrderService::class)->open(['order_type' => Order::TYPE_TAKEAWAY]);
        app(OrderService::class)->syncItems($order, app(ComboService::class)->buildLines($combo, [[
            'combo_slot_id' => $slot->id,
            'menu_item_variant_id' => $variant->id,
        ]]));

        $this->assertSame('Deal 12 · Small - Shawarma', $order->fresh()->items()->sole()->name);
    }

    public function test_an_item_switched_off_in_the_menu_still_sells_inside_a_deal_but_not_alone(): void
    {
        // Go.Eleven switched "Soft Drink" off to drop its tile, and every deal
        // with a drink was refused: "This item is not available."
        $drink = $this->product('Soft Drink', ['1 Litre' => true]);
        $drink->update(['is_active' => false]);
        $variant = MenuItemVariant::where('menu_item_id', $drink->id)->sole();

        $combo = Combo::create(['tenant_id' => $this->tenant->id, 'name' => 'Deal 02', 'price' => 30000, 'is_active' => true]);
        $slot = ComboSlot::create([
            'tenant_id' => $this->tenant->id, 'combo_id' => $combo->id, 'name' => 'Drink',
            'min_choices' => 1, 'max_choices' => 1, 'quantity' => 1, 'sort_order' => 0,
        ]);
        ComboSlotOption::create([
            'tenant_id' => $this->tenant->id, 'combo_slot_id' => $slot->id,
            'menu_item_variant_id' => $variant->id, 'price_delta' => 0, 'sort_order' => 0,
        ]);

        $this->actingAs($this->user, 'user');
        $orders = app(OrderService::class);

        $order = $orders->open(['order_type' => Order::TYPE_TAKEAWAY]);
        $orders->syncItems($order, app(ComboService::class)->buildLines($combo, [[
            'combo_slot_id' => $slot->id, 'menu_item_variant_id' => $variant->id,
        ]]));
        $this->assertSame('Deal 02 · Soft Drink', $order->fresh()->items()->sole()->name);

        // On its own, or claiming a deal that does not offer it: still refused.
        $other = Combo::create(['tenant_id' => $this->tenant->id, 'name' => 'Other', 'price' => 100, 'is_active' => true]);
        foreach ([[], ['combo_id' => $other->id]] as $extra) {
            $alone = $orders->open(['order_type' => Order::TYPE_TAKEAWAY]);
            try {
                $orders->syncItems($alone, [['variant_id' => $variant->id, 'quantity' => 1, ...$extra]]);
                $this->fail('A switched-off item must not sell outside its deal.');
            } catch (\Illuminate\Validation\ValidationException $e) {
                $this->assertStringContainsString('not available', $e->getMessage());
            }
        }

        // Sold out (unavailable) refuses even inside the deal.
        $drink->update(['is_available' => false]);
        $sold = $orders->open(['order_type' => Order::TYPE_TAKEAWAY]);
        $this->expectException(\Illuminate\Validation\ValidationException::class);
        $orders->syncItems($sold, app(ComboService::class)->buildLines($combo->fresh('slots.options'), [[
            'combo_slot_id' => $slot->id, 'menu_item_variant_id' => $variant->id,
        ]]));
    }

    public function test_every_go_eleven_poster_deal_rings_up_at_exactly_its_price(): void
    {
        \Illuminate\Support\Facades\Storage::fake('public');
        putenv("TENANT_ID={$this->tenant->id}");
        try {
            $this->seed(\Database\Seeders\GoElevenDealsSeeder::class);
        } finally {
            putenv('TENANT_ID');
        }

        $poster = ['01' => 1140, '02' => 1180, '03' => 500, '04' => 330, '05' => 1750, '06' => 750,
            '07' => 780, '08' => 1550, '09' => 1650, '10' => 2000, '11' => 860, '12' => 750];

        $this->actingAs($this->user, 'user');
        $orders = app(OrderService::class);

        foreach ($poster as $n => $rupees) {
            $combo = Combo::where('code', "GE-DEAL-{$n}")->with('slots.options')->firstOrFail();
            $picks = $combo->slots->map(fn ($s) => [
                'combo_slot_id' => $s->id, 'menu_item_variant_id' => $s->options->first()->menu_item_variant_id,
            ])->all();

            foreach ([1, 2] as $qty) {
                $order = $orders->open(['order_type' => Order::TYPE_TAKEAWAY]);
                $orders->syncItems($order, app(ComboService::class)->buildLines($combo, $picks, $qty));

                $lines = $order->fresh()->items;
                $this->assertSame($rupees * 100 * $qty, (int) $lines->sum(fn ($l) => (int) $l->unit_price * $l->quantity),
                    "Deal {$n} x{$qty} must add up to the poster price, with no rounding.");
            }
        }
    }

    public function test_go_eleven_deals_update_existing_deals_and_reuse_the_menu(): void
    {
        \Illuminate\Support\Facades\Storage::fake('public');

        // The live shop: its own product names, and "Deal 01" holding one part.
        $shawarma = $this->product('Zinger - Shawarma', ['Zinger - Shawarma' => true]);
        $fries = $this->product('Large Fries', ['Large Fries' => true]);
        $deal = Combo::create(['tenant_id' => $this->tenant->id, 'name' => 'Deal 01', 'price' => 114000, 'is_active' => true]);
        $slot = ComboSlot::create(['tenant_id' => $this->tenant->id, 'combo_id' => $deal->id, 'name' => 'Zinger',
            'min_choices' => 1, 'max_choices' => 1, 'quantity' => 1, 'sort_order' => 0]);
        ComboSlotOption::create(['tenant_id' => $this->tenant->id, 'combo_slot_id' => $slot->id,
            'menu_item_variant_id' => $shawarma->variants()->value('id'), 'price_delta' => 0, 'sort_order' => 0]);

        $seed = function () {
            putenv("TENANT_ID={$this->tenant->id}");
            try {
                $this->seed(\Database\Seeders\GoElevenDealsSeeder::class);
            } finally {
                putenv('TENANT_ID');
            }
        };
        $seed();
        $seed(); // twice: still no duplicates

        $this->assertSame(12, Combo::count(), 'Deal 01 is updated, not added again.');
        $deal->refresh()->load('slots.options.variant.menuItem');
        $this->assertSame('GE-DEAL-01', $deal->code);
        $this->assertSame(114000, (int) $deal->price);
        $this->assertSame(
            [['Zinger - Shawarma', 3], ['Large Fries', 1], ['Dip Sauce', 1], ['Soft Drink', 1]],
            $deal->slots->map(fn ($s) => [$s->options->first()->variant->menuItem->name, (int) $s->quantity])->all(),
        );
        // The shop's own products are used, not copies of them.
        $this->assertSame(1, MenuItem::where('name', 'Zinger - Shawarma')->count());
        $this->assertSame(0, MenuItem::where('name', 'Zinger Shawarma')->count());
        $this->assertSame(1, MenuItem::where('name', 'Soft Drink')->count());
        $this->assertNotNull($fries->fresh());
    }

    public function test_the_receipt_prints_a_deal_as_one_line_with_its_parts_under_it(): void
    {
        $fries = $this->product('Fries', ['Small' => true, 'Large' => true]);
        $burger = $this->product('Zinger Burger', ['Single' => true]);
        $shawarma = $this->product('Chicken Shawarma', ['Small' => true]);
        $variant = fn (MenuItem $i, ?string $size = null) => MenuItemVariant::where('menu_item_id', $i->id)
            ->when($size, fn ($q) => $q->where('name', $size))->value('id');

        // Rs 900 a deal: one burger, two shawarmas (a quantity-2 slot).
        $combo = Combo::create(['tenant_id' => $this->tenant->id, 'name' => 'Duo Meal', 'price' => 90000, 'is_active' => true]);
        $slots = [];
        foreach ([['Burger', 1, $burger], ['Shawarma x2', 2, $shawarma]] as $i => [$name, $qty, $item]) {
            $slots[$i] = ComboSlot::create([
                'tenant_id' => $this->tenant->id, 'combo_id' => $combo->id, 'name' => $name,
                'min_choices' => 1, 'max_choices' => 1, 'quantity' => $qty, 'sort_order' => $i,
            ]);
            ComboSlotOption::create([
                'tenant_id' => $this->tenant->id, 'combo_slot_id' => $slots[$i]->id,
                'menu_item_variant_id' => $variant($item), 'price_delta' => 0, 'sort_order' => 0,
            ]);
        }

        $this->actingAs($this->user, 'user');
        $orders = app(OrderService::class);
        $order = $orders->open(['order_type' => Order::TYPE_TAKEAWAY]);

        // Fries, then the deal TWICE, then fries again: the deal keeps its place.
        $orders->syncItems($order, [
            ['variant_id' => $variant($fries, 'Small'), 'quantity' => 1],
            ...app(ComboService::class)->buildLines($combo, [
                ['combo_slot_id' => $slots[0]->id, 'menu_item_variant_id' => $variant($burger)],
                ['combo_slot_id' => $slots[1]->id, 'menu_item_variant_id' => $variant($shawarma)],
            ], 2),
            ['variant_id' => $variant($fries, 'Large'), 'quantity' => 1],
        ]);

        $payload = app(\App\Services\ReceiptRenderer::class)->forOrder($order->fresh());
        $items = $payload['items'];

        $this->assertSame(['Fries (Small)', 'Duo Meal', 'Fries (Large)'], array_column($items, 'name'));

        $deal = $items[1];
        $this->assertSame(2, $deal['quantity']);
        $this->assertSame(90000, $deal['unit_price'], 'One deal costs the deal price, not a share of it.');
        $this->assertSame(180000, $deal['own_total']);
        $this->assertSame([
            ['quantity' => 1, 'name' => 'Zinger Burger'],
            ['quantity' => 2, 'name' => 'Chicken Shawarma'],
        ], $deal['components']);

        // On paper: one priced line, its parts unpriced beneath it.
        $rows = collect(app(\App\Services\Printing\ReceiptLayout::class)->build($payload))
            ->where('section', 'items')->values();
        $at = $rows->search(fn ($d) => ($d['name'] ?? null) === 'Duo Meal');
        $this->assertSame('2 x Duo Meal', $rows[$at]['left']);
        $this->assertSame(['   Zinger Burger', '   2 x Chicken Shawarma'], [$rows[$at + 1]['text'], $rows[$at + 2]['text']]);
        $this->assertTrue($rows[$at + 1]['component']);
    }

    public function test_a_product_with_sizes_keeps_the_size(): void
    {
        $item = $this->product('Fries', ['Small' => true, 'Large' => true]);

        $this->assertSame('Fries (Large)', $this->lineName($item, 'Large'));
    }
}
