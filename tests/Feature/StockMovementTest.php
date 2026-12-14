<?php

namespace Tests\Feature;

use App\Models\Account;
use App\Models\Branch;
use App\Models\InventoryItem;
use App\Models\JournalEntry;
use App\Models\StockMovement;
use App\Models\Tenant;
use App\Models\Unit;
use App\Models\User;
use App\Services\TenantProvisioningService;
use App\Support\TenantContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Stock that moves without being bought or sold.
 *
 * Wastage is a movement type now rather than a document of its own, and food
 * thrown away is money thrown away: recording one moves the shelf AND posts
 * the cost, so a month cannot lose a fortune in spoilage without the P&L
 * showing a rupee of it. A stock count does the same for what it cannot find.
 */
class StockMovementTest extends TestCase
{
    use RefreshDatabase;

    protected Tenant $tenant;

    protected User $user;

    protected InventoryItem $item;

    protected function setUp(): void
    {
        parent::setUp();

        $this->tenant = app(TenantProvisioningService::class)->provision([
            'name' => 'Stock Test Restaurant',
            'slug' => 'stock-test',
            'admin_name' => 'Admin',
            'admin_email' => 'admin@stock.test',
            'admin_password' => 'password',
        ]);

        app(TenantContext::class)->set($this->tenant->id);

        $this->user = User::where('tenant_id', $this->tenant->id)->firstOrFail();
        Branch::where('tenant_id', $this->tenant->id)->firstOrFail();

        $unit = Unit::first() ?? Unit::create([
            'tenant_id' => $this->tenant->id, 'name' => 'Kilogram', 'code' => 'kg', 'is_base' => true,
        ]);

        $this->item = InventoryItem::create([
            'name' => 'Chicken',
            'sku' => 'CHK',
            'base_unit_id' => $unit->id,
            // Rs 500.00 a kilo, in paisa.
            'cost_per_base_unit' => 50000,
            'on_hand_base' => 100,
            'is_active' => true,
        ]);
    }

    /** The value posted to one account across the whole journal. */
    protected function accountBalance(string $code): array
    {
        $account = Account::where('code', $code)->first();

        if (! $account) {
            return ['debit' => 0, 'credit' => 0];
        }

        $rows = JournalEntry::where('account_id', $account->id)->get();

        return ['debit' => (int) $rows->sum('debit'), 'credit' => (int) $rows->sum('credit')];
    }

    protected function record(array $overrides = [])
    {
        return $this->actingAs($this->user, 'user')->postJson('/api/v1/inventory/movements', array_merge([
            'inventory_item_id' => $this->item->id,
            'type' => StockMovement::TYPE_WASTAGE,
            'quantity' => 2,
            'reason' => 'Spoiled in the walk-in',
        ], $overrides));
    }

    public function test_wastage_takes_stock_off_the_shelf_and_charges_it_to_the_pl(): void
    {
        $this->record()->assertStatus(201);

        // 2 kg gone at Rs 500 = Rs 1,000 = 100,000 paisa.
        $this->assertSame(98.0, (float) $this->item->fresh()->on_hand_base);

        $movement = StockMovement::firstOrFail();
        $this->assertSame(StockMovement::TYPE_WASTAGE, $movement->type);
        $this->assertSame(-100000, (int) $movement->value);
        $this->assertNotNull($movement->journal_reference);

        // Dr Wastage & Spoilage, Cr Inventory.
        $this->assertSame(100000, $this->accountBalance('5600')['debit']);
        $this->assertSame(100000, $this->accountBalance('1140')['credit']);
    }

    public function test_the_type_decides_the_sign_so_a_positive_quantity_still_removes_stock(): void
    {
        // The screen never asks anyone to type a negative number.
        $this->record(['type' => StockMovement::TYPE_DAMAGE, 'quantity' => 5])->assertStatus(201);

        $this->assertSame(95.0, (float) $this->item->fresh()->on_hand_base);
        $this->assertSame('out', StockMovement::firstOrFail()->direction());
    }

    public function test_a_staff_meal_is_charged_to_staff_meals_not_to_spoilage(): void
    {
        $this->record(['type' => StockMovement::TYPE_STAFF_MEAL, 'quantity' => 1])->assertStatus(201);

        $this->assertSame(50000, $this->accountBalance('5700')['debit']);
        $this->assertSame(0, $this->accountBalance('5600')['debit']);
    }

    public function test_opening_stock_comes_in_against_opening_balance_equity(): void
    {
        $this->record(['type' => StockMovement::TYPE_OPENING, 'quantity' => 10, 'reason' => 'Day one'])
            ->assertStatus(201);

        $this->assertSame(110.0, (float) $this->item->fresh()->on_hand_base);
        // Dr Inventory, Cr Opening Balance Equity.
        $this->assertSame(500000, $this->accountBalance('1140')['debit']);
        $this->assertSame(500000, $this->accountBalance('3500')['credit']);
    }

