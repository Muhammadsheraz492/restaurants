<?php

namespace Tests\Feature;

use App\Models\Category;
use App\Models\Customer;
use App\Models\CustomerTransaction;
use App\Models\Combo;
use App\Models\ComboSlot;
use App\Models\ComboSlotOption;
use App\Models\MenuItem;
use App\Models\MenuItemVariant;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\PriceRule;
use App\Models\Tax;
use App\Models\Tenant;
use App\Models\User;
use App\Models\Supplier;
use App\Models\SupplierTransaction;
use App\Services\ComboService;
use App\Services\OrderService;
use App\Services\TenantProvisioningService;
use App\Support\TenantContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class LateQaFixesTest extends TestCase
{
    use RefreshDatabase;

    protected Tenant $tenant;

    protected User $user;

    protected Category $category;

    protected MenuItemVariant $variant;

    protected function setUp(): void
    {
        parent::setUp();

        $this->tenant = app(TenantProvisioningService::class)->provision([
            'name' => 'Late QA Fixes Restaurant',
            'slug' => 'late-qa-fixes',
            'admin_name' => 'Admin',
            'admin_email' => 'admin@late-qa-fixes.test',
            'admin_password' => 'password',
        ]);

        app(TenantContext::class)->set($this->tenant->id);
        $this->user = User::where('tenant_id', $this->tenant->id)->firstOrFail();
        $this->category = Category::create(['name' => 'QA', 'sort_order' => 0, 'is_active' => true]);

        $item = MenuItem::create([
            'tenant_id' => $this->tenant->id,
            'category_id' => $this->category->id,
            'name' => 'QA Component',
            'is_active' => true,
            'is_available' => true,
        ]);

        $this->variant = MenuItemVariant::create([
            'tenant_id' => $this->tenant->id,
            'menu_item_id' => $item->id,
            'name' => 'Regular',
            'price' => 10000,
            'is_default' => true,
            'is_active' => true,
        ]);
    }

    protected function sellOne(array $line = []): Order
    {
        $orders = app(OrderService::class);
        $order = $orders->open(['order_type' => Order::TYPE_TAKEAWAY]);
        $orders->syncItems($order, [$line ?: [
            'variant_id' => $this->variant->id,
            'quantity' => 1,
        ]]);

        return $order->fresh();
    }

    protected function rule(): PriceRule
    {
        return PriceRule::create([
            'tenant_id' => $this->tenant->id,
            'name' => 'QA used rule',
            'scope' => PriceRule::SCOPE_ITEM,
            'discount_type' => PriceRule::TYPE_PERCENT,
            'discount_value' => 10,
            'priority' => 100,
            'stackable' => false,
            'is_active' => true,
        ]);
    }

    public function test_deleting_a_used_price_rule_returns_a_retired_outcome(): void
    {
        $rule = $this->rule();
        $this->sellOne();

        $response = $this->actingAs($this->user, 'user')
            ->deleteJson("/api/v1/pricing/price-rules/{$rule->id}")
            ->assertOk();

        $response->assertJsonPath('retired', true);
        $this->assertStringContainsString('Retired', $response->json('message'));
        $this->assertFalse($rule->fresh()->is_active);
    }

    public function test_deleting_a_used_combo_returns_a_retired_outcome(): void
    {
        $combo = Combo::create([
            'tenant_id' => $this->tenant->id,
            'category_id' => $this->category->id,
            'name' => 'QA used combo',
            'price' => 10000,
            'is_active' => true,
        ]);

        $order = $this->sellOne();
        OrderItem::where('order_id', $order->id)->update(['combo_id' => $combo->id]);

        $response = $this->actingAs($this->user, 'user')
            ->deleteJson("/api/v1/pricing/combos/{$combo->id}")
            ->assertOk();

        $response->assertJsonPath('retired', true);
        $this->assertStringContainsString('Retired', $response->json('message'));
        $this->assertFalse($combo->fresh()->is_active);
    }

    public function test_a_combo_tax_is_snapshotted_onto_every_component_line(): void
    {
        $componentTax = Tax::create([
            'tenant_id' => $this->tenant->id,
            'name' => 'Component tax',
            'rate' => 5,
            'is_inclusive' => false,
            'is_active' => true,
        ]);
        $comboTax = Tax::create([
            'tenant_id' => $this->tenant->id,
            'name' => 'Combo tax',
            'rate' => 16,
            'is_inclusive' => false,
            'is_active' => true,
        ]);
        $this->variant->menuItem->update(['tax_id' => $componentTax->id]);

        $combo = Combo::create([
            'tenant_id' => $this->tenant->id,
            'category_id' => $this->category->id,
            'tax_id' => $comboTax->id,
            'name' => 'QA taxed combo',
            'price' => 10000,
            'is_active' => true,
        ]);
        $slot = ComboSlot::create([
            'tenant_id' => $this->tenant->id,
            'combo_id' => $combo->id,
            'name' => 'Main',
            'min_choices' => 1,
            'max_choices' => 1,
            'quantity' => 1,
            'sort_order' => 0,
        ]);
        ComboSlotOption::create([
            'tenant_id' => $this->tenant->id,
            'combo_slot_id' => $slot->id,
            'menu_item_variant_id' => $this->variant->id,
            'price_delta' => 0,
            'sort_order' => 0,
        ]);

        $order = app(OrderService::class)->open(['order_type' => Order::TYPE_TAKEAWAY]);
        $lines = app(ComboService::class)->buildLines($combo, [[
            'combo_slot_id' => $slot->id,
            'menu_item_variant_id' => $this->variant->id,
        ]]);
        app(OrderService::class)->syncItems($order, $lines);

        $line = $order->fresh()->items()->sole();
        $this->assertSame(16.0, (float) $line->tax_rate);
        $this->assertFalse($line->tax_inclusive);
        $this->assertSame(11600, (int) $order->fresh()->total);
    }

    public function test_customer_and_supplier_ledger_summaries_work_without_a_party_filter(): void
    {
        $customer = Customer::create(['name' => 'QA Credit Customer', 'phone' => '03001112222']);
        CustomerTransaction::create([
            'customer_id' => $customer->id,
            'type' => CustomerTransaction::TYPE_DEBIT,
            'event' => CustomerTransaction::EVENT_SALE,
            'amount' => 10000,
            'transaction_date' => now()->toDateString(),
            'reference' => 'QA-CUSTOMER-SALE',
        ]);

        $supplier = Supplier::create(['name' => 'QA Supplier']);
        SupplierTransaction::create([
            'supplier_id' => $supplier->id,
            'type' => SupplierTransaction::TYPE_CREDIT,
            'event' => SupplierTransaction::EVENT_GOODS_RECEIPT,
            'amount' => 20000,
            'transaction_date' => now()->toDateString(),
            'reference' => 'QA-SUPPLIER-RECEIPT',
        ]);

        $date = now()->toDateString();
        $this->actingAs($this->user, 'user')
            ->getJson('/api/v1/reports/customer-reports?tab=ledger&from='.$date.'&to='.$date)
            ->assertOk()
            ->assertJsonPath('data', [])
            ->assertJsonPath('meta.requires_customer', true)
            ->assertJsonPath('meta.kpis.sales', 10000)
            ->assertJsonPath('meta.kpis.closing', 10000);

        $this->actingAs($this->user, 'user')
            ->getJson('/api/v1/reports/supplier-reports?tab=ledger&from='.$date.'&to='.$date)
            ->assertOk()
            ->assertJsonPath('data', [])
            ->assertJsonPath('meta.requires_supplier', true)
            ->assertJsonPath('meta.kpis.purchases', 20000)
            ->assertJsonPath('meta.kpis.closing', 20000);
    }
}
