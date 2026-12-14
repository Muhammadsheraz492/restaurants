<?php

namespace Tests\Feature;

use App\Models\Branch;
use App\Models\InventoryItem;
use App\Models\StockMovement;
use App\Models\Tenant;
use App\Models\Unit;
use App\Models\User;
use App\Services\StockMovementService;
use App\Services\TenantProvisioningService;
use App\Support\TenantContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class InventoryReportTest extends TestCase
{
    use RefreshDatabase;

    protected Tenant $tenant;
    protected User $user;
    protected InventoryItem $item;

    protected function setUp(): void
    {
        parent::setUp();

        $this->tenant = app(TenantProvisioningService::class)->provision([
            'name' => 'Inventory Report Restaurant',
            'slug' => 'inventory-report-test',
            'admin_name' => 'Admin',
            'admin_email' => 'admin@inventory-report.test',
            'admin_password' => 'password',
        ]);
        app(TenantContext::class)->set($this->tenant->id);
        $this->user = User::where('tenant_id', $this->tenant->id)->firstOrFail();
        Branch::where('tenant_id', $this->tenant->id)->firstOrFail();
        $unit = Unit::where('tenant_id', $this->tenant->id)->firstOrFail();
        $this->item = InventoryItem::create([
            'name' => 'Chicken',
            'sku' => 'CHK',
            'base_unit_id' => $unit->id,
            'cost_per_base_unit' => 50000,
            'on_hand_base' => 0,
            'is_active' => true,
            'reorder_level_base' => 3,
        ]);

        $stock = app(StockMovementService::class);
        $stock->record($this->item, StockMovement::TYPE_PURCHASE, 10, [
            'unit_cost' => 50000,
            'batch_number' => 'BATCH-1',
            'expiry_date' => '2026-09-30',
            'business_date' => '2026-09-01',
        ]);
        $stock->record($this->item, StockMovement::TYPE_WASTAGE, 2, [
            'reason' => 'Test wastage',
            'business_date' => '2026-09-10',
        ]);
    }

    public function test_every_inventory_report_tab_returns_a_consistent_envelope(): void
    {
        foreach (['current', 'ledger', 'valuation', 'low_stock', 'movement', 'usage', 'losses', 'batches'] as $tab) {
            $body = $this->actingAs($this->user, 'user')
                ->getJson('/api/v1/reports/inventory-reports?tab='.$tab.'&from=2026-09-01&to=2026-09-17')
                ->assertOk()
                ->json();

            $this->assertIsArray($body['data']);
            $this->assertSame($tab, $body['meta']['tab']);
            $this->assertArrayHasKey('kpis', $body['meta']);
            $this->assertArrayHasKey('options', $body['meta']);
        }
    }
}
