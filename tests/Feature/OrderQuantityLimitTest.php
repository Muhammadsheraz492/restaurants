<?php

namespace Tests\Feature;

use App\Models\Branch;
use App\Models\MenuItem;
use App\Models\MenuItemVariant;
use App\Models\Order;
use App\Models\RegisterSession;
use App\Models\User;
use App\Services\TenantProvisioningService;
use App\Support\TenantContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class OrderQuantityLimitTest extends TestCase
{
    use RefreshDatabase;

    protected User $user;

    protected MenuItemVariant $variant;

    protected Order $order;

    protected function setUp(): void
    {
        parent::setUp();

        $tenant = app(TenantProvisioningService::class)->provision([
            'name' => 'Quantity Limit Restaurant',
            'slug' => 'quantity-limit',
            'admin_name' => 'Admin',
            'admin_email' => 'admin@quantity-limit.test',
            'admin_password' => 'password',
        ]);

        app(TenantContext::class)->set($tenant->id);

        $this->user = User::where('tenant_id', $tenant->id)->firstOrFail();
        $branch = Branch::where('tenant_id', $tenant->id)->firstOrFail();

        RegisterSession::create([
            'tenant_id' => $tenant->id,
            'branch_id' => $branch->id,
            'cashier_id' => $this->user->id,
            'opened_by' => $this->user->id,
            'business_date' => now()->toDateString(),
            'status' => RegisterSession::STATUS_OPEN,
            'opening_float' => 0,
            'opened_at' => now(),
        ]);

        $item = MenuItem::create([
            'tenant_id' => $tenant->id,
            'name' => 'Burger',
            'is_active' => true,
            'is_available' => true,
        ]);
        $this->variant = MenuItemVariant::create([
            'tenant_id' => $tenant->id,
            'menu_item_id' => $item->id,
            'name' => 'Regular',
            'price' => 100000,
            'is_default' => true,
            'is_active' => true,
        ]);

        $id = $this->api()->postJson('/api/v1/orders', ['order_type' => 'takeaway'])
            ->assertCreated()
            ->json('data.id');
        $this->order = Order::findOrFail($id);
    }

    protected function api()
    {
        return $this->actingAs($this->user, 'user');
    }

    public function test_line_quantity_must_be_between_one_and_999(): void
    {
        foreach ([0, -1, 1000] as $quantity) {
            $this->api()->putJson("/api/v1/orders/{$this->order->id}", [
                'items' => [['variant_id' => $this->variant->id, 'quantity' => $quantity]],
            ])->assertStatus(422);
        }

        $this->api()->putJson("/api/v1/orders/{$this->order->id}", [
            'items' => [['variant_id' => $this->variant->id, 'quantity' => 999]],
        ])->assertOk();

        $this->assertSame(999, (int) $this->order->fresh()->activeItems()->sole()->quantity);
    }
}
