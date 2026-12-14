<?php

namespace Tests\Feature;

use App\Models\Branch;
use App\Models\Order;
use App\Models\RegisterSession;
use App\Models\Tenant;
use App\Models\User;
use App\Services\PermissionService;
use App\Services\TenantProvisioningService;
use App\Support\TenantContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class OrderOwnershipTest extends TestCase
{
    use RefreshDatabase;

    protected Tenant $tenant;

    protected User $admin;

    protected User $cashier;

    protected User $otherCashier;

    protected Order $order;

    protected function setUp(): void
    {
        parent::setUp();

        $this->tenant = app(TenantProvisioningService::class)->provision([
            'name' => 'Order Ownership Restaurant',
            'slug' => 'order-ownership',
            'admin_name' => 'Admin',
            'admin_email' => 'admin@order-ownership.test',
            'admin_password' => 'password',
        ]);

        app(TenantContext::class)->set($this->tenant->id);

        $this->admin = User::where('tenant_id', $this->tenant->id)->firstOrFail();
        $branch = Branch::where('tenant_id', $this->tenant->id)->firstOrFail();

        $this->cashier = $this->makeCashier($branch, 'cashier@order-ownership.test', 'Cashier');
        $this->otherCashier = $this->makeCashier($branch, 'other@order-ownership.test', 'Other cashier');

        foreach ([$this->cashier, $this->otherCashier] as $cashier) {
            RegisterSession::create([
                'tenant_id' => $this->tenant->id,
                'branch_id' => $branch->id,
                'cashier_id' => $cashier->id,
                'opened_by' => $this->admin->id,
                'business_date' => now()->toDateString(),
                'status' => RegisterSession::STATUS_OPEN,
                'opening_float' => 0,
                'opened_at' => now(),
            ]);
        }

        $id = $this->actingAs($this->cashier, 'user')
            ->postJson('/api/v1/orders', ['order_type' => 'takeaway'])
            ->assertCreated()
            ->json('data.id');

        $this->order = Order::findOrFail($id);
    }

    protected function makeCashier(Branch $branch, string $email, string $name): User
    {
        $cashier = User::create([
            'tenant_id' => $this->tenant->id,
            'branch_id' => $branch->id,
            'name' => $name,
            'email' => $email,
            'password' => 'password',
            'is_active' => true,
        ]);

        app(PermissionService::class)->assignRoles($cashier, ['cashier']);

        return $cashier;
    }

    public function test_a_cashier_cannot_open_edit_or_pay_another_cashiers_order(): void
    {
        $this->actingAs($this->otherCashier, 'user')
            ->getJson("/api/v1/orders/{$this->order->id}")
            ->assertForbidden();

        $this->actingAs($this->otherCashier, 'user')
            ->putJson("/api/v1/orders/{$this->order->id}", ['notes' => 'tampered'])
            ->assertForbidden();

        $this->actingAs($this->otherCashier, 'user')
            ->postJson("/api/v1/orders/{$this->order->id}/pay", ['payments' => []])
            ->assertForbidden();
    }

    public function test_the_order_owner_and_manager_can_access_the_order(): void
    {
        $this->actingAs($this->cashier, 'user')
            ->getJson("/api/v1/orders/{$this->order->id}")
            ->assertOk();

        $this->actingAs($this->admin, 'user')
            ->getJson("/api/v1/orders/{$this->order->id}")
            ->assertOk();
    }
}
