<?php

namespace Tests\Feature;

use App\Models\Branch;
use App\Models\Order;
use App\Models\Rider;
use App\Models\Tenant;
use App\Models\User;
use App\Services\DeliveryService;
use App\Services\TenantProvisioningService;
use App\Support\TenantContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * A paid takeaway, dine-in or delivery stays on the till's live list until it
 * is dispatched.
 */
class OrderDispatchTest extends TestCase
{
    use RefreshDatabase;

    protected Tenant $tenant;
    protected User $user;
    protected Branch $branch;

    protected function setUp(): void
    {
        parent::setUp();

        $this->tenant = app(TenantProvisioningService::class)->provision([
            'name' => 'Takeaway Restaurant',
            'slug' => 'takeaway-dispatch-test',
            'admin_name' => 'Admin',
            'admin_email' => 'admin@takeaway-dispatch.test',
            'admin_password' => 'password',
        ]);

        app(TenantContext::class)->set($this->tenant->id);
        $this->user = User::where('tenant_id', $this->tenant->id)->firstOrFail();
        $this->branch = Branch::where('tenant_id', $this->tenant->id)->firstOrFail();

        $this->actingAs($this->user, 'user');
    }

    protected function order(int $number, array $attributes = []): Order
    {
        return Order::create(array_merge([
            'tenant_id' => $this->tenant->id,
            'branch_id' => $this->branch->id,
            'order_number' => $number,
            'order_type' => Order::TYPE_TAKEAWAY,
            'status' => Order::STATUS_COMPLETED,
            'completed_at' => now(),
            'cashier_id' => $this->user->id,
            'subtotal' => 10000,
            'total' => 10000,
        ], $attributes));
    }

    public function test_paid_orders_stay_live_until_they_are_dispatched(): void
    {
        $takeaway = $this->order(1);
        $dineIn = $this->order(2, ['order_type' => Order::TYPE_DINE_IN]);
        $delivery = $this->order(3, ['order_type' => Order::TYPE_DELIVERY]);
        $this->order(4, ['handed_over_at' => now()]);
        $this->order(5, ['order_type' => Order::TYPE_SELF_ORDER]);
        $this->order(6, ['status' => Order::STATUS_OPEN, 'completed_at' => null]);

        $ids = collect($this->getJson('/api/v1/orders?awaiting_dispatch=1')->assertOk()->json('data'))->pluck('id');
        $this->assertEqualsCanonicalizing([$takeaway->id, $dineIn->id, $delivery->id], $ids->all());

        foreach ([$takeaway, $dineIn, $delivery] as $order) {
            $this->postJson("/api/v1/orders/{$order->id}/hand-over")->assertOk();
            $this->assertNotNull($order->fresh()->handed_over_at);
        }

        $this->getJson('/api/v1/orders?awaiting_dispatch=1')->assertOk()->assertJsonCount(0, 'data');
    }

    public function test_an_unpaid_takeaway_or_self_order_cannot_be_dispatched(): void
    {
        $unpaid = $this->order(1, ['status' => Order::STATUS_OPEN, 'completed_at' => null]);
        $selfOrder = $this->order(2, ['order_type' => Order::TYPE_SELF_ORDER]);

        $this->postJson("/api/v1/orders/{$unpaid->id}/hand-over")->assertStatus(422);
        $this->postJson("/api/v1/orders/{$selfOrder->id}/hand-over")->assertStatus(422);
    }

    public function test_a_dine_in_or_cod_delivery_can_be_dispatched_before_payment_once_sent_to_the_kitchen(): void
    {
        $unpaid = ['status' => Order::STATUS_OPEN, 'completed_at' => null];
        $dineIn = $this->order(1, $unpaid + ['order_type' => Order::TYPE_DINE_IN, 'confirmed_at' => now()]);
        $cod = $this->order(2, $unpaid + ['order_type' => Order::TYPE_DELIVERY, 'confirmed_at' => now()]);
        $notFired = $this->order(3, $unpaid + ['order_type' => Order::TYPE_DINE_IN]);
        $takeaway = $this->order(4, $unpaid + ['confirmed_at' => now()]);

        $this->postJson("/api/v1/orders/{$dineIn->id}/hand-over")->assertOk();
        $this->postJson("/api/v1/orders/{$cod->id}/hand-over")->assertOk();
        $this->postJson("/api/v1/orders/{$notFired->id}/hand-over")->assertStatus(422);
        $this->postJson("/api/v1/orders/{$takeaway->id}/hand-over")->assertStatus(422);

        // Paid later, it is already dispatched and does not come back.
        $dineIn->forceFill(['status' => Order::STATUS_COMPLETED, 'completed_at' => now()])->save();
        $this->getJson('/api/v1/orders?awaiting_dispatch=1')->assertOk()->assertJsonCount(0, 'data');
    }

    public function test_a_cod_order_out_with_a_rider_is_still_dispatched_by_hand(): void
    {
        $order = $this->order(1, [
            'order_type' => Order::TYPE_DELIVERY,
            'status' => Order::STATUS_OPEN,
            'completed_at' => null,
            'confirmed_at' => now(),
        ]);
        $rider = Rider::create(['tenant_id' => $this->tenant->id, 'name' => 'Bilal', 'phone' => '03009999999', 'is_active' => true, 'float_amount' => 0]);

        $deliveries = app(DeliveryService::class);
        $deliveries->dispatch($deliveries->assign($deliveries->createFor($order), $rider));
        $this->assertNull($order->fresh()->handed_over_at);

        $this->postJson("/api/v1/orders/{$order->id}/hand-over")->assertOk();
        $this->assertNotNull($order->fresh()->handed_over_at);
    }
}
