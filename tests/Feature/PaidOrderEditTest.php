<?php

namespace Tests\Feature;

use App\Models\Branch;
use App\Models\DeliveryZone;
use App\Models\MenuItem;
use App\Models\MenuItemVariant;
use App\Models\Order;
use App\Models\PaymentMethod;
use App\Models\RegisterSession;
use App\Models\Tenant;
use App\Models\User;
use App\Services\TenantProvisioningService;
use App\Support\TenantContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Once a bill is paid its figures are on the invoice, the payments and the
 * journal, so the order can no longer be changed through the till's update
 * endpoint — and nothing may re-price it behind the scenes.
 */
class PaidOrderEditTest extends TestCase
{
    use RefreshDatabase;

    protected User $user;

    protected Order $order;

    protected int $zoneId;

    protected function setUp(): void
    {
        parent::setUp();

        $tenant = app(TenantProvisioningService::class)->provision([
            'name' => 'Paid Order Restaurant',
            'slug' => 'paid-order',
            'admin_name' => 'Admin',
            'admin_email' => 'admin@paid-order.test',
            'admin_password' => 'password',
        ]);

        app(TenantContext::class)->set($tenant->id);

        $this->user = User::where('tenant_id', $tenant->id)->firstOrFail();
        $branch = Branch::where('tenant_id', $tenant->id)->firstOrFail();

        RegisterSession::create([
            'tenant_id' => $tenant->id, 'branch_id' => $branch->id,
            'cashier_id' => $this->user->id, 'opened_by' => $this->user->id,
            'business_date' => now()->toDateString(), 'status' => RegisterSession::STATUS_OPEN,
            'opening_float' => 0, 'opened_at' => now(),
        ]);

        $this->zoneId = DeliveryZone::create([
            'tenant_id' => $tenant->id, 'name' => 'City', 'code' => 'CITY',
            'delivery_fee' => 30000, 'is_active' => true,
        ])->id;

        $cash = PaymentMethod::where('code', 'cash')->first()
            ?? PaymentMethod::create(['tenant_id' => $tenant->id, 'name' => 'Cash', 'code' => 'cash', 'is_active' => true]);

        $item = MenuItem::create(['tenant_id' => $tenant->id, 'name' => 'Burger', 'is_active' => true, 'is_available' => true]);
        $variant = MenuItemVariant::create([
            'tenant_id' => $tenant->id, 'menu_item_id' => $item->id, 'name' => 'Regular',
            'price' => 100000, 'is_default' => true, 'is_active' => true,
        ]);

        $id = $this->api('POST', '/api/v1/orders', ['order_type' => 'takeaway', 'customer_name' => 'Walk-in'])->json('data.id');
        $this->api('PUT', "/api/v1/orders/{$id}", ['items' => [['variant_id' => $variant->id, 'quantity' => 1]]])->assertOk();
        $this->api('POST', "/api/v1/orders/{$id}/pay", [
            'payments' => [['payment_method_id' => $cash->id, 'amount' => 100000]],
            'print' => false,
        ])->assertOk();

        $this->order = Order::findOrFail($id);
    }

    protected function api(string $method, string $uri, array $data = [])
    {
        return $this->actingAs($this->user, 'user')->json($method, $uri, $data);
    }

    public function test_a_paid_order_cannot_be_renamed_or_annotated(): void
    {
        $this->api('PUT', "/api/v1/orders/{$this->order->id}", ['customer_name' => 'Changed', 'notes' => 'tampered'])
            ->assertStatus(422);

        $order = $this->order->fresh();
        $this->assertSame('Walk-in', $order->customer_name);
        $this->assertNull($order->notes);
    }

    public function test_turning_a_paid_order_into_a_delivery_does_not_reprice_it(): void
    {
        $this->api('PUT', "/api/v1/orders/{$this->order->id}", ['order_type' => 'delivery', 'delivery_zone_id' => $this->zoneId])
            ->assertStatus(422);

        $order = $this->order->fresh();
        $this->assertSame(Order::TYPE_TAKEAWAY, $order->order_type);
        $this->assertSame(100000, (int) $order->total);
        $this->assertSame(0, (int) $order->delivery_fee);
    }

    public function test_the_lines_of_a_paid_order_cannot_change(): void
    {
        $this->api('PUT', "/api/v1/orders/{$this->order->id}", ['items' => []])->assertStatus(422);

        $this->assertSame(1, $this->order->fresh()->activeItems()->count());
    }

    public function test_resending_unchanged_fields_is_harmless(): void
    {
        $this->api('PUT', "/api/v1/orders/{$this->order->id}", ['order_type' => 'takeaway', 'customer_name' => 'Walk-in'])
            ->assertOk()
            ->assertJsonPath('data.total', 100000);
    }
}
