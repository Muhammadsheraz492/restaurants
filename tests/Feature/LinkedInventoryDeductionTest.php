<?php

namespace Tests\Feature;

use App\Models\Branch;
use App\Models\Category;
use App\Models\Combo;
use App\Models\ComboSlot;
use App\Models\ComboSlotOption;
use App\Models\InventoryItem;
use App\Models\MenuItem;
use App\Models\MenuItemVariant;
use App\Models\Order;
use App\Models\PaymentMethod;
use App\Models\Recipe;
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
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * The DIRECT inventory link: a menu item (or a combo) can be linked to one
 * inventory item from its create/edit page, and a sale then takes that item
 * straight off the shelf. The link is a FALLBACK: it only deducts when the
 * sold line has no recipe to walk — where both exist, the recipe is
 * authoritative and the link is ignored, so the same sale is never counted
 * twice.
 */
class LinkedInventoryDeductionTest extends TestCase
{
    use RefreshDatabase;

    protected Tenant $tenant;

    protected User $user;

    protected Branch $branch;

    protected MenuItemVariant $variant;

    protected InventoryItem $linked;

    protected InventoryItem $unlinked;

    protected function setUp(): void
    {
        parent::setUp();

        // Kitchen tickets fire on a completed order; there is no broadcaster here.
        config(['broadcasting.default' => 'null']);

        $this->tenant = app(TenantProvisioningService::class)->provision([
            'name' => 'Link Test Restaurant',
            'slug' => 'link-test',
            'admin_name' => 'Admin',
            'admin_email' => 'admin@link.test',
            'admin_password' => 'password',
        ]);

        app(TenantContext::class)->set($this->tenant->id);

        $this->user = User::where('tenant_id', $this->tenant->id)->firstOrFail();
        $this->branch = Branch::where('tenant_id', $this->tenant->id)->firstOrFail();

        $category = Category::firstOrCreate(['name' => 'Mains'], ['sort_order' => 0, 'is_active' => true]);
        $item = MenuItem::create([
            'category_id' => $category->id,
            'name' => 'Pizza',
            'is_active' => true,
            'is_available' => true,
        ]);
        $this->variant = MenuItemVariant::create([
            'menu_item_id' => $item->id,
            'name' => 'Regular',
            'price' => 100_00,
            'is_default' => true,
            'sort_order' => 0,
        ]);

        $kg = Unit::where('code', 'kg')->firstOrFail();
        $stock = app(StockMovementService::class);

        // 10 deal boxes on the shelf, at Rs 100 each. The stock comes in as a
        // real purchase so there is a batch layer to draw from.
        $this->linked = InventoryItem::create([
            'name' => 'Deal Box',
            'sku' => 'DEALBOX',
            'base_unit_id' => $kg->id,
            'cost_per_base_unit' => 100_00,
            'is_active' => true,
        ]);
        $stock->record($this->linked, StockMovement::TYPE_PURCHASE, 10, [
            'unit_cost' => 100_00, 'reason' => 'GRN-1',
        ]);

        // A plain ingredient, only ever touched through recipes.
        $this->unlinked = InventoryItem::create([
            'name' => 'Cheese',
            'sku' => 'CHEESE',
            'base_unit_id' => $kg->id,
            'cost_per_base_unit' => 50_00,
            'is_active' => true,
        ]);
        $stock->record($this->unlinked, StockMovement::TYPE_PURCHASE, 5, [
            'unit_cost' => 50_00, 'reason' => 'GRN-2',
        ]);
    }

    /** Complete a paid order carrying the given lines. */
    protected function sellOrder(array $lines): Order
    {
        $orders = app(OrderService::class);
        $order = $orders->open(['order_type' => 'takeaway']);
        $orders->syncItems($order, $lines);
        $due = (int) app(BillCalculator::class)
            ->totals($order->activeItems()->get(), 0)['total'];
        $cash = PaymentMethod::where('code', 'cash')->firstOrFail();

        app(CheckoutService::class)->pay($order, [
            ['payment_method_id' => $cash->id, 'amount' => $due, 'tendered' => $due],
        ], $this->user->id);

        return $order->fresh();
    }

    /* ---- Menu items ------------------------------------------------------ */

    public function test_a_linked_menu_item_deducts_that_stock_directly_on_sale(): void
    {
        $this->variant->menuItem->update(['linked_inventory_item_id' => $this->linked->id]);

        $this->sellOrder([['variant_id' => $this->variant->id, 'quantity' => 2]]);

        // Two pizzas sold = two deal boxes off the shelf, one `sale` movement.
        $movement = StockMovement::where('type', StockMovement::TYPE_SALE)
            ->where('inventory_item_id', $this->linked->id)
            ->firstOrFail();

        $this->assertSame(-2.0, (float) $movement->quantity_base);
        $this->assertSame(8.0, (float) $this->linked->fresh()->on_hand_base);
        // The ledger row names the bill that took the stock.
        $this->assertStringContainsString('Order ', (string) $movement->reason);
    }

