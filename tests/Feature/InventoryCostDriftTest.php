<?php

namespace Tests\Feature;

use App\Models\Branch;
use App\Models\InventoryItem;
use App\Models\Stock;
use App\Models\StockMovement;
use App\Models\Tenant;
use App\Models\Unit;
use App\Services\StockCountService;
use App\Services\StockMovementService;
use App\Services\TenantProvisioningService;
use App\Support\TenantContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * INV-003: whatever a movement posts to the ledger must equal what it adds to
 * or takes off the batch valuation, or stock value and Inventory drift apart.
 */
class InventoryCostDriftTest extends TestCase
{
    use RefreshDatabase;

    protected Tenant $tenant;

    protected InventoryItem $item;

    protected function setUp(): void
    {
        parent::setUp();

        $this->tenant = app(TenantProvisioningService::class)->provision([
            'name' => 'Drift Test Restaurant',
            'slug' => 'drift-test',
            'admin_name' => 'Admin',
            'admin_email' => 'admin@drift.test',
            'admin_password' => 'password',
        ]);

        app(TenantContext::class)->set($this->tenant->id);
        Branch::where('tenant_id', $this->tenant->id)->firstOrFail();

        $unit = Unit::first() ?? Unit::create([
            'tenant_id' => $this->tenant->id, 'name' => 'Kilogram', 'code' => 'kg', 'is_base' => true,
        ]);

        $this->item = InventoryItem::create([
            'name' => 'Flour',
            'sku' => 'FLR',
            'base_unit_id' => $unit->id,
            'cost_per_base_unit' => 100,
            'on_hand_base' => 0,
            'is_active' => true,
        ]);
    }

    protected function stock(): StockMovementService
    {
        return app(StockMovementService::class);
    }

    /** Value of the shelf, the way the stock screen adds it up. */
    protected function stockValue(): int
    {
        return (int) round(Stock::where('inventory_item_id', $this->item->id)->get()
            ->sum(fn (Stock $s) => (float) $s->quantity_base * (float) $s->unit_cost));
    }

    public function test_a_count_shortfall_posts_what_the_shelf_lost(): void
    {
        // Cheap old batch first (FEFO takes it), dear batch second: avg 115.
        $this->stock()->record($this->item, StockMovement::TYPE_PURCHASE, 10, ['unit_cost' => 100, 'batch_number' => 'GRN-1']);
        $this->stock()->record($this->item, StockMovement::TYPE_PURCHASE, 10, ['unit_cost' => 130, 'batch_number' => 'GRN-2']);

        $before = $this->stockValue();

        $counts = app(StockCountService::class);
        $count = $counts->open(['tenant_id' => $this->tenant->id], [$this->item->id]);
        $line = $count->lines->first();
        $count = $counts->save($count, [['id' => $line->id, 'counted_base' => 19]]);
        $count = $counts->post($count);

        $dropInValue = $before - $this->stockValue();
        $posted = abs((int) $count->lines->first()->variance_value);

        $this->assertSame($dropInValue, $posted, "Count posted Rs {$posted} to the ledger but the stock value fell by Rs {$dropInValue}.");
    }

    public function test_the_open_count_sheet_shows_the_batch_cost_posting_will_book(): void
    {
        $this->stock()->record($this->item, StockMovement::TYPE_PURCHASE, 10, ['unit_cost' => 100, 'batch_number' => 'GRN-1']);
        $this->stock()->record($this->item, StockMovement::TYPE_PURCHASE, 10, ['unit_cost' => 130, 'batch_number' => 'GRN-2']);

        $counts = app(StockCountService::class);
        $count = $counts->open(['tenant_id' => $this->tenant->id], [$this->item->id]);
        $line = $count->lines->first();

        // 12 short: 10 from the 100 batch, 2 from the 130 batch = 1,260 — not
        // 12 x the 115 average (1,380).
        $saved = $counts->save($count, [['id' => $line->id, 'counted_base' => 8]]);
        $this->assertSame(-1260, (int) $saved->lines->first()->variance_value);

        // The layers the sheet prices with live, in the order posting eats them.
        $costing = $counts->costLayers($this->item, null, 115);
        $this->assertSame([100.0, 130.0], array_column($costing['layers'], 'unit_cost'));

        $posted = $counts->post($saved);
        $this->assertSame(-1260, (int) $posted->lines->first()->variance_value);
    }

