<?php

namespace Tests\Feature;

use App\Models\Branch;
use App\Models\Expense;
use App\Models\ExpenseCategory;
use App\Models\MenuItem;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\Tenant;
use App\Models\User;
use App\Services\TenantProvisioningService;
use App\Support\TenantContext;
use Carbon\Carbon;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * The landing screen's chart series: the two-week daily line, today's
 * channel split, and the month's revenue against paid expenses.
 */
class DashboardTest extends TestCase
{
    use RefreshDatabase;

    protected Tenant $tenant;

    protected User $user;

    protected Branch $branch;

    protected function setUp(): void
    {
        parent::setUp();

        $this->tenant = app(TenantProvisioningService::class)->provision([
            'name' => 'Dashboard Test Restaurant',
            'slug' => 'dashboard-test',
            'admin_name' => 'Admin',
            'admin_email' => 'admin@dashboard.test',
            'admin_password' => 'password',
        ]);

        app(TenantContext::class)->set($this->tenant->id);

        $this->user = User::where('tenant_id', $this->tenant->id)->firstOrFail();
        $this->branch = Branch::where('tenant_id', $this->tenant->id)->firstOrFail();
    }

    protected function order(string $type, int $total, string $status = Order::STATUS_COMPLETED): Order
    {
        $completedAt = now();

        return Order::create([
            'tenant_id' => $this->tenant->id,
            'branch_id' => $this->branch->id,
            'order_number' => Order::count() + 1,
            'order_type' => $type,
            'status' => $status,
            'cashier_id' => $this->user->id,
            'subtotal' => $total,
            'total' => $total,
            'completed_at' => $status === Order::STATUS_COMPLETED ? $completedAt : null,
        ]);
    }

    protected function userWithRole(string $role): User
    {
        $user = User::create([
            'tenant_id' => $this->tenant->id, 'branch_id' => $this->branch->id,
            'name' => ucfirst($role), 'email' => "{$role}@dashboard.test", 'password' => 'password', 'is_active' => true,
        ]);
        app(\App\Services\PermissionService::class)->assignRoles($user, [$role]);

        return $user;
    }

    public function test_a_role_that_does_not_sell_gets_no_sales_widgets(): void
    {
        // A storekeeper has no POS rights: sales figures would always be zero.
        $data = $this->actingAs($this->userWithRole('storekeeper'), 'user')
            ->getJson('/api/v1/dashboard')->assertOk()->json('data');

        foreach (['sales', 'daily', 'hourly', 'mix', 'month', 'top_items', 'recent_orders'] as $section) {
            $this->assertArrayNotHasKey($section, $data, "storekeeper should not get '{$section}'");
        }

        // Roles that sell or oversee sales still get them.
        foreach (['cashier', 'manager'] as $role) {
            $this->actingAs($this->userWithRole($role), 'user')
                ->getJson('/api/v1/dashboard')->assertOk()->assertJsonStructure(['data' => ['sales', 'daily']]);
        }
    }

    public function test_dashboard_carries_daily_mix_and_month_series(): void
    {
        $this->order('dine_in', 50_000);
        $this->order('takeaway', 20_000);
        $this->order('takeaway', 10_000);
        $this->order('delivery', 5_000, Order::STATUS_VOIDED);

        $category = ExpenseCategory::create([
            'tenant_id' => $this->tenant->id,
            'name' => 'Rent',
            'code' => 'RENT',
            'bucket' => 'rent',
            'is_active' => true,
        ]);
        Expense::create([
            'tenant_id' => $this->tenant->id,
            'branch_id' => $this->branch->id,
            'expense_category_id' => $category->id,
            'number' => 'EXP-0001',
            'business_date' => now()->toDateString(),
            'amount' => 30_000,
            'payment_method' => 'cash',
        ]);
        // Unpaid: recorded, but no money has moved — must not count.
        Expense::create([
            'tenant_id' => $this->tenant->id,
            'branch_id' => $this->branch->id,
            'expense_category_id' => $category->id,
            'number' => 'EXP-0002',
            'business_date' => now()->toDateString(),
            'amount' => 99_000,
            'payment_method' => Expense::METHOD_CREDIT,
        ]);

        $data = $this->actingAs($this->user, 'user')
            ->getJson('/api/v1/dashboard')
            ->assertOk()
            ->json('data');

        $this->assertCount(14, $data['daily']['points']);
        $this->assertSame(80_000, $data['daily']['net']);
        $this->assertSame(3, $data['daily']['orders']);
        $this->assertSame(80_000, end($data['daily']['points'])['net']);

        $this->assertSame(
            [['type' => 'dine_in', 'net' => 50_000, 'orders' => 1], ['type' => 'takeaway', 'net' => 30_000, 'orders' => 2]],
            $data['mix'],
        );

        $this->assertSame(['revenue' => 80_000, 'expenses' => 30_000, 'profit' => 50_000], $data['month']);
        $this->assertSame(80_000, $data['sales']['month_net']);
        $this->assertSame(3, $data['sales']['month_orders']);
        // DSH-002: the redesign shows no riders or kitchen cards, so the API
        // no longer sends sections nothing reads.
        $this->assertArrayNotHasKey('delivery', $data);
        $this->assertArrayNotHasKey('kitchen', $data);
    }