    public function test_opening_stock_is_only_for_an_item_with_no_history(): void
    {
        $this->record(['type' => StockMovement::TYPE_OPENING, 'quantity' => 10, 'reason' => 'Day one'])->assertCreated();

        $this->record(['type' => StockMovement::TYPE_OPENING, 'quantity' => 50, 'reason' => 'Found more'])
            ->assertStatus(422)->assertJsonValidationErrors('type');

        $this->assertSame(1, StockMovement::where('type', StockMovement::TYPE_OPENING)->count());
        $this->assertSame(500000, $this->accountBalance('3500')['credit']);
    }

    public function test_an_adjustment_can_go_either_way_and_lands_on_loss_or_gain(): void
    {
        $this->record(['type' => StockMovement::TYPE_ADJUSTMENT, 'direction' => 'in', 'quantity' => 4, 'reason' => 'Found in the freezer'])
            ->assertStatus(201);
        $this->record(['type' => StockMovement::TYPE_ADJUSTMENT, 'direction' => 'out', 'quantity' => 1, 'reason' => 'Miscount'])
            ->assertStatus(201);

        $this->assertSame(103.0, (float) $this->item->fresh()->on_hand_base);
        $this->assertSame(200000, $this->accountBalance('4700')['credit']);
        $this->assertSame(50000, $this->accountBalance('5500')['debit']);
    }

    public function test_a_transfer_cannot_be_recorded_by_hand(): void
    {
        // With one on-hand per item there is nowhere for a transfer to arrive,
        // so all it could do is make stock vanish with nothing in the books.
        $this->record(['type' => StockMovement::TYPE_TRANSFER, 'direction' => 'out', 'quantity' => 3, 'reason' => 'To the second kitchen'])
            ->assertStatus(422)
            ->assertJsonValidationErrors('type');

        $this->assertSame(100.0, (float) $this->item->fresh()->on_hand_base);
        $this->assertSame(0, StockMovement::count());

        $types = collect($this->actingAs($this->user, 'user')->getJson('/api/v1/inventory/movements')->json('meta.manual_types'))->pluck('value');
        $this->assertNotContains(StockMovement::TYPE_TRANSFER, $types);
    }

    public function test_a_document_type_cannot_be_recorded_by_hand(): void
    {
        // A purchase is written by a delivery, a sale by an order — typing one
        // here would put stock on the shelf that nobody ever bought.
        $this->record(['type' => StockMovement::TYPE_PURCHASE])->assertStatus(422);
        $this->record(['type' => StockMovement::TYPE_SALE])->assertStatus(422);
        $this->record(['type' => StockMovement::TYPE_COUNT_CORRECTION])->assertStatus(422);

        $this->assertSame(0, StockMovement::count());
    }

    public function test_a_movement_needs_a_reason_and_a_real_quantity(): void
    {
        $this->record(['reason' => ''])->assertStatus(422);
        $this->record(['quantity' => 0])->assertStatus(422);
        $this->record(['quantity' => -5])->assertStatus(422);
    }

    public function test_the_ledger_lists_movements_with_totals_and_filters(): void
    {
        $this->record(['type' => StockMovement::TYPE_WASTAGE, 'quantity' => 2]);
        $this->record(['type' => StockMovement::TYPE_OPENING, 'quantity' => 10, 'reason' => 'Day one']);

        $body = $this->actingAs($this->user, 'user')
            ->getJson('/api/v1/inventory/movements')
            ->assertOk()
            ->json();

        $this->assertSame(2, $body['meta']['kpis']['entries']);
        $this->assertSame(500000, $body['meta']['kpis']['in_value']);
        $this->assertSame(100000, $body['meta']['kpis']['out_value']);
        $this->assertSame(400000, $body['meta']['kpis']['net_value']);
        $this->assertSame('Wastage', $body['meta']['types'][StockMovement::TYPE_WASTAGE]);

        $wastageOnly = $this->actingAs($this->user, 'user')
            ->getJson('/api/v1/inventory/movements?type='.StockMovement::TYPE_WASTAGE)
            ->assertOk()
            ->json('data');

        $this->assertCount(1, $wastageOnly);
        $this->assertSame('out', $wastageOnly[0]['direction']);
    }

