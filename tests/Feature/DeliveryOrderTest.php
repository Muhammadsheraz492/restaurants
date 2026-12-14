<?php

namespace Tests\Feature;

use App\Models\Branch;
use App\Models\Category;
use App\Models\Customer;
use App\Models\CustomerAddress;
use App\Models\Delivery;
use App\Models\DeliveryZone;
use App\Models\InventoryItem;
use App\Models\JournalEntry;
use App\Models\MenuItem;
use App\Models\MenuItemVariant;
use App\Models\Order;
use App\Models\Payment;
use App\Models\PaymentRefund;
use App\Models\RegisterSession;
use App\Models\Rider;
use App\Models\StockMovement;
use App\Models\Tenant;
use App\Models\Unit;
use App\Services\StockMovementService;
use App\Models\User;
use App\Services\LedgerService;
use App\Services\TenantProvisioningService;
use App\Support\TenantContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * A delivery order from the till: the zone's fee rides on the bill, the
 * order goes out with a rider unpaid, and marking it delivered settles it
 * as cash on delivery — food to Sales, the fee to Delivery & Service Charges.
 */
class DeliveryOrderTest extends TestCase
{
    use RefreshDatabase;

    protected Tenant $tenant;

    protected User $user;

    protected CustomerAddress $address;

    protected Rider $rider;

    protected MenuItemVariant $variant;

    protected function setUp(): void
    {
        parent::setUp();

        config(['broadcasting.default' => 'null']);

        $this->tenant = app(TenantProvisioningService::class)->provision([
            'name' => 'Delivery Test Restaurant',
            'slug' => 'delivery-test',
            'admin_name' => 'Admin',
            'admin_email' => 'admin@delivery.test',
            'admin_password' => 'password',
        ]);

        app(TenantContext::class)->set($this->tenant->id);

        $this->user = User::where('tenant_id', $this->tenant->id)->firstOrFail();
        $branch = Branch::where('tenant_id', $this->tenant->id)->firstOrFail();

        RegisterSession::create([
            'tenant_id' => $this->tenant->id,
            'branch_id' => $branch->id,
            'cashier_id' => $this->user->id,
            'opened_by' => $this->user->id,
            'business_date' => now()->toDateString(),
            'status' => RegisterSession::STATUS_OPEN,
            'opening_float' => 0,
            'opened_at' => now(),
        ]);

        $zone = DeliveryZone::create([
            'tenant_id' => $this->tenant->id, 'name' => 'Gulberg', 'code' => 'GLB',
            'delivery_fee' => 150_00, 'min_order' => 0, 'eta_minutes' => 30, 'is_active' => true, 'sort_order' => 0,
        ]);
        $customer = Customer::create([
            'tenant_id' => $this->tenant->id, 'code' => 'CUS-00001', 'name' => 'Ayesha', 'phone' => '03001234567', 'is_active' => true,
        ]);
        $this->address = CustomerAddress::create([
            'tenant_id' => $this->tenant->id, 'customer_id' => $customer->id, 'delivery_zone_id' => $zone->id,
            'label' => 'Home', 'line1' => '12 Main Blvd', 'city' => 'Lahore', 'is_default' => true,
        ]);
        $this->rider = Rider::create(['tenant_id' => $this->tenant->id, 'name' => 'Bilal', 'phone' => '03009999999', 'is_active' => true, 'float_amount' => 0]);

        $category = Category::firstOrCreate(['name' => 'Mains'], ['sort_order' => 0, 'is_active' => true]);
        $item = MenuItem::create(['tenant_id' => $this->tenant->id, 'category_id' => $category->id, 'name' => 'Karahi', 'is_active' => true, 'is_available' => true]);
        $this->variant = MenuItemVariant::create([
            'tenant_id' => $this->tenant->id, 'menu_item_id' => $item->id, 'name' => 'Regular', 'price' => 1000_00, 'is_default' => true, 'is_active' => true, 'sort_order' => 0,
        ]);
    }

    protected function api()
    {
        return $this->actingAs($this->user, 'user');
    }

