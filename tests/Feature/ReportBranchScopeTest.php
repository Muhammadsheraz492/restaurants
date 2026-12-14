<?php

namespace Tests\Feature;

use App\Models\Branch;
use App\Models\Customer;
use App\Models\InventoryItem;
use App\Models\Order;
use App\Models\Payment;
use App\Models\PaymentMethod;
use App\Models\Stock;
use App\Models\Unit;
use App\Models\User;
use App\Services\TenantProvisioningService;
use App\Support\TenantContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class ReportBranchScopeTest extends TestCase
{
    use RefreshDatabase;

    protected User $user;
    protected Branch $main;
    protected Branch $second;

    protected function setUp(): void
    {
        parent::setUp();

        $tenant = app(TenantProvisioningService::class)->provision([
            'name' => 'Report Branch Restaurant',
            'slug' => 'report-branch-test',
            'admin_name' => 'Admin',
            'admin_email' => 'admin@report-branch.test',
            'admin_password' => 'password',
        ]);

        app(TenantContext::class)->set($tenant->id);
        $this->user = User::where('tenant_id', $tenant->id)->firstOrFail();
        $this->main = Branch::where('tenant_id', $tenant->id)->where('is_main', true)->firstOrFail();
        $this->second = Branch::create([
            'tenant_id' => $tenant->id,
            'name' => 'Second Branch',
            'code' => 'SECOND',
            'is_active' => true,
        ]);
    }

    public function test_sales_reports_filter_joined_payments_to_the_active_branch(): void
    {
        $method = PaymentMethod::create([
            'tenant_id' => $this->user->tenant_id,
            'name' => 'Cash',
            'code' => 'cash',
            'opens_drawer' => true,
            'is_active' => true,
        ]);

        $main = $this->order($this->main, 10000, 10001, $method);
        $second = $this->order($this->second, 25000, 10002, $method);

        $this->user->setCurrentBranch($this->second);

        $response = $this->actingAs($this->user->fresh(), 'user')
            ->getJson('/api/v1/reports/sales-by-payment-method?from=2026-09-01&to=2026-09-30')
            ->assertOk();

        $this->assertSame(1, $response->json('data.0.payments'));
        $this->assertSame(25000, $response->json('data.0.amount'));
        $this->assertNotNull($main->id);
        $this->assertNotNull($second->id);
    }

    public function test_inventory_reports_use_branch_stock_layers_not_the_global_item_cache(): void
    {
        $unit = Unit::where('tenant_id', $this->user->tenant_id)->firstOrFail();
        $item = InventoryItem::create([
            'tenant_id' => $this->user->tenant_id,
            'name' => 'Branch chicken',
            'sku' => 'BR-CHK',
            'base_unit_id' => $unit->id,
            'on_hand_base' => 17,
            'cost_per_base_unit' => 50000,
            'reorder_level_base' => 3,
            'is_active' => true,
        ]);

        Stock::create([
            'tenant_id' => $this->user->tenant_id,
            'branch_id' => $this->main->id,
            'inventory_item_id' => $item->id,
            'quantity_base' => 5,
            'unit_cost' => 40000,
            'total_cost' => 200000,
            'received_at' => now(),
        ]);
        Stock::create([
            'tenant_id' => $this->user->tenant_id,
            'branch_id' => $this->second->id,
            'inventory_item_id' => $item->id,
            'quantity_base' => 12,
            'unit_cost' => 60000,
            'total_cost' => 720000,
            'received_at' => now(),
        ]);

        $this->user->setCurrentBranch($this->second);

        $response = $this->actingAs($this->user->fresh(), 'user')
            ->getJson('/api/v1/reports/inventory-reports?tab=current')
            ->assertOk();

        $row = collect($response->json('data'))->firstWhere('inventory_item_id', $item->id);
        $this->assertSame(12.0, (float) $row['available']);
        $this->assertSame(720000, $row['stock_value']);
    }

    public function test_report_suite_respects_the_active_branch_and_exposes_only_accessible_options(): void
    {
        $method = PaymentMethod::create([
            'tenant_id' => $this->user->tenant_id,
            'name' => 'Card',
            'code' => 'card',
            'is_active' => true,
        ]);
        $this->order($this->main, 10000, 10011, $method);
        $this->order($this->second, 30000, 10012, $method);
        $this->user->setCurrentBranch($this->second);

        $response = $this->actingAs($this->user->fresh(), 'user')
            ->getJson('/api/v1/report-suite/hourly_sales?from=2026-09-01&to=2026-09-30')
            ->assertOk();

        $this->assertSame(1, $response->json('meta.kpis.0.value'));
        $this->assertSame('Second Branch', $response->json('meta.branch.name'));

        $catalogue = $this->getJson('/api/v1/report-suite')->assertOk();
        $this->assertEqualsCanonicalizing(
            [$this->main->id, $this->second->id],
            collect($catalogue->json('meta.branches'))->pluck('id')->all(),
        );
    }

    protected function order(Branch $branch, int $total, int $number, PaymentMethod $method): Order
    {
        $customer = Customer::create([
            'tenant_id' => $this->user->tenant_id,
            'branch_id' => $branch->id,
            'name' => 'Report customer '.$number,
            'phone' => '0300'.$number,
        ]);

        $order = Order::create([
            'tenant_id' => $this->user->tenant_id,
            'branch_id' => $branch->id,
            'order_number' => $number,
            'order_type' => Order::TYPE_TAKEAWAY,
            'status' => Order::STATUS_COMPLETED,
            'customer_id' => $customer->id,
            'subtotal' => $total,
            'discount_total' => 0,
            'tax_total' => 0,
            'total' => $total,
            'completed_at' => '2026-09-15 12:00:00',
        ]);

        Payment::create([
            'tenant_id' => $this->user->tenant_id,
            'order_id' => $order->id,
            'payment_method_id' => $method->id,
            'amount' => $total,
            'tax_attributed' => 0,
        ]);

        return $order;
    }
}
