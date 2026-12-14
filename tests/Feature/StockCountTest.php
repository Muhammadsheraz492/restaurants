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
use App\Services\StockCountService;
use App\Services\StockMovementService;
use App\Services\TenantProvisioningService;
use App\Support\TenantContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Stock counts. The counter records what is physically on the shelf, so
 * posting must land on-hand on exactly that figure — even when stock moved
 * (a sale, a wastage) between opening the sheet and posting it.
 */
class StockCountTest extends TestCase
{
    use RefreshDatabase;

    protected Tenant $tenant;

    protected InventoryItem $item;

    protected function setUp(): void
    {
        parent::setUp();

        $this->tenant = app(TenantProvisioningService::class)->provision([
            'name' => 'Count Test Restaurant',
            'slug' => 'count-test',
            'admin_name' => 'Admin',
            'admin_email' => 'admin@count.test',
            'admin_password' => 'password',
        ]);

        app(TenantContext::class)->set($this->tenant->id);

        Branch::where('tenant_id', $this->tenant->id)->firstOrFail();

        // 17 kg of tomatoes at Rs 150 a kilo.
        $this->item = InventoryItem::create([
            'name' => 'Tomato',
            'sku' => 'TOM',
            'base_unit_id' => Unit::firstOrFail()->id,
            'cost_per_base_unit' => 15000,
            'on_hand_base' => 17,
            'is_active' => true,
        ]);
    }

    protected function countTo(float $counted, ?callable $whileOpen = null): InventoryItem
    {
        $counts = app(StockCountService::class);
        $count = $counts->open(['tenant_id' => $this->tenant->id], [$this->item->id]);

        if ($whileOpen) {
            $whileOpen();
        }

        $line = $count->lines->first();
        $count = $counts->save($count, [['id' => $line->id, 'counted_base' => $counted]]);
        $counts->post($count);

        return $this->item->fresh();
    }

    protected function lossPosted(): int
    {
        $account = Account::where('code', '5500')->firstOrFail();

        return (int) JournalEntry::where('account_id', $account->id)->sum('debit');
    }

    public function test_posting_lands_on_hand_on_the_counted_quantity(): void
    {
        $item = $this->countTo(15);

        $this->assertSame(15.0, (float) $item->on_hand_base);
        $this->assertSame(30000, $this->lossPosted()); // 2 kg × Rs 150
    }

    public function test_stock_moved_while_the_count_was_open_is_not_deducted_twice(): void
    {
        // Frozen at 17; 2 kg is wasted while the count is open (on hand 15);
        // the counter finds 15 on the shelf.
        $item = $this->countTo(15, function () {
            app(StockMovementService::class)->record($this->item->fresh(), StockMovement::TYPE_WASTAGE, -2, [
                'unit_cost' => 15000,
                'reason' => 'Spoiled',
            ]);
        });

        $this->assertSame(15.0, (float) $item->on_hand_base);
        // The shelf matched the books at posting time: no count loss at all.
        $this->assertSame(0, $this->lossPosted());
        $this->assertSame(0, StockMovement::where('type', StockMovement::TYPE_COUNT_CORRECTION)->count());
    }
    public function test_the_sheet_shows_the_variance_that_will_post(): void
    {
        // Run 2: tomatoes frozen when the count opened; 2 kg wasted while it is open.
        $counts = app(StockCountService::class);
        $count = $counts->open(['tenant_id' => $this->tenant->id], [$this->item->id]);
        app(StockMovementService::class)->record($this->item->fresh(), StockMovement::TYPE_WASTAGE, -2, [
            'unit_cost' => 15000, 'reason' => 'Spoiled',
        ]);

        $user = User::where('tenant_id', $this->tenant->id)->firstOrFail();
        $line = $this->actingAs($user, 'user')->getJson("/api/v1/inventory/stock-counts/{$count->id}")
            ->assertOk()->json('data.lines.0');

        // The frozen figure stays for reference; the one posting uses is now.
        $this->assertSame(17.0, (float) $line['theoretical_base']);
        $this->assertSame(15.0, (float) $line['on_hand_base']);
    }

    public function test_the_sheet_exposes_positive_surplus_totals(): void
    {
        $counts = app(StockCountService::class);
        $count = $counts->open(['tenant_id' => $this->tenant->id], [$this->item->id]);
        $line = $count->lines->first();
        $counts->save($count, [['id' => $line->id, 'counted_base' => 19]]);

        $user = User::where('tenant_id', $this->tenant->id)->firstOrFail();
        $totals = $this->actingAs($user, 'user')
            ->getJson("/api/v1/inventory/stock-counts/{$count->id}")
            ->assertOk()
            ->json('data.totals');

        $this->assertSame(30_000, (int) $totals['surplus_value']);
        $this->assertSame(0, (int) $totals['shortfall_value']);
        $this->assertSame(30_000, (int) $totals['variance_value']);
    }
}