    protected function openDeliveryOrder(): array
    {
        $order = $this->api()->postJson('/api/v1/orders', [
            'order_type' => 'delivery',
            'customer_id' => $this->address->customer_id,
            'customer_address_id' => $this->address->id,
        ])->assertCreated()->json('data');

        return $this->api()->putJson("/api/v1/orders/{$order['id']}", [
            'items' => [['variant_id' => $this->variant->id, 'quantity' => 1]],
        ])->assertOk()->json('data');
    }

    public function test_the_zone_fee_is_added_to_a_delivery_bill(): void
    {
        $order = $this->openDeliveryOrder();

        $this->assertSame(150_00, $order['delivery_fee']);
        $this->assertSame('Gulberg', $order['delivery_zone']);
        $this->assertSame(1150_00, $order['total']);
    }

    public function test_a_takeaway_carries_no_fee(): void
    {
        $order = $this->api()->postJson('/api/v1/orders', ['order_type' => 'takeaway'])->json('data');
        $order = $this->api()->putJson("/api/v1/orders/{$order['id']}", [
            'items' => [['variant_id' => $this->variant->id, 'quantity' => 1]],
        ])->json('data');

        $this->assertSame(0, $order['delivery_fee']);
        $this->assertSame(1000_00, $order['total']);
    }

    public function test_sending_out_assigns_the_rider_and_leaves_the_bill_open(): void
    {
        $order = $this->openDeliveryOrder();

        $sent = $this->api()->postJson("/api/v1/orders/{$order['id']}/send-out", ['rider_id' => $this->rider->id])
            ->assertOk()
            ->json('data');

        $this->assertSame('open', $sent['status']);
        $this->assertSame('out', $sent['delivery']['status']);
        $this->assertSame('Bilal', $sent['delivery']['rider']);
        $this->assertSame(1150_00, $sent['delivery']['cod_amount']);
        // The kitchen got it on the way out.
        $this->assertNotNull(Order::find($order['id'])->activeItems()->first()->fired_at);
    }

    public function test_one_rider_can_carry_several_orders_but_an_order_goes_out_once(): void
    {
        $first = $this->openDeliveryOrder();
        $second = $this->openDeliveryOrder();

        $this->api()->postJson("/api/v1/orders/{$first['id']}/send-out", ['rider_id' => $this->rider->id])->assertOk();
        $this->api()->postJson("/api/v1/orders/{$second['id']}/send-out", ['rider_id' => $this->rider->id])
            ->assertOk()
            ->assertJsonPath('data.delivery.rider', 'Bilal');

        $this->assertSame(2, Delivery::where('rider_id', $this->rider->id)->where('status', Delivery::STATUS_OUT)->count());

        // Sending the same bill again is refused — it is already on the road.
        $this->api()->postJson("/api/v1/orders/{$first['id']}/send-out", ['rider_id' => $this->rider->id])
            ->assertStatus(422)
            ->assertJsonPath('message', fn ($m) => str_contains($m, 'already out with Bilal'));

        // The board/till may correct the zone while the order is on the road;
        // the run keeps its OUT status and follows the order's new zone.
        $far = DeliveryZone::create([
            'tenant_id' => $this->tenant->id, 'name' => 'DHA', 'code' => 'DHA',
            'delivery_fee' => 250_00, 'min_order' => 0, 'eta_minutes' => 45, 'is_active' => true, 'sort_order' => 1,
        ]);
        $updated = $this->api()->putJson("/api/v1/orders/{$first['id']}", ['delivery_zone_id' => $far->id])
            ->assertOk()
            ->json('data');
        $this->assertSame('DHA', $updated['delivery_zone']);
        $this->assertSame('out', $updated['delivery']['status']);
        $this->assertSame(1250_00, (int) Order::find($first['id'])->total);
        $this->assertSame(1250_00, (int) Delivery::where('order_id', $first['id'])->value('cod_amount'));
        $this->assertSame(1250_00, (int) $updated['delivery']['cod_amount']);

        // Editing the zone fee also reprices its still-open delivery runs.
        $this->api()->putJson("/api/v1/delivery/zones/{$far->id}", [
            'name' => 'DHA', 'delivery_fee' => 300_00, 'min_order' => 0,
            'eta_minutes' => 45, 'is_active' => true,
        ])->assertOk();
        $this->assertSame(1300_00, (int) Order::find($first['id'])->total);
        $this->assertSame(1300_00, (int) Delivery::where('order_id', $first['id'])->value('cod_amount'));

        // The board uses its own zone action, separate from rider assignment.
        $deliveryId = Delivery::where('order_id', $first['id'])->value('id');
        $this->api()->putJson("/api/v1/delivery/runs/{$deliveryId}/zone", [
            'delivery_zone_id' => $this->address->delivery_zone_id,
        ])->assertOk();
        $this->assertSame($this->address->delivery_zone_id, Delivery::where('order_id', $first['id'])->value('delivery_zone_id'));
        $this->assertSame(1150_00, (int) Order::find($first['id'])->total);
        $this->assertSame(1150_00, (int) Delivery::where('order_id', $first['id'])->value('cod_amount'));

        $replacement = Rider::create([
            'tenant_id' => $this->tenant->id, 'name' => 'Hamza', 'phone' => '03008888888',
            'is_active' => true, 'float_amount' => 0,
        ]);
        $updated = $this->api()->putJson("/api/v1/orders/{$first['id']}", ['rider_id' => $replacement->id])
            ->assertOk()
            ->json('data');
        $this->assertSame('Hamza', $updated['delivery']['rider']);
        $this->assertSame('out', $updated['delivery']['status']);
    }

