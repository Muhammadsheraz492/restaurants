<?php

namespace Tests\Feature;

use App\Models\Branch;
use App\Models\InventoryItem;
use App\Models\Supplier;
use App\Models\SupplierTransaction;
use App\Models\Tenant;
use App\Models\Unit;
use App\Models\User;
use App\Services\TenantProvisioningService;
use App\Support\TenantContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * PUR-001 to PUR-006 as QA found them.
 */
class PurchasingQaFixesTest extends TestCase
{
    use RefreshDatabase;

    protected Tenant $tenant;

    protected User $user;

    protected function setUp(): void
    {
        parent::setUp();

        $this->tenant = app(TenantProvisioningService::class)->provision([
            'name' => 'Purchasing Restaurant',
            'slug' => 'purchasing-test',
            'admin_name' => 'Admin',
            'admin_email' => 'admin@purchasing.test',
            'admin_password' => 'password',
        ]);
        app(TenantContext::class)->set($this->tenant->id);
        $this->user = User::where('tenant_id', $this->tenant->id)->firstOrFail();
    }

    protected function supplier(array $data)
    {
        return $this->actingAs($this->user->fresh(), 'user')->postJson('/api/v1/purchasing/suppliers', $data + ['name' => 'QA-Sup '.uniqid()]);
    }

    /* ---- PUR-001 --------------------------------------------------------- */

    public function test_supplier_phones_must_be_real_numbers(): void
    {
        $this->supplier(['phone' => 'abcd!!@@'])->assertStatus(422)->assertJsonValidationErrors('phone');
        $this->supplier(['mobile' => '12'])->assertStatus(422)->assertJsonValidationErrors('mobile');

        $this->supplier(['phone' => '042-3571 1234', 'mobile' => '+92 300 1234567'])->assertCreated();
    }

    /* ---- PUR-002 --------------------------------------------------------- */

    public function test_supplier_tax_numbers_are_real_and_unique(): void
    {
        $this->supplier(['tax_number' => 'xyz-!!-🙂'])->assertStatus(422)->assertJsonValidationErrors('tax_number');

        $this->supplier(['tax_number' => '1234567-8'])->assertCreated();
        // The same number written differently is still the same number.
        $this->supplier(['tax_number' => '12345678'])->assertStatus(422)->assertJsonValidationErrors('tax_number');

        // Editing a supplier keeps its own number.
        $supplier = Supplier::where('tax_number', '1234567-8')->firstOrFail();
        $this->actingAs($this->user, 'user')->putJson("/api/v1/purchasing/suppliers/{$supplier->id}", [
            'name' => $supplier->name, 'tax_number' => '1234567-8',
        ])->assertOk();
    }

    /* ---- PUR-003 --------------------------------------------------------- */

    public function test_a_purchase_order_line_has_sensible_limits(): void
    {
        $supplierId = $this->supplier([])->json('data.id');
        $kg = Unit::where('code', 'kg')->firstOrFail();
        $flour = InventoryItem::create([
            'tenant_id' => $this->tenant->id, 'name' => 'QA-C-Flour', 'sku' => 'QA-FLOUR',
            'base_unit_id' => Unit::where('code', 'g')->value('id'), 'is_active' => true,
        ]);
        $order = fn (float $quantity, int $price) => $this->actingAs($this->user, 'user')->postJson('/api/v1/purchasing/purchase-orders', [
            'supplier_id' => $supplierId, 'reference' => 'QA-C-HUGE',
            'lines' => [['inventory_item_id' => $flour->id, 'unit_id' => $kg->id, 'quantity' => $quantity, 'unit_price' => $price]],
        ]);

        $order(99999999, 9999999900)->assertStatus(422)->assertJsonValidationErrors(['lines.0.quantity', 'lines.0.unit_price']);

        // The largest order allowed still totals exactly.
        $order(1000000, 1000000000)->assertCreated()->assertJsonPath('data.subtotal', 1000000 * 1000000000);
    }

    /* ---- PUR-004 --------------------------------------------------------- */

    public function test_confirming_a_purchase_order_says_so_not_sent_to_kitchen(): void
    {
        $supplierId = $this->supplier([])->json('data.id');
        $flour = InventoryItem::create([
            'tenant_id' => $this->tenant->id, 'name' => 'QA-C-Flour', 'sku' => 'QA-FLOUR',
            'base_unit_id' => Unit::where('code', 'g')->value('id'), 'is_active' => true,
        ]);
        $id = $this->actingAs($this->user, 'user')->postJson('/api/v1/purchasing/purchase-orders', [
            'supplier_id' => $supplierId,
            'lines' => [['inventory_item_id' => $flour->id, 'unit_id' => Unit::where('code', 'kg')->value('id'), 'quantity' => 5, 'unit_price' => 20000]],
        ])->assertCreated()->json('data.id');

        $this->actingAs($this->user, 'user')->postJson("/api/v1/purchasing/purchase-orders/{$id}/confirm")
            ->assertOk()->assertJsonPath('toast.message', 'Purchase order confirmed.');
        $this->actingAs($this->user, 'user')->postJson("/api/v1/purchasing/purchase-orders/{$id}/cancel", ['reason' => 'Supplier out of stock'])
            ->assertOk()->assertJsonPath('toast.message', 'Purchase order cancelled.')->assertJsonPath('data.cancel_reason', 'Supplier out of stock');
    }

