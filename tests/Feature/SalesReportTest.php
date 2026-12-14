<?php

namespace Tests\Feature;

use App\Models\Branch;
use App\Models\Category;
use App\Models\Customer;
use App\Models\MenuItem;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\Payment;
use App\Models\PaymentMethod;
use App\Models\Tenant;
use App\Models\User;
use App\Services\TenantProvisioningService;
use App\Support\TenantContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class SalesReportTest extends TestCase
{
    use RefreshDatabase;

    protected Tenant $tenant;
    protected User $user;
    protected Branch $branch;

    protected function setUp(): void
    {
        parent::setUp();

        $this->tenant = app(TenantProvisioningService::class)->provision([
            'name' => 'Sales Reports Restaurant',
            'slug' => 'sales-reports-test',
            'admin_name' => 'Admin',
            'admin_email' => 'admin@sales-reports.test',
            'admin_password' => 'password',
        ]);

        app(TenantContext::class)->set($this->tenant->id);
        $this->user = User::where('tenant_id', $this->tenant->id)->firstOrFail();
        $this->branch = Branch::where('tenant_id', $this->tenant->id)->firstOrFail();
    }

    public function test_sales_report_views_share_completed_sales_data(): void
    {
        $category = Category::create([
            'tenant_id' => $this->tenant->id,
            'name' => 'Mains',
            'is_active' => true,
        ]);
        $menuItem = MenuItem::create([
            'tenant_id' => $this->tenant->id,
            'category_id' => $category->id,
            'name' => 'Burger',
            'is_active' => true,
            'is_available' => true,
        ]);
        $customer = Customer::create([
            'tenant_id' => $this->tenant->id,
            'phone' => '03001234567',
            'name' => 'Test Customer',
        ]);
        $method = PaymentMethod::create([
            'tenant_id' => $this->tenant->id,
            'name' => 'Cash',
            'code' => 'cash',
            'is_active' => true,
        ]);
        $completedAt = now()->setTime(12, 0);
        $order = Order::create([
            'tenant_id' => $this->tenant->id,
            'branch_id' => $this->branch->id,
            'order_number' => 1001,
            'order_type' => Order::TYPE_DINE_IN,
            'status' => Order::STATUS_COMPLETED,
            'customer_id' => $customer->id,
            'cashier_id' => $this->user->id,
            'subtotal' => 10000,
            'discount_total' => 500,
            'tax_total' => 950,
            'total' => 10450,
            'completed_at' => $completedAt,
        ]);
        OrderItem::create([
            'tenant_id' => $this->tenant->id,
            'order_id' => $order->id,
            'menu_item_id' => $menuItem->id,
            'name' => 'Burger',
            'unit_price' => 10000,
            'unit_cost' => 4000,
            'quantity' => 1,
            // The Rs 5 off is the ORDER discount (discount_total above); a line
            // discount would already be inside line_total and the subtotal.
            'line_discount' => 0,
            'line_total' => 10000,
        ]);
        Payment::create([
            'tenant_id' => $this->tenant->id,
            'order_id' => $order->id,
            'payment_method_id' => $method->id,
            'amount' => 10450,
            'tax_attributed' => 950,
        ]);

        $date = $completedAt->toDateString();
        $this->actingAs($this->user, 'user');

        $this->getJson("/api/v1/reports/sales-overview?from={$date}&to={$date}")
            ->assertOk()
            ->assertJsonPath('data.0.orders', 1)
            ->assertJsonPath('data.0.total', 10450)
            ->assertJsonPath('data.0.average_order', 9500)
            ->assertJsonPath('meta.totals.net_sales', 9500);

        $this->getJson("/api/v1/reports/sales-by-menu-item?from={$date}&to={$date}")
            ->assertOk()
            ->assertJsonPath('data.0.menu_item', 'Burger')
            ->assertJsonPath('data.0.profit', 5500);

        $this->getJson("/api/v1/reports/sales-by-category?from={$date}&to={$date}")
            ->assertOk()
            ->assertJsonPath('data.0.category', 'Mains');

        $this->getJson("/api/v1/reports/sales-by-customer?from={$date}&to={$date}")
            ->assertOk()
            ->assertJsonPath('data.0.customer', 'Test Customer');

        $this->getJson("/api/v1/reports/sales-by-channel?from={$date}&to={$date}")
            ->assertOk()
            ->assertJsonPath('data.0.channel', 'Dine in');

        $this->getJson("/api/v1/reports/sales-by-payment-method?from={$date}&to={$date}")
            ->assertOk()
            ->assertJsonPath('data.0.method', 'Cash')
            ->assertJsonPath('data.0.payments', 1);
    }

    public function test_with_no_dates_the_reports_cover_every_day(): void
    {
        // Run 2: "Clear filters" reads "Any date -> Any date" but showed only today.
        foreach ([[1001, now()->subDays(3)->setTime(12, 0)], [1002, now()->setTime(12, 0)]] as [$number, $at]) {
            Order::create([
                'tenant_id' => $this->tenant->id, 'branch_id' => $this->branch->id, 'order_number' => $number,
                'order_type' => Order::TYPE_TAKEAWAY, 'status' => Order::STATUS_COMPLETED, 'cashier_id' => $this->user->id,
                'subtotal' => 10000, 'discount_total' => 0, 'tax_total' => 0, 'total' => 10000, 'completed_at' => $at,
            ]);
        }

        $days = $this->actingAs($this->user, 'user')->getJson('/api/v1/reports/sales-overview')->assertOk()->json('data');

        $this->assertCount(2, $days);
        $this->assertSame(2, collect($days)->sum('orders'));
    }
}