    public function test_sending_out_needs_a_rider_and_a_zone_but_no_customer(): void
    {
        $order = $this->openDeliveryOrder();

        $this->api()->postJson("/api/v1/orders/{$order['id']}/send-out", [])->assertStatus(422);

        // No customer on file at all: a zone picked at the till is enough.
        $zoneId = $this->address->delivery_zone_id;
        $walkIn = $this->api()->postJson('/api/v1/orders', ['order_type' => 'delivery', 'customer_name' => 'Phone order', 'delivery_zone_id' => $zoneId])->json('data');
        $walkIn = $this->api()->putJson("/api/v1/orders/{$walkIn['id']}", ['items' => [['variant_id' => $this->variant->id, 'quantity' => 1]]])->json('data');
        $this->assertSame(150_00, $walkIn['delivery_fee']);

        $this->api()->postJson("/api/v1/orders/{$walkIn['id']}/send-out", ['rider_id' => $this->rider->id])
            ->assertOk()
            ->assertJsonPath('data.delivery.status', 'out');

        // Neither a zone nor an address: refused.
        $nowhere = $this->api()->postJson('/api/v1/orders', ['order_type' => 'delivery'])->json('data');
        $this->api()->putJson("/api/v1/orders/{$nowhere['id']}", ['items' => [['variant_id' => $this->variant->id, 'quantity' => 1]]]);
        $this->api()->postJson("/api/v1/orders/{$nowhere['id']}/send-out", ['rider_id' => $this->rider->id])
            ->assertStatus(422)
            ->assertJsonPath('message', 'Pick a delivery zone first.');
    }

    public function test_a_zone_picked_at_the_till_overrides_the_address_zone(): void
    {
        $far = DeliveryZone::create([
            'tenant_id' => $this->tenant->id, 'name' => 'DHA', 'code' => 'DHA',
            'delivery_fee' => 250_00, 'min_order' => 0, 'eta_minutes' => 45, 'is_active' => true, 'sort_order' => 1,
        ]);

        $order = $this->openDeliveryOrder();
        $this->assertSame(150_00, $order['delivery_fee']);

        $order = $this->api()->putJson("/api/v1/orders/{$order['id']}", ['delivery_zone_id' => $far->id])->assertOk()->json('data');

        $this->assertSame(250_00, $order['delivery_fee']);
        $this->assertSame('DHA', $order['delivery_zone']);
        $this->assertSame(1250_00, $order['total']);
    }

