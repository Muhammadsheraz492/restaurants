<?php

namespace Tests\Feature;

use App\Models\Branch;
use App\Models\InventoryItem;
use App\Models\Stock;
use App\Models\StockMovement;
use App\Models\Supplier;
use App\Models\Tenant;
use App\Models\Unit;
use App\Models\User;
use App\Services\StockMovementService;
use App\Services\TenantProvisioningService;
use App\Support\TenantContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Stock lives in its own table, one row per BATCH.
 *
 * A single on-hand number cannot say what a delivery cost or what is about to
 * go off. Each delivery becomes its own layer carrying its cost, its expiry
 * and its selling price; stock leaves earliest-expiry-first; and the item's
 * cached on_hand_base stays equal to the sum of the layers, whatever happens.
 */
class StockBatchTest extends TestCase
{
    use RefreshDatabase;

    protected Tenant $tenant;

    protected User $user;

    protected InventoryItem $item;

    protected Unit $unit;

    protected function setUp(): void
    {
        parent::setUp();

        $this->tenant = app(TenantProvisioningService::class)->provision([
            'name' => 'Batch Test Restaurant',
            'slug' => 'batch-test',
            'admin_name' => 'Admin',
            'admin_email' => 'admin@batch.test',
            'admin_password' => 'password',
        ]);

        app(TenantContext::class)->set($this->tenant->id);

        $this->user = User::where('tenant_id', $this->tenant->id)->firstOrFail();
        Branch::where('tenant_id', $this->tenant->id)->firstOrFail();

        $this->unit = Unit::first() ?? Unit::create([
            'tenant_id' => $this->tenant->id, 'name' => 'Kilogram', 'code' => 'kg', 'is_base' => true,
        ]);

        $this->item = InventoryItem::create([
            'name' => 'Chicken',
            'sku' => 'CHK',
            'base_unit_id' => $this->unit->id,
            'cost_per_base_unit' => 50000,
            'on_hand_base' => 0,
            'is_active' => true,
        ]);
    }

    protected function stock(): StockMovementService
    {
        return app(StockMovementService::class);
    }

    /** Bring stock in as its own batch. */
    protected function receive(float $qty, float $cost, ?string $expiry, string $batch): StockMovement
    {
        return $this->stock()->record($this->item, StockMovement::TYPE_PURCHASE, $qty, [
            'unit_cost' => $cost,
            'batch_number' => $batch,
            'expiry_date' => $expiry,
            'reason' => $batch,
        ]);
    }

    /** The layers and the item's cached total must never disagree. */
    protected function assertOnHandMatchesBatches(): void
    {
        $sum = (float) Stock::where('inventory_item_id', $this->item->id)->sum('quantity_base');

        $this->assertEqualsWithDelta(
            (float) $this->item->fresh()->on_hand_base,
            $sum,
            0.0001,
            'The batch rows and the cached on-hand have drifted apart.',
        );
    }

    public function test_each_delivery_becomes_its_own_batch(): void
    {
        $this->receive(10, 50000, '2026-10-01', 'GRN-1');
        $this->receive(5, 60000, '2026-09-20', 'GRN-2');

        $batches = Stock::where('inventory_item_id', $this->item->id)->get();

        $this->assertCount(2, $batches);
        // A dearer delivery does not re-value what was already on the shelf.
        $this->assertEqualsWithDelta(50000, (float) $batches->firstWhere('batch_number', 'GRN-1')->unit_cost, 0.01);
        $this->assertEqualsWithDelta(60000, (float) $batches->firstWhere('batch_number', 'GRN-2')->unit_cost, 0.01);
        $this->assertSame(15.0, (float) $this->item->fresh()->on_hand_base);
        $this->assertOnHandMatchesBatches();
    }

    public function test_the_same_delivery_and_date_lands_on_one_batch_at_a_blended_cost(): void
    {
        $this->receive(10, 50000, '2026-10-01', 'GRN-1');
        $this->receive(10, 70000, '2026-10-01', 'GRN-1');

        $batch = Stock::where('batch_number', 'GRN-1')->firstOrFail();

        $this->assertCount(1, Stock::where('inventory_item_id', $this->item->id)->get());
        $this->assertSame(20.0, (float) $batch->quantity_base);
        $this->assertEqualsWithDelta(60000, (float) $batch->unit_cost, 0.01);
        $this->assertSame(1200000, (int) $batch->total_cost);
    }

    public function test_stock_leaves_earliest_expiry_first(): void
    {
        $this->receive(10, 50000, '2026-10-01', 'GRN-1');
        // Arrives later but goes off sooner, so it must be used first.
        $this->receive(5, 60000, '2026-09-20', 'GRN-2');

        $this->stock()->record($this->item, StockMovement::TYPE_WASTAGE, -4, ['reason' => 'Spoiled']);

        $this->assertSame(1.0, (float) Stock::where('batch_number', 'GRN-2')->first()->quantity_base);
        $this->assertSame(10.0, (float) Stock::where('batch_number', 'GRN-1')->first()->quantity_base);
        $this->assertOnHandMatchesBatches();
    }