    public function test_top_items_headline_counts_all_units_and_orders_ties_deterministically(): void
    {
        foreach ([9, 7, 5, 5, 4, 3, 2] as $index => $quantity) {
            $item = MenuItem::create([
                'tenant_id' => $this->tenant->id,
                'name' => 'Dashboard dish ' . ($index + 1),
                'is_active' => true,
                'is_available' => true,
            ]);
            $order = $this->order(Order::TYPE_TAKEAWAY, $quantity * 100);
            OrderItem::create([
                'tenant_id' => $this->tenant->id,
                'order_id' => $order->id,
                'menu_item_id' => $item->id,
                'name' => $item->name,
                'quantity' => $quantity,
                'unit_price' => 100,
                'line_total' => $quantity * 100,
            ]);
        }

        $data = $this->actingAs($this->user, 'user')
            ->getJson('/api/v1/dashboard')
            ->assertOk()
            ->json('data');

        $this->assertSame(35, $data['top_items_total_sold']);
        $this->assertSame(
            ['Dashboard dish 1', 'Dashboard dish 2', 'Dashboard dish 3'],
            array_column($data['top_items'], 'name'),
        );
        $this->assertSame(21, array_sum(array_column($data['top_items'], 'sold')));
    }

    public function test_dashboard_sales_matches_sales_overview_for_completed_net_sales(): void
    {
        Carbon::setTestNow(CarbonImmutable::parse('2026-09-24 10:00:00', 'Asia/Karachi'));

        try {
            // Created before the local trading day, completed during it. The
            // dashboard must use completed_at, just like Sales overview.
            Order::create([
                'tenant_id' => $this->tenant->id,
                'branch_id' => $this->branch->id,
                'order_number' => 1002,
                'order_type' => Order::TYPE_TAKEAWAY,
                'status' => Order::STATUS_COMPLETED,
                'cashier_id' => $this->user->id,
                'subtotal' => 10000,
                'discount_total' => 1000,
                'tax_total' => 900,
                'total' => 9900,
                'created_at' => CarbonImmutable::parse('2026-09-23 18:00:00', 'UTC'),
                'completed_at' => CarbonImmutable::parse('2026-09-24 01:00:00', 'UTC'),
            ]);

            $this->actingAs($this->user, 'user');
            $dashboard = $this->getJson('/api/v1/dashboard')
                ->assertOk()
                ->json('data.sales');
            $overview = $this->getJson('/api/v1/reports/sales-overview?from=2026-09-24&to=2026-09-24')
                ->assertOk()
                ->json();

            $this->assertSame(1, $dashboard['orders']);
            $this->assertSame(9000, $dashboard['net']);
            $this->assertSame(1, $overview['data'][0]['orders']);
            $this->assertSame(9000, $overview['data'][0]['net_sales']);
            $this->assertSame(9000, $overview['data'][0]['average_order']);
            $this->assertSame(9000, $overview['meta']['totals']['net_sales']);
        } finally {
            Carbon::setTestNow();
        }
    }

    public function test_dashboard_follows_the_selected_branch_and_all_branch_context(): void
    {
        $second = Branch::create([
            'tenant_id' => $this->tenant->id,
            'name' => 'Second Kitchen',
            'code' => 'SECOND',
            'is_active' => true,
        ]);

        $this->order('takeaway', 10_000);
        Order::create([
            'tenant_id' => $this->tenant->id,
            'branch_id' => $second->id,
            'order_number' => Order::count() + 1,
            'order_type' => Order::TYPE_TAKEAWAY,
            'status' => Order::STATUS_COMPLETED,
            'cashier_id' => $this->user->id,
            'subtotal' => 20_000,
            'total' => 20_000,
            'completed_at' => now(),
        ]);

        $this->actingAs($this->user, 'user')
            ->postJson('/api/v1/me/branch', ['branch_id' => $second->id])
            ->assertOk();

        $selected = $this->getJson('/api/v1/dashboard')
            ->assertOk()
            ->json('data');

        $this->assertSame('Second Kitchen', $selected['branch']);
        $this->assertSame(1, $selected['sales']['orders']);
        $this->assertSame(20_000, $selected['sales']['net']);
        $this->assertSame('Second Kitchen', $selected['recent_orders'][0]['branch']);

        $this->postJson('/api/v1/me/branch', ['branch_id' => null])
            ->assertOk();

        $allBranches = $this->getJson('/api/v1/dashboard')
            ->assertOk()
            ->json('data');

        $this->assertSame('All branches', $allBranches['branch']);
        $this->assertSame(2, $allBranches['sales']['orders']);
        $this->assertSame(30_000, $allBranches['sales']['net']);
        $this->assertCount(2, $allBranches['recent_orders']);
    }
}