    public function test_charging_as_cash_on_delivery_then_sending_keeps_the_cash_with_the_rider(): void
    {
        $order = $this->openDeliveryOrder();
        $cod = \App\Models\PaymentMethod::firstOrCreate(
            ['tenant_id' => $this->tenant->id, 'code' => 'cod'],
            ['name' => 'Cash on delivery', 'opens_drawer' => false, 'is_active' => true, 'sort_order' => 4],
        );

        $this->api()->postJson("/api/v1/orders/{$order['id']}/pay", [
            'payments' => [['payment_method_id' => $cod->id, 'amount' => 1150_00]],
            'print' => false,
        ])->assertOk();

        // Paid, and it can still leave with a rider — the run carries the COD.
        $sent = $this->api()->postJson("/api/v1/orders/{$order['id']}/send-out", ['rider_id' => $this->rider->id])->assertOk()->json('data');
        $this->assertSame('completed', $sent['status']);
        $this->assertSame('out', $sent['delivery']['status']);
        $this->assertSame(0, $sent['delivery']['cod_amount']);

        $otherZone = DeliveryZone::create([
            'tenant_id' => $this->tenant->id, 'name' => 'DHA', 'code' => 'DHA',
            'delivery_fee' => 250_00, 'min_order' => 0, 'eta_minutes' => 45, 'is_active' => true, 'sort_order' => 1,
        ]);
        $this->api()->putJson("/api/v1/delivery/runs/{$sent['delivery']['id']}/zone", [
            'delivery_zone_id' => $otherZone->id,
        ])->assertStatus(422)->assertJsonPath('message', 'A paid delivery cannot change its zone.');

        // Counted as the drawer's from the charge: the rider brings it in, and
        // the blind close reconciles it — no separate settlement step.
        $session = RegisterSession::where('cashier_id', $this->user->id)->firstOrFail();
        $registers = app(\App\Services\RegisterSessionService::class);
        $this->assertSame(1150_00, $registers->cashSales($session));
        $this->assertSame(1150_00, $registers->expectedCash($session));

        // Delivered: the run closes out on its own — nothing for the board to settle.
        $this->api()->postJson("/api/v1/delivery/runs/{$sent['delivery']['id']}/deliver", ['collected_amount' => 1150_00])->assertOk();
        $this->assertSame(0, (int) $this->rider->fresh()->float_amount);
        $this->assertNotNull(Delivery::find($sent['delivery']['id'])->settled_at);
        $this->assertSame(0, app(\App\Services\DeliveryService::class)->riderSummary($this->rider->fresh())['cash_collected']);

        // Nothing to settle, and the drawer figure has not doubled.
        $this->api()->postJson("/api/v1/delivery/riders/{$this->rider->id}/settle")->assertStatus(422);
        $this->assertSame(1150_00, $registers->expectedCash($session->fresh()));
    }

    public function test_charging_a_bill_that_is_already_out_keeps_its_run_and_reprices_the_cod(): void
    {
        $order = $this->openDeliveryOrder();
        $sent = $this->api()->postJson("/api/v1/orders/{$order['id']}/send-out", ['rider_id' => $this->rider->id])->json('data');
        $this->assertSame(1150_00, $sent['delivery']['cod_amount']);

        // Paid by card at the counter after the rider left: nothing to collect.
        $card = \App\Models\PaymentMethod::where('code', 'card')->firstOrFail();
        $paid = $this->api()->postJson("/api/v1/orders/{$order['id']}/pay", [
            'payments' => [['payment_method_id' => $card->id, 'amount' => 1150_00]],
            'print' => false,
        ])->assertOk()->json('data');

        // The same run, still out with the same rider, on the pay response.
        $this->assertSame($sent['delivery']['id'], $paid['delivery']['id']);
        $this->assertSame('out', $paid['delivery']['status']);
        $this->assertSame('Bilal', $paid['delivery']['rider']);
        $this->assertSame(0, $paid['delivery']['cod_amount']);

        // A stale delivery snapshot must not make a prepaid order look like
        // cash due from the rider in the settlement dialog.
        Delivery::where('order_id', $order['id'])->update(['cod_amount' => 1120_00]);
        $settlement = $this->api()->getJson("/api/v1/delivery/riders/{$this->rider->id}/settlement")
            ->assertOk()
            ->json('data');
        $this->assertSame(0, (int) collect($settlement)->firstWhere('order_number', $order['order_number'])['amount']);

        // And it can be marked delivered from the paid dialog.
        $this->api()->postJson("/api/v1/delivery/runs/{$paid['delivery']['id']}/deliver", ['collected_amount' => 0])->assertOk();
        $this->assertSame('delivered', Delivery::find($paid['delivery']['id'])->status);
    }

