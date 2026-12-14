<?php

namespace Tests\Feature;

use App\Models\Commission;
use App\Models\Delivery;
use App\Models\Employee;
use App\Models\Order;
use App\Models\PayrollRun;
use App\Models\Rider;
use App\Models\Tenant;
use App\Models\User;
use App\Services\CommissionService;
use App\Services\EmployeeOnboardingService;
use App\Services\TenantProvisioningService;
use App\Support\TenantContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * An employee can hold several rules of the same kind — Rs 100 per delivery
 * AND 10% of it — and every one of them pays. Only the first used to count.
 */
class CommissionMultipleRulesTest extends TestCase
{
    use RefreshDatabase;

    protected Tenant $tenant;

    protected User $user;

    protected function setUp(): void
    {
        parent::setUp();

        $this->tenant = app(TenantProvisioningService::class)->provision([
            'name' => 'Commission Rules Restaurant',
            'slug' => 'commission-rules',
            'admin_name' => 'Admin',
            'admin_email' => 'admin@commission-rules.test',
            'admin_password' => 'password',
        ]);

        app(TenantContext::class)->set($this->tenant->id);
        $this->user = User::where('tenant_id', $this->tenant->id)->firstOrFail();
    }

    protected function employee(array $rules, ?int $userId = null): Employee
    {
        return app(EmployeeOnboardingService::class)->createWithSalary(
            ['first_name' => 'Bilal', 'last_name' => 'Khan', 'position' => 'rider', 'employee_type' => 'full_time', 'joining_date' => '2026-01-01', 'user_id' => $userId],
            ['pay_type' => 'monthly', 'salary_type' => 'hybrid', 'base_amount' => 30_000_00, 'commission_rules' => $rules],
            $this->tenant->id,
            null,
        );
    }

    protected function order(int $total): Order
    {
        return Order::create([
            'tenant_id' => $this->tenant->id,
            'order_number' => Order::count() + 1001,
            'order_type' => 'delivery',
            'status' => Order::STATUS_COMPLETED,
            'cashier_id' => $this->user->id,
            'subtotal' => $total,
            'total' => $total,
            'completed_at' => '2026-09-05 13:00:00',
        ]);
    }

    protected function delivered(Employee $employee, int $orderTotal): Delivery
    {
        $rider = Rider::create([
            'tenant_id' => $this->tenant->id,
            'employee_id' => $employee->id,
            'name' => $employee->name,
            'is_active' => true,
        ]);

        return Delivery::create([
            'tenant_id' => $this->tenant->id,
            'order_id' => $this->order($orderTotal)->id,
            'rider_id' => $rider->id,
            'business_date' => '2026-09-05',
            'status' => Delivery::STATUS_DELIVERED,
            'delivered_at' => '2026-09-05 14:00:00',
        ]);
    }

    public function test_a_flat_and_a_percentage_delivery_rule_both_pay(): void
    {
        $rider = $this->employee([
            ['basis' => 'delivery', 'rate_type' => 'per_unit', 'rate' => 100_00],
            ['basis' => 'delivery', 'rate_type' => 'percentage', 'rate' => 10],
        ]);

        $rows = app(CommissionService::class)->forDelivery($this->delivered($rider, 1_200_00));

        $this->assertCount(2, $rows);
        $this->assertEqualsCanonicalizing([100_00, 120_00], $rows->pluck('amount')->all());
        $this->assertSame(220_00, (int) Commission::where('employee_id', $rider->id)->sum('amount'));
    }

    public function test_recording_the_same_delivery_again_does_not_pay_twice(): void
    {
        $rider = $this->employee([
            ['basis' => 'delivery', 'rate_type' => 'per_unit', 'rate' => 100_00],
            ['basis' => 'delivery', 'rate_type' => 'percentage', 'rate' => 10],
        ]);
        $delivery = $this->delivered($rider, 1_200_00);

        app(CommissionService::class)->forDelivery($delivery);
        app(CommissionService::class)->forDelivery($delivery);

        $this->assertSame(2, Commission::where('employee_id', $rider->id)->count());
    }

    public function test_cancelling_the_delivery_withdraws_every_rules_row(): void
    {
        $rider = $this->employee([
            ['basis' => 'delivery', 'rate_type' => 'per_unit', 'rate' => 100_00],
            ['basis' => 'delivery', 'rate_type' => 'percentage', 'rate' => 10],
        ]);
        $delivery = $this->delivered($rider, 1_200_00);
        app(CommissionService::class)->forDelivery($delivery);

        $this->assertSame(2, app(CommissionService::class)->cancelFor($delivery));
        $this->assertSame(0, Commission::where('employee_id', $rider->id)->count());
    }

    public function test_two_per_order_rules_both_pay(): void
    {
        $waiter = $this->employee([
            ['basis' => 'order', 'rate_type' => 'per_unit', 'rate' => 50_00],
            ['basis' => 'order', 'rate_type' => 'percentage', 'rate' => 5],
        ], $this->user->id);

        $rows = app(CommissionService::class)->forOrder($this->order(2_000_00));

        $this->assertEqualsCanonicalizing([50_00, 100_00], $rows->pluck('amount')->all());
    }

    public function test_each_monthly_target_is_judged_on_its_own(): void
    {
        $seller = $this->employee([
            ['basis' => 'monthly_target', 'rate_type' => 'per_unit', 'rate' => 1_000_00, 'target_amount' => 3_000_00],
            ['basis' => 'monthly_target', 'rate_type' => 'per_unit', 'rate' => 5_000_00, 'target_amount' => 10_000_00],
        ], $this->user->id);

        $this->order(5_000_00); // beats the first target only

        $run = PayrollRun::create([
            'tenant_id' => $this->tenant->id,
            'number' => 'PAY-TEST',
            'run_type' => PayrollRun::TYPE_REGULAR,
            'period_start' => '2026-09-01',
            'period_end' => '2026-09-30',
            'status' => PayrollRun::STATUS_DRAFT,
        ]);

        $rows = app(CommissionService::class)->recordMonthlyTarget($run, $seller, '2026-09-01', '2026-09-30');

        $this->assertCount(1, $rows);
        $this->assertSame(1_000_00, (int) $rows->first()->amount);

        // Sales then beat the second tier too: both pay, the first is not duplicated.
        $this->order(6_000_00);
        $rows = app(CommissionService::class)->recordMonthlyTarget($run, $seller, '2026-09-01', '2026-09-30');

        $this->assertEqualsCanonicalizing([1_000_00, 5_000_00], $rows->pluck('amount')->all());
        $this->assertSame(2, Commission::where('employee_id', $seller->id)->count());
    }
}
