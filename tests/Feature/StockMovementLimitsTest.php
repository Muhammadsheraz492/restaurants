<?php

namespace Tests\Feature;

use App\Models\Branch;
use App\Models\InventoryItem;
use App\Models\Stock;
use App\Models\StockMovement;
use App\Models\Tenant;
use App\Models\Unit;
use App\Models\User;
use App\Services\StockMovementService;
use App\Services\TenantProvisioningService;
use App\Support\Roles;
use App\Support\TenantContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Stock recorded by hand can only move what is really there, on a day that
 * has already come — and every way stock moves has to keep the GL, the stock
 * ledger and the batch layers telling the same story.
 */
class StockMovementLimitsTest extends TestCase
{
    use RefreshDatabase;

    protected Tenant $tenant;

    protected User $user;

    protected InventoryItem $item;

    protected function setUp(): void
    {
        parent::setUp();

        $this->tenant = app(TenantProvisioningService::class)->provision([
            'name' => 'Stock Limits Restaurant',
            'slug' => 'stock-limits',
            'admin_name' => 'Admin',
            'admin_email' => 'admin@stock-limits.test',
            'admin_password' => 'password',
        ]);

        app(TenantContext::class)->set($this->tenant->id);

        $this->user = User::where('tenant_id', $this->tenant->id)->firstOrFail();

        $unit = Unit::first() ?? Unit::create([
            'tenant_id' => $this->tenant->id, 'name' => 'Gram', 'code' => 'g', 'is_base' => true,
        ]);

        $this->item = InventoryItem::create([
            'name' => 'Sauce',
            'sku' => 'SAU',
            'base_unit_id' => $unit->id,
            'cost_per_base_unit' => 100,
            'on_hand_base' => 0,
            'is_active' => true,
        ]);

        // 50 on the shelf, through the ledger like any real stock.
        app(StockMovementService::class)->record($this->item, StockMovement::TYPE_OPENING, 50, [
            'unit_cost' => 100,
            'created_by' => $this->user->id,
        ]);
    }

    protected function record(array $overrides = [])
    {
        return $this->actingAs($this->user, 'user')->postJson('/api/v1/inventory/movements', array_merge([
            'inventory_item_id' => $this->item->id,
            'type' => StockMovement::TYPE_WASTAGE,
            'quantity' => 5,
            'reason' => 'Spoiled',
        ], $overrides));
    }

    public function test_a_movement_cannot_be_dated_in_the_future(): void
    {
        $this->record(['business_date' => now()->addYears(4)->toDateString()])
            ->assertStatus(422)
            ->assertJsonValidationErrors('business_date');

        $this->record(['business_date' => now()->subDay()->toDateString()])->assertCreated();
    }

    public function test_nothing_can_be_written_off_beyond_what_is_on_hand(): void
    {
        $this->record(['quantity' => 999999])
            ->assertStatus(422)
            ->assertJsonValidationErrors('quantity');

        $this->record(['type' => StockMovement::TYPE_ADJUSTMENT, 'direction' => 'out', 'quantity' => 51])
            ->assertStatus(422);

        $this->assertSame(50.0, (float) $this->item->fresh()->on_hand_base);

        // Exactly what is there is fine, and an in-movement is never capped.
        $this->record(['quantity' => 50])->assertCreated();
        $this->record(['type' => StockMovement::TYPE_ADJUSTMENT, 'direction' => 'in', 'quantity' => 500])->assertCreated();
        $this->assertSame(500.0, (float) $this->item->fresh()->on_hand_base);
    }

    public function test_a_quick_adjustment_cannot_take_away_more_than_is_there(): void
    {
        $this->actingAs($this->user, 'user')->postJson('/api/v1/inventory/stock/adjust', [
            'inventory_item_id' => $this->item->id,
            'delta' => -60,
            'reason' => 'Correction',
        ])->assertStatus(422);

        $this->assertSame(50.0, (float) $this->item->fresh()->on_hand_base);
    }