    public function test_rider_cash_received_at_another_drawer_shows_who_owes_whom_at_close(): void
    {
        // DLV-004: Ali (this->user, drawer A) sends a COD order; Ahmed, with
        // his own drawer B, receives the rider's cash.
        $drawerA = RegisterSession::where('cashier_id', $this->user->id)->firstOrFail();
        $order = $this->openDeliveryOrder();
        $this->api()->postJson("/api/v1/orders/{$order['id']}/send-out", ['rider_id' => $this->rider->id])->assertOk();

        $ahmed = User::create([
            'tenant_id' => $this->tenant->id, 'name' => 'Ahmed', 'email' => 'ahmed@delivery.test',
            'password' => 'password', 'is_active' => true,
            'branch_id' => $drawerA->branch_id, 'current_branch_id' => $drawerA->branch_id,
        ]);
        $ahmed->branches()->syncWithoutDetaching([$drawerA->branch_id]);
        app(\App\Services\PermissionService::class)->assignRoles($ahmed, ['admin']);
        $drawerB = RegisterSession::create([
            'tenant_id' => $this->tenant->id, 'branch_id' => $drawerA->branch_id, 'cashier_id' => $ahmed->id,
            'opened_by' => $ahmed->id, 'business_date' => now()->toDateString(),
            'status' => RegisterSession::STATUS_OPEN, 'opening_float' => 0, 'opened_at' => now(),
        ]);

        $this->actingAs($ahmed, 'user')
            ->postJson("/api/v1/delivery/riders/{$this->rider->id}/settle", ['received_amount' => 1150_00])
            ->assertOk();

        $delivery = Delivery::where('order_id', $order['id'])->firstOrFail();
        $this->assertSame($ahmed->id, $delivery->settled_by);
        $this->assertSame($drawerB->id, $delivery->settled_session_id);
        // Settling the rider's cash finishes the order: no Dispatch left to do.
        $this->assertNotNull(Order::findOrFail($order['id'])->handed_over_at);

        // The sale itself still counts in Ali's drawer, as before.
        $sessions = app(\App\Services\RegisterSessionService::class);
        $this->assertSame(1150_00, $sessions->cashSales($drawerA));
        $this->assertSame(0, $sessions->cashSales($drawerB));

        // Ali's close: collect Rs 1,150 from Ahmed.
        $a = $this->api()->getJson("/api/v1/register/sessions/{$drawerA->id}/x-report")->assertOk()->json('data.handovers');
        $this->assertSame(1150_00, $a['collect_total']);
        $this->assertSame('Ahmed', $a['collect'][0]['person']);
        $this->assertSame($drawerB->id, $a['collect'][0]['drawer_id']);
        $this->assertSame($order['order_number'], $a['collect'][0]['order_number']);
        $this->assertSame([], $a['hand_over']);

        // Ahmed's close: hand Rs 1,150 over to Ali (the admin here).
        $b = $this->api()->getJson("/api/v1/register/sessions/{$drawerB->id}/x-report")->assertOk()->json('data.handovers');
        $this->assertSame(1150_00, $b['hand_over_total']);
        $this->assertSame($this->user->name, $b['hand_over'][0]['person']);
        $this->assertSame($drawerA->id, $b['hand_over'][0]['drawer_id']);
        $this->assertSame([], $b['collect']);
    }

    public function test_rider_cash_received_at_the_senders_own_drawer_needs_no_handover(): void
    {
        $drawerA = RegisterSession::where('cashier_id', $this->user->id)->firstOrFail();
        $order = $this->openDeliveryOrder();
        $this->api()->postJson("/api/v1/orders/{$order['id']}/send-out", ['rider_id' => $this->rider->id])->assertOk();
        $this->api()->postJson("/api/v1/delivery/riders/{$this->rider->id}/settle", ['received_amount' => 1150_00])->assertOk();

        $h = $this->api()->getJson("/api/v1/register/sessions/{$drawerA->id}/x-report")->assertOk()->json('data.handovers');
        $this->assertSame([], $h['collect']);
        $this->assertSame([], $h['hand_over']);
    }