    public function test_an_undated_batch_is_used_after_everything_dated(): void
    {
        // Undated stock has no urgency; eating it first would leave the
        // short-dated goods to be binned.
        $this->receive(10, 50000, null, 'LOOSE');
        $this->receive(5, 60000, '2026-09-20', 'GRN-2');

        $this->stock()->record($this->item, StockMovement::TYPE_WASTAGE, -5, ['reason' => 'Spoiled']);

        $this->assertSame(0.0, (float) Stock::where('batch_number', 'GRN-2')->first()->quantity_base);
        $this->assertSame(10.0, (float) Stock::where('batch_number', 'LOOSE')->first()->quantity_base);
    }

    public function test_a_movement_is_valued_at_what_the_layers_it_took_actually_cost(): void
    {
        $this->receive(2, 50000, '2026-09-20', 'GRN-1');
        $this->receive(2, 100000, '2026-10-01', 'GRN-2');

        // 2 kg at 500 + 2 kg at 1,000 — a blend, not the item's average.
        $movement = $this->stock()->record($this->item, StockMovement::TYPE_WASTAGE, -4, ['reason' => 'Freezer failure']);

        $this->assertEqualsWithDelta(75000, (float) $movement->unit_cost, 0.01);
        $this->assertSame(-300000, (int) $movement->value);
        // Several layers means no single one is the truth.
        $this->assertNull($movement->stock_id);
    }

    public function test_a_movement_off_one_layer_names_it(): void
    {
        $this->receive(10, 50000, '2026-10-01', 'GRN-1');

        $movement = $this->stock()->record($this->item, StockMovement::TYPE_WASTAGE, -2, ['reason' => 'Dropped']);

        $this->assertSame(Stock::where('batch_number', 'GRN-1')->first()->id, $movement->stock_id);
    }

    public function test_overselling_pushes_the_shortfall_onto_the_loose_layer(): void
    {
        $this->receive(3, 50000, '2026-10-01', 'GRN-1');

        // More goes out than the shelf holds. On-hand is allowed to go
        // negative, so the layers have to as well or the two would disagree.
        $this->stock()->record($this->item, StockMovement::TYPE_SALE, -5, ['reason' => 'Sold']);

        $this->assertSame(-2.0, (float) $this->item->fresh()->on_hand_base);
        $this->assertSame(0.0, (float) Stock::where('batch_number', 'GRN-1')->first()->quantity_base);
        $this->assertOnHandMatchesBatches();
    }

    public function test_stock_leaving_is_valued_at_its_batch_not_the_callers_cost(): void
    {
        $this->receive(10, 50000, '2026-10-01', 'GRN-1');

        // A caller's cost going out never overrides what the batch lost — or
        // the ledger and the stock value drift apart (INV-003).
        $movement = $this->stock()->record($this->item, StockMovement::TYPE_COUNT_CORRECTION, -2, [
            'unit_cost' => 90000,
            'reason' => 'Counted short',
        ]);

        $this->assertEqualsWithDelta(50000, (float) $movement->unit_cost, 0.01);
        $this->assertSame(-100000, (int) $movement->value);
    }

    public function test_a_callers_cost_prices_only_the_shortfall_no_batch_covers(): void
    {
        $this->receive(2, 50000, '2026-10-01', 'GRN-1');

        // 2 from the batch at 500, 1 oversold onto the loose layer at 900.
        $movement = $this->stock()->record($this->item, StockMovement::TYPE_COUNT_CORRECTION, -3, [
            'unit_cost' => 90000,
        ]);

        $this->assertSame(-190000, (int) $movement->value);
        $this->assertOnHandMatchesBatches();
    }

    public function test_receiving_a_delivery_creates_a_batch_with_its_expiry_and_selling_price(): void
    {
        $supplier = Supplier::create([
            'tenant_id' => $this->tenant->id,
            'name' => 'Fresh Farms',
            'code' => 'FF',
            'is_active' => true,
        ]);

        $po = $this->actingAs($this->user, 'user')->postJson('/api/v1/purchasing/purchase-orders', [
            'supplier_id' => $supplier->id,
            'lines' => [[
                'inventory_item_id' => $this->item->id,
                'unit_id' => $this->unit->id,
                'quantity' => 10,
                // Ordered short-dated.
                'expiry_date' => '2026-10-15',
                'unit_price' => 40000,
            ]],
        ])->assertStatus(201)->json('data');

        $this->assertSame('2026-10-15', $po['lines'][0]['expiry_date']);

        $this->actingAs($this->user, 'user')
            ->postJson("/api/v1/purchasing/purchase-orders/{$po['id']}/confirm")
            ->assertOk();

        $receipt = $this->actingAs($this->user, 'user')->postJson('/api/v1/purchasing/goods-receipts', [
            'purchase_order_id' => $po['id'],
            'received_at' => now()->toDateString(),
            'lines' => [[
                'purchase_order_line_id' => $po['lines'][0]['id'],
                'quantity' => 10,
                // What actually turned up is dated differently, and wins.
                'expiry_date' => '2026-10-20',
                'selling_price' => 90000,
            ]],
        ])->assertStatus(201)->json('data');

        $batch = Stock::where('inventory_item_id', $this->item->id)->firstOrFail();

        $this->assertSame($receipt['number'], $batch->batch_number);
        $this->assertSame('2026-10-20', $batch->expiry_date->toDateString());
        $this->assertSame(90000, (int) $batch->selling_price);
        $this->assertSame(10.0, (float) $batch->quantity_base);
        $this->assertEqualsWithDelta(40000, (float) $batch->unit_cost, 0.01);
        $this->assertOnHandMatchesBatches();
    }