    public function test_a_linked_item_that_also_has_a_recipe_deducts_by_recipe_not_by_the_link(): void
    {
        $this->variant->menuItem->update(['linked_inventory_item_id' => $this->linked->id]);

        // The variant also has a recipe using Cheese. The recipe is
        // authoritative: it deducts, and the linked inventory item is ignored
        // so the same sale is never counted twice.
        Recipe::create([
            'recipeable_type' => MenuItemVariant::class,
            'recipeable_id' => $this->variant->id,
        ])->lines()->create([
            'inventory_item_id' => $this->unlinked->id,
            'unit_id' => Unit::where('code', 'kg')->firstOrFail()->id,
            'quantity' => 1,
            'quantity_base' => 1,
            'waste_pct' => 0,
        ]);

        $this->sellOrder([['variant_id' => $this->variant->id, 'quantity' => 1]]);

        $this->assertSame(1, StockMovement::where('type', StockMovement::TYPE_SALE)->count());
        $sale = StockMovement::where('type', StockMovement::TYPE_SALE)->firstOrFail();
        $this->assertSame($this->unlinked->id, $sale->inventory_item_id);
        $this->assertSame(-1.0, (float) $sale->quantity_base);
        // Cheese left the shelf; the linked deal box never moved.
        $this->assertSame(4.0, (float) $this->unlinked->fresh()->on_hand_base);
        $this->assertSame(10.0, (float) $this->linked->fresh()->on_hand_base);
    }

    public function test_an_unlinked_item_still_deducts_through_its_recipe(): void
    {
        Recipe::create([
            'recipeable_type' => MenuItemVariant::class,
            'recipeable_id' => $this->variant->id,
        ])->lines()->create([
            'inventory_item_id' => $this->unlinked->id,
            'unit_id' => Unit::where('code', 'kg')->firstOrFail()->id,
            'quantity' => 0.5,
            'quantity_base' => 0.5,
            'waste_pct' => 0,
        ]);

        $this->sellOrder([['variant_id' => $this->variant->id, 'quantity' => 1]]);

        $movement = StockMovement::where('type', StockMovement::TYPE_SALE)->firstOrFail();
        $this->assertSame($this->unlinked->id, $movement->inventory_item_id);
        $this->assertSame(-0.5, (float) $movement->quantity_base);
        $this->assertSame(4.5, (float) $this->unlinked->fresh()->on_hand_base);
    }

    /* ---- Combos ---------------------------------------------------------- */

    // A deal has no inventory link of its own — it is built from menu items,
    // and each component carries its own link.

    public function test_a_linked_menu_item_sold_inside_a_combo_deducts_its_link(): void
    {
        $this->variant->menuItem->update(['linked_inventory_item_id' => $this->linked->id]);

        // Each component line falls back to its own menu item's link: two
        // pizzas = two deal boxes.
        $combo = Combo::create([
            'name' => 'Pizza Twosome',
            'price' => 200_00,
            'is_active' => true,
        ]);
        $slot = ComboSlot::create([
            'combo_id' => $combo->id,
            'name' => 'Pizza',
            'min_choices' => 1,
            'max_choices' => 1,
            'quantity' => 2,
            'sort_order' => 0,
        ]);
        ComboSlotOption::create([
            'combo_slot_id' => $slot->id,
            'menu_item_variant_id' => $this->variant->id,
            'price_delta' => 0,
            'sort_order' => 0,
        ]);

        $key = (string) Str::uuid();
        $this->sellOrder([[
            'variant_id' => $this->variant->id,
            'quantity' => 2,
            'combo_id' => $combo->id,
            'combo_line_key' => $key,
            'unit_price_override' => 100_00,
        ]]);

        $movement = StockMovement::where('type', StockMovement::TYPE_SALE)
            ->where('inventory_item_id', $this->linked->id)
            ->firstOrFail();

        $this->assertSame(-2.0, (float) $movement->quantity_base);
        $this->assertSame(8.0, (float) $this->linked->fresh()->on_hand_base);
    }

    /* ---- The API surface ------------------------------------------------- */

    public function test_a_menu_item_can_be_linked_and_unlinked_through_the_api(): void
    {
        $data = $this->actingAs($this->user, 'user')
            ->postJson('/api/v1/catalogue/menu-items', [
                'name' => 'Linked Pizza',
                'linked_inventory_item_id' => $this->linked->id,
                'variants' => [['name' => 'Regular', 'price' => 90000, 'is_default' => true]],
            ])->assertStatus(201)->json('data');

        $this->assertSame($this->linked->id, $data['linked_inventory_item_id']);
        $this->assertSame('Deal Box', $data['linked_inventory_item']);

        // A link is a choice: clearing it must stick, not silently keep the old one.
        $cleared = $this->actingAs($this->user, 'user')
            ->putJson("/api/v1/catalogue/menu-items/{$data['id']}", [
                'linked_inventory_item_id' => null,
            ])->assertOk()->json('data');

        $this->assertNull($cleared['linked_inventory_item_id']);
        $this->assertNull($cleared['linked_inventory_item']);
    }
}