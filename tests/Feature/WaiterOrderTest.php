<?php

namespace Tests\Feature;

use App\Models\Branch;
use App\Models\KitchenTicket;
use App\Models\MenuItem;
use App\Models\MenuItemVariant;
use App\Models\Order;
use App\Models\PaymentMethod;
use App\Models\RegisterSession;
use App\Models\Station;
use App\Models\Tenant;
use App\Models\User;
use App\Services\PermissionService;
use App\Services\RegisterSessionService;
use App\Services\TenantProvisioningService;
use App\Support\TenantContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Taking an order and taking the money are two jobs. A waiter with no cash
 * drawer takes the order and sends it to the kitchen; whoever holds a drawer
 * takes the payment, and the cash counts in THEIR drawer.
 */
class WaiterOrderTest extends TestCase
{
    use RefreshDatabase;

    protected Tenant $tenant;

    protected User $waiter;

    protected User $cashier;

    protected RegisterSession $drawer;

    protected MenuItemVariant $burger;

    protected PaymentMethod $cash;

    protected function setUp(): void
    {
        parent::setUp();

        $this->tenant = app(TenantProvisioningService::class)->provision([
            'name' => 'Waiter Restaurant',
            'slug' => 'waiter-test',
            'admin_name' => 'Admin',
            'admin_email' => 'admin@waiter.test',
            'admin_password' => 'password',
        ]);

        app(TenantContext::class)->set($this->tenant->id);
        $branch = Branch::where('tenant_id', $this->tenant->id)->firstOrFail();

        foreach (['waiter', 'cashier'] as $role) {
            $user = User::create([
                'tenant_id' => $this->tenant->id, 'branch_id' => $branch->id,
                'name' => ucfirst($role), 'email' => "{$role}@waiter.test", 'password' => 'password', 'is_active' => true,
            ]);
            app(PermissionService::class)->assignRoles($user, [$role]);
            $this->{$role} = $user;
        }

        // Only the cashier holds a drawer.
        $this->drawer = RegisterSession::create([
            'tenant_id' => $this->tenant->id, 'branch_id' => $branch->id,
            'cashier_id' => $this->cashier->id, 'opened_by' => $this->cashier->id,
            'business_date' => now()->toDateString(), 'status' => RegisterSession::STATUS_OPEN,
            'opening_float' => 0, 'counted_float' => 0, 'opened_at' => now(),
        ]);

        Station::create([
            'tenant_id' => $this->tenant->id, 'branch_id' => $branch->id,
            'name' => 'Kitchen', 'code' => 'KITCHEN', 'is_active' => true, 'is_default' => true,
        ]);
        $item = MenuItem::create(['tenant_id' => $this->tenant->id, 'name' => 'Burger', 'is_active' => true, 'is_available' => true]);
        $this->burger = MenuItemVariant::create([
            'tenant_id' => $this->tenant->id, 'menu_item_id' => $item->id, 'name' => 'Regular',
            'price' => 50000, 'is_default' => true, 'is_active' => true,
        ]);

        $this->cash = PaymentMethod::where('code', 'cash')->first()
            ?? PaymentMethod::create(['tenant_id' => $this->tenant->id, 'name' => 'Cash', 'code' => 'cash', 'is_active' => true]);
    }

    /** The waiter rings up a burger and sends it to the kitchen. */
    protected function waiterOrder(): Order
    {
        $id = $this->actingAs($this->waiter, 'user')
            ->postJson('/api/v1/orders', ['order_type' => 'takeaway'])
            ->assertCreated()
            ->json('data.id');

        $this->actingAs($this->waiter, 'user')
            ->putJson("/api/v1/orders/{$id}", ['items' => [['variant_id' => $this->burger->id, 'quantity' => 1]]])
            ->assertOk();

        $this->actingAs($this->waiter, 'user')->postJson("/api/v1/orders/{$id}/confirm")->assertOk();

        return Order::findOrFail($id);
    }

    protected function pay(User $by, Order $order)
    {
        return $this->actingAs($by, 'user')->postJson("/api/v1/orders/{$order->id}/pay", [
            'payments' => [['payment_method_id' => $this->cash->id, 'amount' => (int) $order->fresh()->total]],
            'print' => false,
        ]);
    }

    public function test_a_waiter_without_a_drawer_takes_an_order_to_the_kitchen(): void
    {
        $order = $this->waiterOrder();

        $this->assertSame(Order::STATUS_OPEN, $order->status);
        $this->assertNull($order->register_session_id);
        $this->assertSame(1, KitchenTicket::where('order_id', $order->id)->count());
    }

    public function test_payment_needs_the_payer_to_hold_an_open_drawer(): void
    {
        $order = $this->waiterOrder();

        // A waiter sends orders but does not take payment (RBAC-006)...
        $this->pay($this->waiter, $order)->assertForbidden();

        // ...and one a restaurant has let take payment still needs a drawer.
        $this->waiter->givePermissionTo('pos.payment.take');
        app(\Spatie\Permission\PermissionRegistrar::class)->forgetCachedPermissions();
        $this->pay($this->waiter->fresh(), $order)
            ->assertStatus(422)
            ->assertJsonPath('message', 'Open a cash drawer to take payment.');

        $this->assertSame(Order::STATUS_OPEN, $order->fresh()->status);
    }

