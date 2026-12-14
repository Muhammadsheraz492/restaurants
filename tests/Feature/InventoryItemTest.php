<?php

namespace Tests\Feature;

use App\Models\Account;
use App\Models\Branch;
use App\Models\InventoryItem;
use App\Models\JournalEntry;
use App\Models\Stock;
use App\Models\StockMovement;
use App\Models\Tenant;
use App\Models\Unit;
use App\Models\User;
use App\Services\TenantProvisioningService;
use App\Support\TenantContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Creating an inventory item.
 *
 * The ITEM is an identity — a name, a code, what it is measured in. What it
 * cost, what it sells for and when it goes off describe the STOCK, so opening
 * stock is recorded as a batch and posted to the books: stock the business
 * already owns belongs on the balance sheet.
 */
class InventoryItemTest extends TestCase
{
    use RefreshDatabase;

    protected Tenant $tenant;

    protected User $user;

    protected function setUp(): void
    {
        parent::setUp();

        $this->tenant = app(TenantProvisioningService::class)->provision([
            'name' => 'Item Test Restaurant',
            'slug' => 'item-test',
            'admin_name' => 'Admin',
            'admin_email' => 'admin@item.test',
            'admin_password' => 'password',
        ]);

        app(TenantContext::class)->set($this->tenant->id);

        $this->user = User::where('tenant_id', $this->tenant->id)->firstOrFail();
        Branch::where('tenant_id', $this->tenant->id)->firstOrFail();
    }

    protected function unit(string $code): Unit
    {
        return Unit::where('code', $code)->firstOrFail();
    }

    protected function create(array $payload = [])
    {
        return $this->actingAs($this->user, 'user')->postJson('/api/v1/catalogue/inventory-items', array_merge([
            'name' => 'Flour',
            'base_unit_id' => $this->unit('g')->id,
        ], $payload));
    }

    protected function balance(string $code): array
    {
        $account = Account::where('code', $code)->first();
        $rows = $account ? JournalEntry::where('account_id', $account->id)->get() : collect();

        return ['debit' => (int) $rows->sum('debit'), 'credit' => (int) $rows->sum('credit')];
    }

    public function test_a_sku_is_generated_from_the_name_when_none_is_given(): void
    {
        $this->create(['name' => 'Chicken Breast'])->assertStatus(201)
            ->assertJsonPath('data.sku', 'CHICKEN-BREAST');
    }

    public function test_a_generated_sku_never_collides(): void
    {
        $this->create(['name' => 'Flour'])->assertStatus(201)->assertJsonPath('data.sku', 'FLOUR');
        $this->create(['name' => 'Flour'])->assertStatus(201)->assertJsonPath('data.sku', 'FLOUR-2');
        $this->create(['name' => 'Flour'])->assertStatus(201)->assertJsonPath('data.sku', 'FLOUR-3');
    }

    public function test_a_typed_sku_is_kept(): void
    {
        $this->create(['name' => 'Flour', 'sku' => 'ATTA-01'])->assertStatus(201)
            ->assertJsonPath('data.sku', 'ATTA-01');
    }

    public function test_an_item_starts_with_no_stock_and_no_cost(): void
    {
        $this->create()->assertStatus(201);

        $item = InventoryItem::firstOrFail();
        $this->assertSame(0.0, (float) $item->on_hand_base);
        $this->assertSame(0.0, (float) $item->cost_per_base_unit);
        // Nothing on the shelf means nothing in the books.
        $this->assertSame(0, JournalEntry::count());
        $this->assertSame(0, Stock::count());
    }