    public function test_a_count_surplus_posts_what_the_shelf_gained(): void
    {
        $this->stock()->record($this->item, StockMovement::TYPE_PURCHASE, 10, ['unit_cost' => 100, 'batch_number' => 'GRN-1']);
        $this->stock()->record($this->item, StockMovement::TYPE_PURCHASE, 10, ['unit_cost' => 130, 'batch_number' => 'GRN-2']);

        $before = $this->stockValue();

        $counts = app(StockCountService::class);
        $count = $counts->open(['tenant_id' => $this->tenant->id], [$this->item->id]);
        $line = $count->lines->first();

        // 2 extra at the sheet's 115 average: the sheet shows +230 live …
        $saved = $counts->save($count, [['id' => $line->id, 'counted_base' => 22]]);
        $this->assertSame(230, (int) $saved->lines->first()->variance_value);

        // … posting books +230, and the shelf rose by exactly that.
        $posted = $counts->post($saved);
        $this->assertSame(230, (int) $posted->lines->first()->variance_value);
        $this->assertSame(230, $this->stockValue() - $before);
    }

    public function test_stock_in_on_an_oversold_layer_posts_what_the_shelf_gained(): void
    {
        // Oversold: the loose layer sits at -2 @ 500.
        $this->stock()->record($this->item, StockMovement::TYPE_ADJUSTMENT, 1, ['unit_cost' => 500]);
        $this->stock()->record($this->item, StockMovement::TYPE_WASTAGE, -3, ['unit_cost' => 500]);

        $before = $this->stockValue();

        $movement = $this->stock()->record($this->item, StockMovement::TYPE_COUNT_CORRECTION, 3, ['unit_cost' => 600]);

        $this->assertSame($this->stockValue() - $before, (int) $movement->value);
    }

    public function test_a_count_surplus_on_an_oversold_item_shows_and_posts_what_the_shelf_gained(): void
    {
        // Loose layer -2 @ 500, plus a real batch of 5 @ 600 — on hand 3.
        $this->stock()->record($this->item, StockMovement::TYPE_ADJUSTMENT, 1, ['unit_cost' => 500]);
        $this->stock()->record($this->item, StockMovement::TYPE_WASTAGE, -3, ['unit_cost' => 500]);
        $this->stock()->record($this->item, StockMovement::TYPE_PURCHASE, 5, ['unit_cost' => 600, 'batch_number' => 'GRN-1']);

        $before = $this->stockValue();

        $counts = app(StockCountService::class);
        $count = $counts->open(['tenant_id' => $this->tenant->id], [$this->item->id]);
        $line = $count->lines->first();

        $saved = $counts->save($count, [['id' => $line->id, 'counted_base' => 6]]);
        $shown = (int) $saved->lines->first()->variance_value;

        $posted = $counts->post($saved);

        $this->assertSame($shown, (int) $posted->lines->first()->variance_value, 'The sheet showed a different figure than posting booked.');
        $this->assertSame($this->stockValue() - $before, $shown, 'Posting booked a different figure than the shelf gained.');
    }

    public function test_an_adjustment_in_posts_what_the_shelf_gained(): void
    {
        // A loose (batch-less) layer at 500, while the item's average cost is
        // 543.48 — the adjustment comes in at the average and joins that layer.
        $this->stock()->record($this->item, StockMovement::TYPE_ADJUSTMENT, 3, ['unit_cost' => 500]);
        $this->item->forceFill(['cost_per_base_unit' => 543.48])->save();

        $before = $this->stockValue();

        $movement = $this->stock()->record($this->item->fresh(), StockMovement::TYPE_ADJUSTMENT, 1);

        $gainInValue = $this->stockValue() - $before;

        $this->assertSame($gainInValue, abs((int) $movement->value), "Adjustment posted Rs {$movement->value} but the stock value rose by Rs {$gainInValue}.");
    }

    public function test_a_count_surplus_merged_into_a_loose_batch_keeps_every_paisa(): void
    {
        $loose = Stock::create([
            'branch_id' => null,
            'inventory_item_id' => $this->item->id,
            'quantity_base' => 5,
            'unit_cost' => 51739.1304,
            'total_cost' => 258696,
            'received_at' => now(),
        ]);
        $this->item->forceFill(['on_hand_base' => 5])->save();

        $counts = app(StockCountService::class);
        $count = $counts->open(['tenant_id' => $this->tenant->id], [$this->item->id]);
        $line = $count->lines->first();
        $line->forceFill(['unit_cost' => 54348])->save();

        $saved = $counts->save($count->fresh('lines'), [['id' => $line->id, 'counted_base' => 6]]);
        $shown = (int) $saved->lines->first()->variance_value;
        $posted = $counts->post($saved);

        $loose->refresh();
        $this->assertSame(313044, (int) $loose->total_cost, 'The batch lost or gained a paisa on the merge.');
        $this->assertSame(54348, $shown, 'The count sheet priced the surplus differently.');
        $this->assertSame($shown, (int) $posted->lines->first()->variance_value, 'Posting booked a different figure than the sheet showed.');
        $this->assertSame(313044, $this->stockValue(), 'The stock screen value does not match the batch value.');
    }
}