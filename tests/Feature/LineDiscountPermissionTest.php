<?php

namespace Tests\Feature;

use App\Models\Branch;
use App\Models\MenuItem;
use App\Models\MenuItemVariant;
use App\Models\Order;
use App\Models\RegisterSession;
use App\Models\Tenant;
use App\Models\User;
use App\Services\PermissionService;
use App\Services\TenantProvisioningService;
use App\Support\TenantContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * A discount on one line needs the same permission as a discount on the
 * bill. The till hides the discount field from anyone without it; the server
 * refuses it too, so it can't be sent past the till.
 */
class LineDiscountPermissionTest extends TestCase
{
    use RefreshDatabase;

    protected Tenant $tenant;

    protected User $admin;

    protected User $cashier;

    protected MenuItemVariant $variant;

    protected Order $order;

    protected function setUp(): void
    {
        parent::setUp();

        $this->tenant = app(TenantProvisioningService::class)->provision([
            'name' => 'Line Discount Restaurant',
            'slug' => 'line-discount',
            'admin_name' => 'Admin',
            'admin_email' => 'admin@line-discount.test',
            'admin_password' => 'password',
        ]);

        app(TenantContext::class)->set($this->tenant->id);

        $this->admin = User::where('tenant_id', $this->tenant->id)->firstOrFail();
        $branch = Branch::where('tenant_id', $this->tenant->id)->firstOrFail();

        $this->cashier = User::create([
            'tenant_id' => $this->tenant->id, 'branch_id' => $branch->id,
            'name' => 'Cashier', 'email' => 'cashier@line-discount.test', 'password' => 'password', 'is_active' => true,
        ]);
        app(PermissionService::class)->assignRoles($this->cashier, ['cashier']);

        RegisterSession::create([
            'tenant_id' => $this->tenant->id, 'branch_id' => $branch->id,
            'cashier_id' => $this->cashier->id, 'opened_by' => $this->admin->id,
            'business_date' => now()->toDateString(), 'status' => RegisterSession::STATUS_OPEN,
            'opening_float' => 0, 'opened_at' => now(),
        ]);

        $item = MenuItem::create(['tenant_id' => $this->tenant->id, 'name' => 'Burger', 'is_active' => true, 'is_available' => true]);
        $this->variant = MenuItemVariant::create([
            'tenant_id' => $this->tenant->id, 'menu_item_id' => $item->id, 'name' => 'Regular',
            'price' => 100000, 'is_default' => true, 'is_active' => true,
        ]);

        $id = $this->actingAs($this->cashier, 'user')
            ->postJson('/api/v1/orders', ['order_type' => 'takeaway'])
            ->assertCreated()
            ->json('data.id');

        $this->order = Order::findOrFail($id);
    }

    protected function sync(User $user, int $lineDiscount)
    {
        return $this->actingAs($user, 'user')->putJson("/api/v1/orders/{$this->order->id}", [
            'items' => [['variant_id' => $this->variant->id, 'quantity' => 1, 'line_discount' => $lineDiscount]],
        ]);
    }

    public function test_a_cashier_without_the_discount_permission_cannot_discount_a_line(): void
    {
        $this->assertFalse($this->cashier->can('pos.register.discount'), 'precondition: cashiers have no discount permission');

        $this->sync($this->cashier, 100000)->assertForbidden();

        // Refused outright: nothing on the order changed.
        $this->assertSame(0, $this->order->fresh()->items()->count());
    }

    public function test_a_cashier_can_still_ring_up_lines_without_a_discount(): void
    {
        $this->sync($this->cashier, 0)->assertOk()->assertJsonPath('data.total', 100000);
    }

    public function test_someone_with_the_permission_can_discount_a_line_but_not_below_zero(): void
    {
        $this->sync($this->admin, 10000)->assertOk()->assertJsonPath('data.total', 90000);

        $this->sync($this->admin, 100001)
            ->assertStatus(422)
            ->assertJsonPath('errors.items.0', 'The discount on Burger is more than the line is worth.');
    }
}
