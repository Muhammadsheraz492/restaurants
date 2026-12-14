<?php

namespace Tests\Feature;

use App\Models\Branch;
use App\Models\MenuItem;
use App\Models\MenuItemVariant;
use App\Models\Modifier;
use App\Models\ModifierGroup;
use App\Models\Order;
use App\Models\RegisterSession;
use App\Models\Tenant;
use App\Models\User;
use App\Services\TenantProvisioningService;
use App\Support\TenantContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * An add-on belongs to each dish on the line: two burgers with cheese are two
 * cheeses, billed twice — exactly what the kitchen ticket tells the cook.
 * A modifier's quantity is per dish ("double cheese" = 2 on every burger).
 */
class OrderModifierPricingTest extends TestCase
{
    use RefreshDatabase;

    protected User $user;

    protected MenuItemVariant $burger;

    protected Modifier $cheese;

    protected function setUp(): void
    {
        parent::setUp();

        $tenant = app(TenantProvisioningService::class)->provision([
            'name' => 'Modifier Test Restaurant',
            'slug' => 'modifier-test',
            'admin_name' => 'Admin',
            'admin_email' => 'admin@modifier.test',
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

        $item = MenuItem::create(['tenant_id' => $tenant->id, 'name' => 'Beef Burger', 'is_active' => true, 'is_available' => true]);
        $this->burger = MenuItemVariant::create([
            'tenant_id' => $tenant->id, 'menu_item_id' => $item->id, 'name' => 'Regular',
            'price' => 65000, 'is_default' => true, 'is_active' => true,
        ]);

        $group = ModifierGroup::create(['tenant_id' => $tenant->id, 'name' => 'Extras', 'selection_type' => 'multiple', 'is_active' => true]);
        $item->modifierGroups()->attach($group->id, ['tenant_id' => $tenant->id]);
        $this->cheese = Modifier::create([
            'tenant_id' => $tenant->id, 'modifier_group_id' => $group->id,
            'name' => 'Cheese', 'price_delta' => 5000, 'is_active' => true,
        ]);
    }

    protected function orderWith(int $quantity, int $cheesePerBurger): Order
    {
        $id = $this->actingAs($this->user, 'user')
            ->postJson('/api/v1/orders', ['order_type' => 'takeaway'])
            ->assertCreated()
            ->json('data.id');

        $this->actingAs($this->user, 'user')->putJson("/api/v1/orders/{$id}", ['items' => [[
            'variant_id' => $this->burger->id,
            'quantity' => $quantity,
            'modifiers' => [['modifier_id' => $this->cheese->id, 'quantity' => $cheesePerBurger]],
        ]]])->assertOk();

        return Order::with('items.modifiers')->findOrFail($id);
    }

    public function test_an_add_on_is_charged_once_per_dish(): void
    {
        // (650 + 50) x 2 = Rs 1,400, not 650 x 2 + 50 = Rs 1,350.
        $order = $this->orderWith(2, 1);

        $this->assertSame(140000, (int) $order->items->sole()->line_total);
        $this->assertSame(140000, (int) $order->subtotal);
    }

    public function test_a_double_add_on_is_charged_twice_per_dish(): void
    {
        // Double cheese on each of 3 burgers: (650 + 2 x 50) x 3 = Rs 2,250.
        $order = $this->orderWith(3, 2);

        $this->assertSame(225000, (int) $order->items->sole()->line_total);
    }

    public function test_changing_the_dish_quantity_scales_the_add_ons(): void
    {
        // The till re-sends the line with the stored per-dish modifier
        // quantity when the cashier presses + on the cart line.
        $order = $this->orderWith(1, 1);
        $this->assertSame(70000, (int) $order->items->sole()->line_total);

        $this->actingAs($this->user, 'user')->putJson("/api/v1/orders/{$order->id}", ['items' => [[
            'variant_id' => $this->burger->id,
            'quantity' => 2,
            'modifiers' => [['modifier_id' => $this->cheese->id, 'quantity' => $order->items->sole()->modifiers->sole()->quantity]],
        ]]])->assertOk();

        $this->assertSame(140000, (int) $order->fresh('items')->items->sole()->line_total);
    }
}
