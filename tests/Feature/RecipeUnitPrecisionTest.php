<?php

namespace Tests\Feature;

use App\Models\Branch;
use App\Models\Category;
use App\Models\InventoryItem;
use App\Models\MenuItem;
use App\Models\MenuItemVariant;
use App\Models\Order;
use App\Models\PaymentMethod;
use App\Models\Stock;
use App\Models\StockMovement;
use App\Models\Tenant;
use App\Models\Unit;
use App\Models\User;
use App\Services\BillCalculator;
use App\Services\CheckoutService;
use App\Services\OrderService;
use App\Services\StockMovementService;
use App\Services\TenantProvisioningService;
use App\Support\TenantContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * A drink stocked by the DOZEN but sold by the PIECE. A recipe line of 1 pc
 * is 1/12 of a dozen — 0.083333… — and that must not be cut to 0.0833 on
 * the way to the shelf, or every sale takes slightly too little and the
 * stock drifts (2 sold off 10 dozen read 9.8334 instead of 9.8333, and 12
 * sold never got back to a round 9).
 */
class RecipeUnitPrecisionTest extends TestCase
{
    use RefreshDatabase;

    protected Tenant $tenant;

    protected User $user;

    /** @var array<string, array{item: InventoryItem, variant: MenuItemVariant}> */
    protected array $colas = [];

    protected function setUp(): void
    {
        parent::setUp();

        config(['broadcasting.default' => 'null']);

        $this->tenant = app(TenantProvisioningService::class)->provision([
            'name' => 'Cola Test Restaurant',
            'slug' => 'cola-test',
            'admin_name' => 'Admin',
            'admin_email' => 'admin@cola.test',
            'admin_password' => 'password',
        ]);

        app(TenantContext::class)->set($this->tenant->id);

        $this->user = User::where('tenant_id', $this->tenant->id)->firstOrFail();
        Branch::where('tenant_id', $this->tenant->id)->firstOrFail();

        $dozen = Unit::where('code', 'dozen')->firstOrFail();
        $pc = Unit::where('code', 'pc')->firstOrFail();
        $category = Category::firstOrCreate(['name' => 'Drinks'], ['sort_order' => 0, 'is_active' => true]);
        $stock = app(StockMovementService::class);

        foreach (['Regular', '1 Liter', '1.5 Liter'] as $size) {
            // Kept in dozens: 10 dozen bought in.
            $item = InventoryItem::create([
                'name' => "Next Cola {$size}",
                'sku' => 'COLA-'.strtoupper(str_replace([' ', '.'], '', $size)),
                'base_unit_id' => $dozen->id,
                'cost_per_base_unit' => 1200_00,
                'is_active' => true,
            ]);
            $stock->record($item, StockMovement::TYPE_PURCHASE, 10, [
                'unit_cost' => 1200_00, 'reason' => 'GRN '.$size,
            ]);

            $menuItem = MenuItem::create([
                'category_id' => $category->id,
                'name' => "Next Cola {$size}",
                'is_active' => true,
                'is_available' => true,
            ]);
            $variant = MenuItemVariant::create([
                'menu_item_id' => $menuItem->id,
                'name' => $size,
                'price' => 150_00,
                'is_default' => true,
                'sort_order' => 0,
            ]);

            // The recipe takes ONE PIECE of the matching cola per sale.
            $this->actingAs($this->user, 'user')
                ->putJson("/api/v1/catalogue/variants/{$variant->id}/recipe", [
                    'lines' => [[
                        'inventory_item_id' => $item->id,
                        'unit_id' => $pc->id,
                        'quantity' => 1,
                        'waste_pct' => 0,
                    ]],
                ])
                ->assertOk();

            $this->colas[$size] = ['item' => $item, 'variant' => $variant];
        }
    }

    protected function sell(string $size, int $quantity): Order
    {
        $orders = app(OrderService::class);
        $order = $orders->open(['order_type' => 'takeaway']);
        $orders->syncItems($order, [['variant_id' => $this->colas[$size]['variant']->id, 'quantity' => $quantity]]);
        $due = (int) app(BillCalculator::class)->totals($order->activeItems()->get(), 0)['total'];
        $cash = PaymentMethod::where('code', 'cash')->firstOrFail();

        app(CheckoutService::class)->pay($order, [
            ['payment_method_id' => $cash->id, 'amount' => $due, 'tendered' => $due],
        ], $this->user->id);

        return $order->fresh();
    }

    /** On hand in dozens, as the stock screens show it (4 decimals). */
    protected function onHand(string $size): float
    {
        $item = $this->colas[$size]['item'];

        return round((float) Stock::where('inventory_item_id', $item->id)->get()
            ->sum(fn (Stock $s) => (float) $s->quantity_base), 4);
    }

    public function test_selling_two_pieces_takes_exactly_two_twelfths_of_a_dozen(): void
    {
        $this->sell('Regular', 2);

        // 120 pc - 2 pc = 118 pc = 9.8333 dozen — not 9.8334.
        $this->assertSame(9.8333, $this->onHand('Regular'));
        $this->assertEqualsWithDelta(118 / 12, (float) $this->colas['Regular']['item']->fresh()->on_hand_base, 0.000001);

        // The other two colas were not touched.
        $this->assertSame(10.0, $this->onHand('1 Liter'));
        $this->assertSame(10.0, $this->onHand('1.5 Liter'));
    }

    public function test_a_dozen_sold_piece_by_piece_comes_back_to_a_round_number(): void
    {
        // Six sales of two pieces is exactly one dozen.
        foreach (range(1, 6) as $i) {
            $this->sell('Regular', 2);
        }

        $this->assertSame(9.0, $this->onHand('Regular'));
        $this->assertSame(9.0, round((float) $this->colas['Regular']['item']->fresh()->on_hand_base, 4));
    }

    public function test_the_recipe_line_keeps_a_piece_as_an_exact_twelfth(): void
    {
        $line = $this->colas['Regular']['variant']->fresh('recipe.lines')->recipe->lines->first();

        $this->assertEqualsWithDelta(1 / 12, (float) $line->quantity_base, 0.00000001);
    }
}