    public function test_stock_levels_report_what_is_low_and_what_has_run_out(): void
    {
        $unit = $this->item->base_unit_id;
        InventoryItem::create(['name' => 'Rice', 'base_unit_id' => $unit, 'cost_per_base_unit' => 10000, 'on_hand_base' => 0, 'is_active' => true]);
        $low = InventoryItem::create(['name' => 'Oil', 'base_unit_id' => $unit, 'cost_per_base_unit' => 20000, 'on_hand_base' => 3, 'is_active' => true]);

        $this->actingAs($this->user, 'user')
            ->putJson("/api/v1/inventory/stock/items/{$low->id}/reorder-level", ['reorder_level_base' => 5])
            ->assertOk()
            ->assertJsonPath('data.stock_status', 'low_stock');

        $body = $this->actingAs($this->user, 'user')->getJson('/api/v1/inventory/stock')->assertOk()->json();

        $this->assertSame(3, $body['meta']['kpis']['items']);
        $this->assertSame(1, $body['meta']['kpis']['low_stock']);
        $this->assertSame(1, $body['meta']['kpis']['out_of_stock']);

        // Filtering the list must not move the headline counts: "1 low" has to
        // mean one in the whole restaurant.
        $filtered = $this->actingAs($this->user, 'user')
            ->getJson('/api/v1/inventory/stock?status=low_stock')
            ->assertOk()
            ->json();

        $this->assertCount(1, $filtered['data']);
        $this->assertSame('Oil', $filtered['data'][0]['name']);
        $this->assertSame(1, $filtered['meta']['kpis']['low_stock']);
    }

    public function test_a_posted_count_books_what_it_could_not_find(): void
    {
        $count = $this->actingAs($this->user, 'user')
            ->postJson('/api/v1/inventory/stock-counts', ['notes' => 'Month end'])
            ->assertStatus(201)
            ->json('data');

        $line = collect($count['lines'])->firstWhere('inventory_item_id', $this->item->id);

        // 100 on the books, 94 on the shelf: 6 kg missing at Rs 500 = Rs 3,000.
        $this->actingAs($this->user, 'user')
            ->putJson("/api/v1/inventory/stock-counts/{$count['id']}", [
                'lines' => [['id' => $line['id'], 'counted_base' => 94]],
            ])->assertOk();

        $posted = $this->actingAs($this->user, 'user')
            ->postJson("/api/v1/inventory/stock-counts/{$count['id']}/post")
            ->assertOk()
            ->json('data');

        $this->assertSame('posted', $posted['status']);
        $this->assertNotNull($posted['journal_reference']);
        $this->assertSame(94.0, (float) $this->item->fresh()->on_hand_base);

        // Dr Inventory Adjustment Loss, Cr Inventory — and exactly ONE entry
        // for the whole count, not one per corrected line.
        $this->assertSame(300000, $this->accountBalance('5500')['debit']);
        $this->assertSame(300000, $this->accountBalance('1140')['credit']);
        $this->assertSame(1, JournalEntry::distinct()->count('reference'));
    }

    public function test_a_count_that_finds_nothing_wrong_posts_no_entry(): void
    {
        $count = $this->actingAs($this->user, 'user')
            ->postJson('/api/v1/inventory/stock-counts', [])
            ->assertStatus(201)
            ->json('data');

        $line = collect($count['lines'])->firstWhere('inventory_item_id', $this->item->id);

        $this->actingAs($this->user, 'user')
            ->putJson("/api/v1/inventory/stock-counts/{$count['id']}", [
                'lines' => [['id' => $line['id'], 'counted_base' => 100]],
            ])->assertOk();

        $this->actingAs($this->user, 'user')
            ->postJson("/api/v1/inventory/stock-counts/{$count['id']}/post")
            ->assertOk()
            ->assertJsonPath('data.journal_reference', null);

        $this->assertSame(0, JournalEntry::count());
    }

    public function test_the_stock_count_list_reports_its_own_kpis(): void
    {
        $this->actingAs($this->user, 'user')->postJson('/api/v1/inventory/stock-counts', [])->assertStatus(201);

        $body = $this->actingAs($this->user, 'user')->getJson('/api/v1/inventory/stock-counts')->assertOk()->json();

        $this->assertSame(1, $body['meta']['kpis']['total']);
        $this->assertSame(1, $body['meta']['kpis']['open']);
        $this->assertSame(0, $body['meta']['kpis']['posted']);
        $this->assertSame(0, $body['meta']['kpis']['variance_value']);
    }

    public function test_write_offs_are_reported_by_the_reason_they_were_given(): void
    {
        $this->record(['type' => StockMovement::TYPE_WASTAGE, 'quantity' => 2]);
        $this->record(['type' => StockMovement::TYPE_STAFF_MEAL, 'quantity' => 1, 'reason' => 'Lunch']);

        $body = $this->actingAs($this->user, 'user')
            ->getJson('/api/v1/reports/wastage-by-reason')
            ->assertOk()
            ->json();

        $reasons = collect($body['data'])->pluck('label', 'reason_code');

        $this->assertSame('Wastage', $reasons[StockMovement::TYPE_WASTAGE]);
        $this->assertSame('Staff meal', $reasons[StockMovement::TYPE_STAFF_MEAL]);
        $this->assertSame(150000, $body['meta']['total_value']);
    }
}