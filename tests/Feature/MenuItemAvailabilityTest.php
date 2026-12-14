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

class MenuItemAvailabilityTest extends TestCase
{
    use RefreshDatabase;

    protected User $user;

    protected Order $order;

    protected MenuItem $item;

    protected MenuItemVariant $variant;

    protected function setUp(): void
    {
        parent::setUp();

        $tenant = app(TenantProvisioningService::class)->provision([
            'name' => 'Menu Availability Restaurant',
            'slug' => 'menu-availability',
            'admin_name' => 'Admin',
            'admin_email' => 'admin@menu-availability.test',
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

        $this->item = MenuItem::create([
            'tenant_id' => $tenant->id,
            'name' => 'Burger',
            'is_active' => true,
            'is_available' => true,
        ]);
        $this->variant = MenuItemVariant::create([
            'tenant_id' => $tenant->id,
            'menu_item_id' => $this->item->id,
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

    public function test_inactive_or_unavailable_items_cannot_be_added_to_an_order(): void
    {
        foreach ([
            ['is_active' => true, 'is_available' => false, 'variant_active' => true],
            ['is_active' => false, 'is_available' => true, 'variant_active' => true],
            ['is_active' => true, 'is_available' => true, 'variant_active' => false],
        ] as $state) {
            $this->item->update([
                'is_active' => $state['is_active'],
                'is_available' => $state['is_available'],
            ]);
            $this->variant->update(['is_active' => $state['variant_active']]);

            $this->api()->putJson("/api/v1/orders/{$this->order->id}", [
                'items' => [['variant_id' => $this->variant->id, 'quantity' => 1]],
            ])->assertStatus(422)
                ->assertJsonPath('errors.variant_id.0', 'This item is not available.');

            $this->assertSame(0, $this->order->fresh()->activeItems()->count());
        }

        $this->item->update(['is_active' => true, 'is_available' => true]);
        $this->variant->update(['is_active' => true]);

        $this->api()->putJson("/api/v1/orders/{$this->order->id}", [
            'items' => [['variant_id' => $this->variant->id, 'quantity' => 1]],
        ])->assertOk();

        $this->assertSame(1, $this->order->fresh()->activeItems()->count());
    }
}