    public function test_paid_delivery_cancel_restores_stock_and_records_the_refund(): void
    {
        $inventoryItem = InventoryItem::create([
            'tenant_id' => $this->tenant->id,
            'name' => 'Karahi portion',
            'base_unit_id' => Unit::where('tenant_id', $this->tenant->id)->where('code', 'pc')->value('id'),
            'allow_negative' => false,
            'is_active' => true,
        ]);
        $this->variant->menuItem()->update(['linked_inventory_item_id' => $inventoryItem->id]);
        app(StockMovementService::class)->record($inventoryItem, StockMovement::TYPE_PURCHASE, 1, [
            'branch_id' => Branch::where('tenant_id', $this->tenant->id)->value('id'),
            'unit_cost' => 300_00,
            'post_to_ledger' => false,
        ]);

        $order = $this->openDeliveryOrder();
        $card = \App\Models\PaymentMethod::where('code', 'card')->firstOrFail();

        $this->api()->postJson("/api/v1/orders/{$order['id']}/pay", [
            'payments' => [['payment_method_id' => $card->id, 'amount' => 1150_00]],
            'print' => false,
        ])->assertOk();

        $sent = $this->api()->postJson("/api/v1/orders/{$order['id']}/send-out", [
            'rider_id' => $this->rider->id,
        ])->assertOk()->json('data');
        $paid = Order::findOrFail($order['id']);
        $original = JournalEntry::where('source_type', $paid->getMorphClass())
            ->where('source_id', $paid->getKey())
            ->where('entry_type', JournalEntry::TYPE_SALES)
            ->get();
        $this->assertNotEmpty($original);
        $originalReference = $original->first()->reference;

        $this->api()->postJson("/api/v1/delivery/runs/{$sent['delivery']['id']}/fail", [
            'reason' => 'Customer cancelled after payment',
        ])->assertOk()->assertJsonPath('data.status', Delivery::STATUS_FAILED);

        $this->assertSame(Order::STATUS_VOIDED, $paid->refresh()->status);
        $this->assertSame(Delivery::STATUS_FAILED, Delivery::findOrFail($sent['delivery']['id'])->status);
        $this->assertTrue(JournalEntry::where('reference', $originalReference)->whereNotNull('reversed_at')->exists());

        $reversal = JournalEntry::where('reversal_of', $originalReference)->get();
        $this->assertNotEmpty($reversal);
        $this->assertSame((int) $original->sum('debit'), (int) $reversal->sum('credit'));
        $this->assertSame((int) $original->sum('credit'), (int) $reversal->sum('debit'));

        $sale = StockMovement::where('source_type', Order::class)
            ->where('source_id', $paid->getKey())
            ->where('type', StockMovement::TYPE_SALE)
            ->sole();
        $this->assertSame(-1.0, (float) $sale->quantity_base);
        $this->assertSame(1.0, (float) $inventoryItem->fresh()->on_hand_base);

        $stockReversal = StockMovement::where('source_type', Order::class)
            ->where('source_id', $paid->getKey())
            ->where('type', StockMovement::TYPE_SALE_REVERSAL)
            ->sole();
        $this->assertSame(1.0, (float) $stockReversal->quantity_base);
        $this->assertNull($stockReversal->journal_reference);

        $refund = PaymentRefund::where('order_id', $paid->getKey())->sole();
        $this->assertSame(1150_00, (int) $refund->amount);
        $this->assertSame('card', $refund->paymentMethod->code);

        $this->api()->getJson("/api/v1/orders/{$paid->getKey()}")
            ->assertOk()
            ->assertJsonPath('data.payments.0.refunds.0.amount', 1150_00);

        // A retry cannot create a second stock reversal or refund record.
        $this->api()->postJson("/api/v1/delivery/runs/{$sent['delivery']['id']}/fail", [
            'reason' => 'Duplicate cancellation attempt',
        ])->assertStatus(422);
        $this->assertSame(1, StockMovement::where('source_id', $paid->getKey())->where('type', StockMovement::TYPE_SALE_REVERSAL)->count());
        $this->assertSame(1, PaymentRefund::where('order_id', $paid->getKey())->count());
    }