    public function test_opening_stock_becomes_a_batch_and_seeds_the_cost(): void
    {
        // An item has ONE unit, and the quantity, the cost and the selling
        // price are all expressed in it: 5 kg at Rs 200 a kilo.
        $this->create([
            'name' => 'Flour',
            'base_unit_id' => $this->unit('kg')->id,
            'opening_stock' => 5,
            'opening_unit_cost' => 20000,
            'opening_selling_price' => 30000,
        ])->assertStatus(201);

        $item = InventoryItem::firstOrFail();
        $this->assertSame(5.0, (float) $item->on_hand_base);
        $this->assertSame(20000.0, (float) $item->cost_per_base_unit);

        $batch = Stock::firstOrFail();
        $this->assertSame('OPENING', $batch->batch_number);
        $this->assertSame(5.0, (float) $batch->quantity_base);
        $this->assertSame(20000.0, (float) $batch->unit_cost);
        $this->assertSame(30000, (int) $batch->selling_price);
    }

    public function test_opening_stock_is_posted_to_the_books(): void
    {
        $this->create([
            'base_unit_id' => $this->unit('kg')->id,
            'opening_stock' => 5,
            'opening_unit_cost' => 20000,
        ])->assertStatus(201);

        // Dr Inventory · Cr Opening Balance Equity, for Rs 1,000.
        $this->assertSame(100000, $this->balance('1140')['debit']);
        $this->assertSame(100000, $this->balance('3500')['credit']);

        $movement = StockMovement::firstOrFail();
        $this->assertSame(StockMovement::TYPE_OPENING, $movement->type);
        $this->assertNotNull($movement->journal_reference);
    }

    public function test_an_item_with_stock_history_cannot_be_deleted(): void
    {
        // Opening stock posted Dr Inventory · Cr Opening Balance Equity. Deleting
        // the item used to cascade its movements away and strand that posting,
        // leaving the books holding stock that no longer exists anywhere.
        $this->create([
            'base_unit_id' => $this->unit('pc')->id,
            'opening_stock' => 10,
            'opening_unit_cost' => 12300,
        ])->assertStatus(201);

        $item = InventoryItem::firstOrFail();

        $this->actingAs($this->user, 'user')
            ->deleteJson("/api/v1/catalogue/inventory-items/{$item->id}")
            ->assertStatus(422);

        $this->assertNotNull(InventoryItem::find($item->id));
        $this->assertSame(1, StockMovement::where('inventory_item_id', $item->id)->count());
        $this->assertSame(123000, $this->balance('1140')['debit']);
    }

    public function test_an_item_with_no_history_can_still_be_deleted(): void
    {
        $this->create()->assertStatus(201);
        $item = InventoryItem::firstOrFail();

        $this->actingAs($this->user, 'user')
            ->deleteJson("/api/v1/catalogue/inventory-items/{$item->id}")
            ->assertOk();

        $this->assertNull(InventoryItem::find($item->id));
    }

    public function test_a_dated_item_needs_an_expiry_on_its_opening_stock(): void
    {
        $this->create([
            'track_expiry' => true,
            'opening_stock' => 5,
            'opening_unit_cost' => 100,
        ])->assertStatus(422);

        $this->assertSame(0, InventoryItem::count());

        $this->create([
            'track_expiry' => true,
            'opening_stock' => 5,
            'opening_unit_cost' => 100,
            'opening_expiry_date' => '2026-12-31',
        ])->assertStatus(201);

        $this->assertSame('2026-12-31', Stock::firstOrFail()->expiry_date->toDateString());
    }

    public function test_stock_is_allowed_to_run_negative_without_anyone_setting_it(): void
    {
        // A kitchen cooks before the paperwork catches up, so the column is
        // there to be read, not switched.
        $this->create()->assertStatus(201);

        $this->assertTrue(InventoryItem::firstOrFail()->allow_negative);
    }

    public function test_opening_stock_is_counted_in_the_items_own_unit(): void
    {
        // There is only ever one unit in play, so nothing is converted and
        // nothing can be entered against the wrong one.
        $this->create([
            'base_unit_id' => $this->unit('g')->id,
            'opening_stock' => 250,
            'opening_unit_cost' => 3,
        ])->assertStatus(201);

        $batch = Stock::firstOrFail();
        $this->assertSame(250.0, (float) $batch->quantity_base);
        $this->assertSame($this->unit('g')->id, InventoryItem::firstOrFail()->base_unit_id);
    }
}