    public function test_a_seated_order_keeps_its_type_and_table_and_can_still_be_paid(): void
    {
        $branch = Branch::where('tenant_id', $this->tenant->id)->firstOrFail();
        $floor = \App\Models\Floor::create(['tenant_id' => $this->tenant->id, 'branch_id' => $branch->id, 'name' => 'Ground', 'sort_order' => 1, 'is_active' => true]);
        \App\Models\DiningTable::create([
            'tenant_id' => $this->tenant->id, 'branch_id' => $branch->id, 'floor_id' => $floor->id,
            'number' => 'T3', 'seats' => 4, 'status' => 'free', 'is_active' => true,
        ]);

        // The waiter seats table T3 and sends the order to the kitchen.
        $id = $this->actingAs($this->waiter, 'user')
            ->postJson('/api/v1/orders', ['order_type' => 'dine_in', 'table_label' => 'T3'])
            ->assertCreated()->json('data.id');
        $this->actingAs($this->waiter, 'user')
            ->putJson("/api/v1/orders/{$id}", ['items' => [['variant_id' => $this->burger->id, 'quantity' => 1]]])->assertOk();
        $this->actingAs($this->waiter, 'user')->postJson("/api/v1/orders/{$id}/confirm")->assertOk();

        // The cashier opens it to take payment and taps Takeaway by mistake.
        $this->actingAs($this->cashier, 'user')
            ->putJson("/api/v1/orders/{$id}", ['order_type' => 'takeaway', 'table_label' => null])
            ->assertStatus(422);

        $order = Order::findOrFail($id);
        $this->assertSame(Order::TYPE_DINE_IN, $order->order_type);
        $this->assertSame('T3', $order->table_label);

        // Re-sending what the order already is (every cart save does) is fine,
        // and the bill still pays.
        $this->actingAs($this->cashier, 'user')
            ->putJson("/api/v1/orders/{$id}", ['order_type' => 'dine_in', 'table_label' => 'T3'])->assertOk();
        $this->pay($this->cashier, $order)->assertOk();
    }

    public function test_an_order_already_switched_away_from_its_table_can_be_put_back_and_paid(): void
    {
        $branch = Branch::where('tenant_id', $this->tenant->id)->firstOrFail();
        $floor = \App\Models\Floor::create(['tenant_id' => $this->tenant->id, 'branch_id' => $branch->id, 'name' => 'Ground', 'sort_order' => 1, 'is_active' => true]);
        \App\Models\DiningTable::create([
            'tenant_id' => $this->tenant->id, 'branch_id' => $branch->id, 'floor_id' => $floor->id,
            'number' => 'T3', 'seats' => 4, 'status' => 'free', 'is_active' => true,
        ]);

        $id = $this->actingAs($this->waiter, 'user')
            ->postJson('/api/v1/orders', ['order_type' => 'dine_in', 'table_label' => 'T3'])
            ->assertCreated()->json('data.id');
        $this->actingAs($this->waiter, 'user')
            ->putJson("/api/v1/orders/{$id}", ['items' => [['variant_id' => $this->burger->id, 'quantity' => 1]]])->assertOk();

        // What the stuck order on staging looks like: switched to takeaway,
        // label gone, but still tied to the table's visit.
        Order::whereKey($id)->update(['order_type' => Order::TYPE_TAKEAWAY, 'table_label' => null]);

        // The till still knows the table...
        $this->actingAs($this->cashier, 'user')->getJson("/api/v1/orders/{$id}")
            ->assertOk()->assertJsonPath('data.table_number', 'T3');

        // ...puts it back, and the bill pays.
        $this->actingAs($this->cashier, 'user')
            ->putJson("/api/v1/orders/{$id}", ['order_type' => 'dine_in', 'table_label' => 'T3'])->assertOk();
        $this->assertSame(Order::TYPE_DINE_IN, Order::findOrFail($id)->order_type);
        $this->pay($this->cashier, Order::findOrFail($id))->assertOk();
    }

    public function test_a_cashier_with_a_drawer_sees_the_waiters_order_waiting_for_payment(): void
    {
        $order = $this->waiterOrder();

        $ids = collect($this->actingAs($this->cashier, 'user')->getJson('/api/v1/orders?status=open')->assertOk()->json('data'))
            ->pluck('id')->all();

        $this->assertContains($order->id, $ids);
    }

    public function test_the_cash_lands_in_the_drawer_of_whoever_takes_the_payment(): void
    {
        $order = $this->waiterOrder();

        $this->pay($this->cashier, $order)->assertOk();

        $this->assertSame($this->drawer->id, (int) $order->fresh()->register_session_id);
        $this->assertSame(50000, app(RegisterSessionService::class)->expectedCash($this->drawer->fresh()));
    }
}
