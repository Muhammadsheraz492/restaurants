<?php

namespace Tests\Feature;

use App\Models\Customer;
use App\Models\LoyaltyTransaction;
use App\Models\Order;
use App\Models\Tenant;
use App\Services\LoyaltyService;
use App\Services\OrderService;
use App\Services\TenantProvisioningService;
use App\Support\TenantContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * A voided order never happened, so neither did its points: what the customer
 * spent on it comes back, and what it earned them goes away.
 */
class LoyaltyVoidTest extends TestCase
{
    use RefreshDatabase;

    protected Tenant $tenant;

    protected Customer $customer;

    protected function setUp(): void
    {
        parent::setUp();

        $this->tenant = app(TenantProvisioningService::class)->provision([
            'name' => 'Loyalty Void Restaurant',
            'slug' => 'loyalty-void',
            'admin_name' => 'Admin',
            'admin_email' => 'admin@loyalty-void.test',
            'admin_password' => 'password',
        ]);

        app(TenantContext::class)->set($this->tenant->id);
        config(['loyalty.min_redeem_points' => 10, 'loyalty.point_value_paisa' => 100, 'loyalty.earn_per_paisa' => 10000]);

        $this->customer = Customer::create(['phone' => '03001234567', 'name' => 'Regular']);

        // 100 points to start with.
        $this->loyalty()->adjust($this->customer, 100, 'Welcome');
    }

    protected function loyalty(): LoyaltyService
    {
        return app(LoyaltyService::class);
    }

    protected function order(string $status = Order::STATUS_OPEN): Order
    {
        static $number = 1000;

        return Order::create([
            'tenant_id' => $this->tenant->id,
            'order_number' => ++$number,
            'order_type' => 'takeaway',
            'status' => $status,
            'customer_id' => $this->customer->id,
            // Rs 500 of food.
            'subtotal' => 50000,
            'discount_total' => 0,
        ]);
    }

    protected function balance(): int
    {
        return (int) $this->loyalty()->accountFor($this->customer)->fresh()->points_balance;
    }

    public function test_points_redeemed_on_a_voided_order_come_back(): void
    {
        $order = $this->order();
        $this->loyalty()->redeem($this->customer, 50, $order);
        $this->assertSame(50, $this->balance());

        app(OrderService::class)->voidOrder($order, 'Customer left');

        $this->assertSame(100, $this->balance());
        $this->assertSame(1, LoyaltyTransaction::where('type', LoyaltyTransaction::TYPE_REVERSAL)->count());
    }

    public function test_points_earned_on_a_cancelled_sale_are_taken_back_and_never_expire_again(): void
    {
        $order = $this->order(Order::STATUS_COMPLETED);
        $this->loyalty()->earn($order, $this->customer);
        $this->assertSame(105, $this->balance());

        app(OrderService::class)->voidOrder($order, 'Delivery cancelled', allowPaid: true);

        $this->assertSame(100, $this->balance());
        $this->assertSame(100, (int) $this->loyalty()->accountFor($this->customer)->fresh()->lifetime_points);

        // The award was undone, so the expiry run has nothing of it to take.
        $this->assertSame(0, $this->loyalty()->expireDue(now()->addYears(5)->toDateString()));
        $this->assertSame(100, $this->balance());
    }

    public function test_an_award_already_spent_is_only_taken_back_as_far_as_the_balance_goes(): void
    {
        $order = $this->order(Order::STATUS_COMPLETED);
        $this->loyalty()->earn($order, $this->customer);
        // Spend everything, including the 5 just earned.
        $this->loyalty()->redeem($this->customer, 105, $this->order());

        $this->loyalty()->reverseForOrder($order);

        $this->assertSame(0, $this->balance());
    }

    public function test_reversing_twice_changes_nothing(): void
    {
        $order = $this->order();
        $this->loyalty()->redeem($this->customer, 30, $order);

        $this->assertSame(30, $this->loyalty()->reverseForOrder($order));
        $this->assertSame(0, $this->loyalty()->reverseForOrder($order));

        $this->assertSame(100, $this->balance());
    }

    public function test_points_cannot_be_redeemed_on_another_customers_order(): void
    {
        $other = Customer::create(['phone' => '03007654321', 'name' => 'Other']);
        $order = Order::create([
            'tenant_id' => $this->tenant->id,
            'order_number' => 2001,
            'order_type' => 'takeaway',
            'status' => Order::STATUS_OPEN,
            'customer_id' => $other->id,
            'subtotal' => 50000,
            'discount_total' => 0,
        ]);

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage("that customer's order");

        $this->loyalty()->redeem($this->customer, 50, $order);
    }
}