    public function test_kitchen_can_record_wastage_but_not_general_stock_adjustments(): void
    {
        $branch = Branch::where('tenant_id', $this->tenant->id)->firstOrFail();
        $kitchen = User::create([
            'tenant_id' => $this->tenant->id,
            'branch_id' => $branch->id,
            'name' => 'Kitchen User',
            'email' => 'kitchen@stock-limits.test',
            'password' => 'password',
            'is_active' => true,
        ]);
        $kitchen->assignRole(Roles::KITCHEN);

        $this->actingAs($kitchen, 'user')
            ->getJson('/api/v1/inventory/movements')
            ->assertOk()
            ->assertJsonPath('meta.manual_types.0.value', StockMovement::TYPE_WASTAGE);

        $this->actingAs($kitchen, 'user')
            ->postJson('/api/v1/inventory/movements', [
                'inventory_item_id' => $this->item->id,
                'type' => StockMovement::TYPE_WASTAGE,
                'quantity' => 5,
                'reason' => 'Spoiled sauce',
            ])
            ->assertCreated();

        $this->actingAs($kitchen, 'user')
            ->postJson('/api/v1/inventory/movements', [
                'inventory_item_id' => $this->item->id,
                'type' => StockMovement::TYPE_ADJUSTMENT,
                'direction' => 'out',
                'quantity' => 1,
                'reason' => 'Not a kitchen wastage',
            ])
            ->assertForbidden();
    }

    public function test_a_wastage_document_is_held_to_the_same_limits(): void
    {
        $post = fn (array $overrides) => $this->actingAs($this->user, 'user')->postJson('/api/v1/inventory/wastages', array_merge([
            'lines' => [[
                'inventory_item_id' => $this->item->id,
                'unit_id' => $this->item->base_unit_id,
                'quantity' => 5,
                'reason_code' => 'spoilage',
            ]],
        ], $overrides));

        $post(['business_date' => now()->addYear()->toDateString()])->assertStatus(422);
        $post(['lines' => [[
            'inventory_item_id' => $this->item->id,
            'unit_id' => $this->item->base_unit_id,
            'quantity' => 80,
            'reason_code' => 'spoilage',
        ]]])->assertStatus(422);

        $this->assertSame(50.0, (float) $this->item->fresh()->on_hand_base);
    }

    public function test_an_outgoing_movement_that_names_a_batch_draws_on_that_batch(): void
    {
        $stock = app(StockMovementService::class);

        // A dearer delivery lands as its own batch next to the opening stock.
        $stock->record($this->item, StockMovement::TYPE_PURCHASE, 30, [
            'unit_cost' => 150,
            'batch_number' => 'GRN-000001',
        ]);

        // Sending that delivery's goods back takes them off ITS layer, at its
        // cost — not off the older, cheaper opening stock.
        $stock->record($this->item, StockMovement::TYPE_PURCHASE_RETURN, -10, [
            'unit_cost' => 150,
            'batch_number' => 'GRN-000001',
        ]);

        $grn = Stock::where('batch_number', 'GRN-000001')->sole();
        $this->assertSame(20.0, (float) $grn->quantity_base);
        $this->assertSame(50.0, (float) Stock::where('batch_number', '!=', 'GRN-000001')->orWhereNull('batch_number')->sum('quantity_base'));

        // Ledger and layers agree on the value of the shelf.
        $this->assertSame(
            (int) StockMovement::sum('value'),
            (int) Stock::sum('total_cost'),
        );
    }

    public function test_the_reconciliation_passes_when_everything_agrees(): void
    {
        $this->record(['quantity' => 5])->assertCreated();

        $this->artisan('inventory:reconcile', ['--tenant' => $this->tenant->id])->assertSuccessful();

        // An on-hand nudged outside the ledger is reported.
        InventoryItem::whereKey($this->item->id)->update(['on_hand_base' => 1]);

        $this->artisan('inventory:reconcile', ['--tenant' => $this->tenant->id])->assertFailed();
    }
}