    public function test_marking_delivered_settles_the_bill_and_books_the_fee_separately(): void
    {
        $order = $this->openDeliveryOrder();
        $sent = $this->api()->postJson("/api/v1/orders/{$order['id']}/send-out", ['rider_id' => $this->rider->id])->json('data');

        $this->api()->postJson("/api/v1/delivery/runs/{$sent['delivery']['id']}/deliver", ['collected_amount' => 1150_00])->assertOk();

        $paid = Order::find($order['id']);
        $this->assertSame(Order::STATUS_COMPLETED, $paid->status);
        $this->assertSame(1150_00, (int) $paid->payments()->sum('amount'));
        $this->assertSame('cod', $paid->payments()->first()->paymentMethod->code);
        $this->assertSame(1150_00, (int) $paid->invoice->total);
        $this->assertSame(150_00, (int) $paid->invoice->delivery_fee);

        // Paid on delivery counts as drawer cash straight away; the run is
        // closed out, the rider is not left "holding" anything to settle.
        $this->assertSame(0, (int) $this->rider->fresh()->float_amount);
        $this->assertNotNull(Delivery::where('order_id', $order['id'])->value('settled_at'));
        $session = RegisterSession::where('cashier_id', $this->user->id)->firstOrFail();
        $this->assertSame(1150_00, app(\App\Services\RegisterSessionService::class)->expectedCash($session));

        // Food to Sales, the ride to Delivery & Service Charges, cash in hand.
        $credit = fn (string $code) => (int) JournalEntry::whereHas('account', fn ($q) => $q->where('code', $code))->sum('credit');
        $debit = fn (string $code) => (int) JournalEntry::whereHas('account', fn ($q) => $q->where('code', $code))->sum('debit');

        $this->assertSame(1000_00, $credit(LedgerService::ACC_SALES));
        $this->assertSame(150_00, $credit(LedgerService::ACC_DELIVERY_INCOME));
        // Booked to the open drawer's petty cash, like counter cash; the close
        // moves the counted drawer — settled rider cash included — to Cash in Hand.
        $this->assertSame(1150_00, $debit(LedgerService::ACC_PETTY_CASH));
        $this->assertSame(0, $debit(LedgerService::ACC_CASH));
    }

    public function test_a_short_cod_collection_is_refused_before_the_run_is_delivered(): void
    {
        $order = $this->openDeliveryOrder();
        $sent = $this->api()->postJson(
            "/api/v1/orders/{$order['id']}/send-out",
            ['rider_id' => $this->rider->id],
        )->json('data');

        $this->api()->postJson(
            "/api/v1/delivery/runs/{$sent['delivery']['id']}/deliver",
            ['collected_amount' => 100_00],
        )->assertStatus(422)
            ->assertJsonFragment([
                'message' => 'Collected cash (10000) must match the COD amount still due (115000).',
            ]);

        $delivery = Delivery::whereKey($sent['delivery']['id'])->firstOrFail();
        $this->assertSame(Delivery::STATUS_OUT, $delivery->status);
        $this->assertNull($delivery->delivered_at);
        $this->assertSame(0, (int) $delivery->collected_amount);
        $this->assertSame(Order::STATUS_OPEN, Order::find($order['id'])->status);
        $this->assertSame(0, (int) Payment::where('order_id', $order['id'])->sum('amount'));
    }

    public function test_a_prepaid_delivery_at_the_till_books_the_fee_too(): void
    {
        $order = $this->openDeliveryOrder();
        $cash = \App\Models\PaymentMethod::where('code', 'cash')->firstOrFail();

        $this->api()->postJson("/api/v1/orders/{$order['id']}/pay", [
            'payments' => [['payment_method_id' => $cash->id, 'amount' => 1150_00, 'tendered' => 1150_00]],
            'print' => false,
        ])->assertOk();

        $credit = fn (string $code) => (int) JournalEntry::whereHas('account', fn ($q) => $q->where('code', $code))->sum('credit');
        $this->assertSame(150_00, $credit(LedgerService::ACC_DELIVERY_INCOME));
        $this->assertSame(1000_00, $credit(LedgerService::ACC_SALES));
        $this->assertSame(0, (int) Delivery::where('order_id', $order['id'])->value('cod_amount'));
    }
}