    /* ---- PUR-005 --------------------------------------------------------- */

    public function test_a_supplier_opening_balance_cannot_be_negative(): void
    {
        $this->supplier(['opening_balance' => -50000])->assertStatus(422)->assertJsonValidationErrors('opening_balance');
        $this->supplier(['opening_balance' => 50000])->assertCreated();
    }

    /* ---- PUR-006 --------------------------------------------------------- */

    public function test_an_overpayment_that_also_overdraws_cash_asks_once(): void
    {
        // Owed nothing, and Cash in Hand is empty: both warnings apply.
        $supplierId = $this->supplier([])->json('data.id');
        $pay = fn (array $extra = []) => $this->actingAs($this->user, 'user')->postJson('/api/v1/purchasing/supplier-payments', $extra + [
            'supplier_id' => $supplierId, 'amount' => 500000, 'method' => 'cash',
        ]);

        // One question covers both, and says which confirmations it settles.
        $asked = $pay()->assertStatus(422)->assertJsonPath('confirm', 'confirm_overpay')
            ->assertJsonPath('also_confirm', ['confirm_overdraw']);
        $this->assertStringContainsString('Cash in Hand', $asked->json('message'));

        // The cash check is never skipped by the overpayment answer alone...
        $pay(['confirm_overpay' => true])->assertStatus(422)->assertJsonPath('code', 'cash_shortfall');
        // ...but the one "go ahead", sending both, is enough.
        $pay(['confirm_overpay' => true, 'confirm_overdraw' => true])->assertCreated();
    }

    public function test_supplier_master_can_be_changed_without_a_selected_branch(): void
    {
        $this->actingAs($this->user->fresh(), 'user')
            ->postJson('/api/v1/me/branch', ['branch_id' => null])
            ->assertOk();

        $openingName = 'Opening balance supplier '.uniqid();
        $this->supplier(['name' => $openingName, 'opening_balance' => 100_000])
            ->assertStatus(422)
            ->assertJsonValidationErrors('opening_balance');
        $this->assertDatabaseMissing('suppliers', ['name' => $openingName]);

        $created = $this->supplier(['name' => 'Global supplier '.uniqid()])->assertCreated();
        $supplierId = $created->json('data.id');

        $this->actingAs($this->user->fresh(), 'user')
            ->putJson("/api/v1/purchasing/suppliers/{$supplierId}", [
                'name' => $created->json('data.name'),
                'city' => 'Lahore',
            ])
            ->assertOk()
            ->assertJsonPath('data.city', 'Lahore');
    }

    public function test_supplier_payment_uses_the_active_branch_not_the_default_branch(): void
    {
        $main = Branch::where('tenant_id', $this->tenant->id)->orderBy('id')->firstOrFail();
        $second = Branch::create([
            'tenant_id' => $this->tenant->id,
            'name' => 'Second Kitchen',
            'code' => 'SECOND',
            'is_active' => true,
        ]);
        $supplierId = $this->supplier([
            'name' => 'Branch payment supplier '.uniqid(),
            'opening_balance' => 100_000,
        ])->json('data.id');
        $this->assertDatabaseHas('supplier_transactions', [
            'supplier_id' => $supplierId,
            'event' => SupplierTransaction::EVENT_OPENING_BALANCE,
            'branch_id' => $main->id,
        ]);

        $this->actingAs($this->user->fresh(), 'user')
            ->postJson('/api/v1/me/branch', ['branch_id' => $second->id])
            ->assertOk();

        $this->actingAs($this->user->fresh(), 'user')
            ->postJson('/api/v1/purchasing/supplier-payments', [
                'supplier_id' => $supplierId,
                'amount' => 1_000,
                'method' => 'bank',
            ])
            ->assertCreated()
            ->assertJsonPath('data.branch', $second->name);

        $this->assertDatabaseHas('supplier_payments', [
            'supplier_id' => $supplierId,
            'branch_id' => $second->id,
            'amount' => 1_000,
        ]);

        $this->getJson("/api/v1/purchasing/suppliers/{$supplierId}/statement")
            ->assertOk()
            ->assertJsonPath('data.0.branch', $second->name);
    }
}