    public function test_the_item_page_reports_its_batches_and_its_ledger(): void
    {
        $this->receive(10, 50000, '2026-10-01', 'GRN-1');
        $this->receive(5, 60000, '2026-09-20', 'GRN-2');
        $this->stock()->record($this->item, StockMovement::TYPE_WASTAGE, -1, ['reason' => 'Trim waste']);

        $body = $this->actingAs($this->user, 'user')
            ->getJson("/api/v1/inventory/stock/items/{$this->item->id}")
            ->assertOk()
            ->json('data');

        $this->assertCount(2, $body['batches']);
        // FEFO order: the soonest to go off is listed first.
        $this->assertSame('GRN-2', $body['batches'][0]['batch_number']);
        $this->assertSame('2026-09-20', $body['kpis']['next_expiry']);
        $this->assertSame(2, $body['kpis']['batches']);
        $this->assertCount(3, $body['movements']);
        // The cached total and the layers agree, so the screen shows no drift.
        $this->assertEqualsWithDelta($body['kpis']['on_hand_base'], $body['kpis']['batch_quantity'], 0.0001);
    }

    public function test_the_stock_list_reports_the_next_expiry_per_item(): void
    {
        $this->receive(10, 50000, '2026-10-01', 'GRN-1');
        $this->receive(5, 60000, '2026-09-20', 'GRN-2');

        $row = collect($this->actingAs($this->user, 'user')
            ->getJson('/api/v1/inventory/stock')
            ->assertOk()
            ->json('data'))->firstWhere('id', $this->item->id);

        $this->assertSame(2, $row['batches']);
        $this->assertSame('2026-09-20', $row['next_expiry']);
    }

    public function test_stock_levels_and_count_sheets_use_the_active_branch_layers(): void
    {
        $main = Branch::where('tenant_id', $this->tenant->id)->where('code', 'MAIN')->firstOrFail();
        $second = Branch::create([
            'tenant_id' => $this->tenant->id,
            'name' => 'Second Kitchen',
            'code' => 'SECOND',
            'is_active' => true,
        ]);

        $this->stock()->record($this->item, StockMovement::TYPE_PURCHASE, 10, [
            'branch_id' => $main->id,
            'unit_cost' => 50000,
            'batch_number' => 'MAIN-1',
        ]);
        $this->stock()->record($this->item, StockMovement::TYPE_PURCHASE, 3, [
            'branch_id' => $second->id,
            'unit_cost' => 70000,
            'batch_number' => 'SECOND-1',
        ]);

        $this->actingAs($this->user, 'user')
            ->postJson('/api/v1/me/branch', ['branch_id' => $main->id])
            ->assertOk();

        $mainRow = collect($this->getJson('/api/v1/inventory/stock')->assertOk()->json('data'))
            ->firstWhere('id', $this->item->id);

        $this->assertSame(10.0, (float) $mainRow['on_hand_base']);
        $this->assertSame($main->name, $mainRow['branch']);

        $this->getJson('/api/v1/inventory/stock/items/'.$this->item->id)
            ->assertOk()
            ->assertJsonPath('data.branch', $main->name)
            ->assertJsonPath('data.kpis.on_hand_base', 10);

        $this->postJson('/api/v1/me/branch', ['branch_id' => $second->id])->assertOk();

        $secondRow = collect($this->getJson('/api/v1/inventory/stock')->assertOk()->json('data'))
            ->firstWhere('id', $this->item->id);

        $this->assertSame(3.0, (float) $secondRow['on_hand_base']);
        $this->assertSame($second->name, $secondRow['branch']);

        $count = $this->postJson('/api/v1/inventory/stock-counts', [
            'business_date' => '2026-10-01',
        ])->assertCreated();

        $this->assertSame($second->name, $count->json('data.branch'));
        $line = collect($count->json('data.lines'))->firstWhere('inventory_item_id', $this->item->id);
        $this->assertSame(3.0, (float) $line['theoretical_base']);
        $this->assertEqualsWithDelta(70000, (float) $line['unit_cost'], 0.01);

        $this->postJson('/api/v1/me/branch', ['branch_id' => null])->assertOk();

        $allRow = collect($this->getJson('/api/v1/inventory/stock')->assertOk()->json('data'))
            ->firstWhere('id', $this->item->id);

        $this->assertSame(13.0, (float) $allRow['on_hand_base']);
        $this->assertEqualsCanonicalizing([$main->name, $second->name], explode(', ', $allRow['branch']));
    }
}
