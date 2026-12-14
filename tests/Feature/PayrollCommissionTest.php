<?php

namespace Tests\Feature;

use App\Models\Advance;
use App\Models\Attendance;
use App\Models\Category;
use App\Models\Commission;
use App\Models\Delivery;
use App\Models\Employee;
use App\Models\EmployeeSalaryComponent;
use App\Models\MenuItem;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\PayrollRun;
use App\Models\PayrollSetting;
use App\Models\RegisterSession;
use App\Models\Rider;
use App\Models\SalaryComponent;
use App\Models\Tenant;
use App\Models\User;
use App\Services\AdvanceService;
use App\Services\CommissionService;
use App\Services\DeliveryService;
use App\Services\EmployeeOnboardingService;
use App\Services\PayrollService;
use App\Services\TenantProvisioningService;
use App\Support\TenantContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * The commission ledger and the payslip it feeds: what gets recorded, what a
 * cancelled source does to it, and how base, overtime, commission, the minimum
 * guarantee, deductions and advances add up.
 */
class PayrollCommissionTest extends TestCase
{
    use RefreshDatabase;

    protected Tenant $tenant;
    protected User $user;

    protected function setUp(): void
    {
        parent::setUp();

        $this->tenant = app(TenantProvisioningService::class)->provision([
            'name' => 'Payroll Restaurant',
            'slug' => 'payroll-commission-test',
            'admin_name' => 'Admin',
            'admin_email' => 'admin@payroll-commission.test',
            'admin_password' => 'password',
        ]);

        app(TenantContext::class)->set($this->tenant->id);
        $this->user = User::where('tenant_id', $this->tenant->id)->firstOrFail();
    }

    /**
     * @param  array<string, mixed>  $salary
     * @param  array<int, array<string, mixed>>  $rules  what they earn commission on
     */
    protected function employee(array $salary, array $rules = [], string $first = 'Ayesha', ?int $userId = null): Employee
    {
        return app(EmployeeOnboardingService::class)->createWithSalary(
            ['first_name' => $first, 'last_name' => 'Khan', 'position' => 'rider', 'employee_type' => 'full_time', 'joining_date' => '2026-01-01', 'user_id' => $userId],
            $salary + [
                'pay_type' => 'monthly',
                'salary_type' => 'fixed',
                'base_amount' => 26_000_00,
                'commission_rules' => $rules,
            ],
            $this->tenant->id,
            null,
        );
    }

    /** A commission rule as the employee form would submit it. */
    protected function rule(string $basis, string $rateType, int $rate, array $extra = []): array
    {
        return $extra + ['basis' => $basis, 'rate_type' => $rateType, 'rate' => $rate];
    }

    protected function attendance(Employee $e, string $date, string $status, float $hours = 8, float $overtime = 0): Attendance
    {
        return Attendance::create([
            'tenant_id' => $this->tenant->id,
            'employee_id' => $e->id,
            'business_date' => $date,
            'status' => $status,
            'hours_worked' => $hours,
            'overtime_hours' => $overtime,
        ]);
    }

    /** A full 26-day month worked, so a monthly salary pays its whole base. */
    protected function fullMonth(Employee $e): Employee
    {
        foreach (range(1, 26) as $d) {
            $this->attendance($e, sprintf('2026-09-%02d', $d), Attendance::STATUS_PRESENT);
        }

        return $e;
    }

    /** Put an earning or a deduction on somebody's payslip. */
    protected function assign(
        Employee $employee,
        string $name,
        string $type,
        string $calcType,
        int $value,
        array $dates = [],
    ): EmployeeSalaryComponent {
        $component = SalaryComponent::create([
            'tenant_id' => $this->tenant->id,
            'name' => $name,
            'code' => strtoupper(str_replace(' ', '_', $name)),
            'type' => $type,
            'category' => $type === SalaryComponent::TYPE_EARNING ? 'allowance' : 'other',
            'is_active' => true,
        ]);

        return EmployeeSalaryComponent::create($dates + [
            'tenant_id' => $this->tenant->id,
            'employee_id' => $employee->id,
            'salary_component_id' => $component->id,
            'calc_type' => $calcType,
            'value' => $value,
            'is_active' => true,
        ]);
    }

    /** A ledger row, as a delivery or an order would have written it. */
    protected function earn(Employee $e, int $amount, string $date): Commission
    {
        return Commission::create([
            'tenant_id' => $this->tenant->id,
            'employee_id' => $e->id,
            'salary_structure_id' => $e->salaryOn($date)?->id,
            'basis' => Commission::BASIS_DELIVERY,
            'rate_type' => 'per_unit',
            'rate_applied' => $amount,
            'basis_amount' => 0,
            'amount' => $amount,
            'period_date' => $date,
            'status' => Commission::STATUS_PENDING,
        ]);
    }

    protected function newRun(): PayrollRun
    {
        return app(PayrollService::class)->create([
            'period_start' => '2026-09-01',
            'period_end' => '2026-09-30',
            'created_by' => $this->user->id,
        ]);
    }

    /* ---- The ledger ------------------------------------------------------- */

    public function test_commission_is_only_recorded_for_the_basis_the_structure_pays_on(): void
    {
        $rider = $this->employee([
            'salary_type' => 'commission', 'base_amount' => 0,
        ], [$this->rule('delivery', 'per_unit', 150_00)]);

        $order = $this->order(1_200_00);
        $commissions = app(CommissionService::class);

        // Their structure pays per delivery, so an order earns nothing.
        $this->assertNull($commissions->record($rider, $order, Commission::BASIS_ORDER, 1_200_00, '2026-09-05'));

        $row = $commissions->record($rider, $order, Commission::BASIS_DELIVERY, 1_200_00, '2026-09-05');

        $this->assertNotNull($row);
        $this->assertSame(150_00, (int) $row->amount);
        $this->assertSame(Commission::STATUS_PENDING, $row->status);
    }

    public function test_a_percentage_structure_takes_a_cut_of_the_value(): void
    {
        $waiter = $this->employee([
            'salary_type' => 'hybrid', 'base_amount' => 26_000_00,
        ], [$this->rule('order', 'percentage', 5)]);

        $row = app(CommissionService::class)->record($waiter, $this->order(2_000_00), Commission::BASIS_ORDER, 2_000_00, '2026-09-05');

        $this->assertSame(100_00, (int) $row->amount);
    }

    public function test_recording_the_same_source_twice_updates_one_row(): void
    {
        $waiter = $this->employee([
            'salary_type' => 'hybrid',
        ], [$this->rule('order', 'percentage', 5)]);

        $order = $this->order(2_000_00);
        $commissions = app(CommissionService::class);

        $commissions->record($waiter, $order, Commission::BASIS_ORDER, 2_000_00, '2026-09-05');
        $commissions->record($waiter, $order, Commission::BASIS_ORDER, 2_000_00, '2026-09-05');

        $this->assertSame(1, Commission::where('employee_id', $waiter->id)->count());
    }

    public function test_a_failed_delivery_soft_deletes_its_commission(): void
    {
        $rider = $this->employee([
            'salary_type' => 'commission', 'base_amount' => 0,
        ], [$this->rule('delivery', 'per_unit', 150_00)]);

        $delivery = $this->delivery($rider);

        app(DeliveryService::class)->deliver($delivery);
        $this->assertSame(1, Commission::where('employee_id', $rider->id)->count());

        app(DeliveryService::class)->fail($delivery->fresh(), 'Nobody at the door');

        $this->assertSame(0, Commission::where('employee_id', $rider->id)->count());
        $this->assertSame(1, Commission::withTrashed()->where('employee_id', $rider->id)->count());
    }

    public function test_settling_a_rider_earns_the_commission_too(): void
    {
        // Settling is the other way a run becomes delivered — the board has no
        // Delivered button for a rider who just hands the cash in.
        $rider = $this->employee([
            'salary_type' => 'commission', 'base_amount' => 0,
        ], [$this->rule('delivery', 'per_unit', 150_00)]);

        // Paid at the till, exactly as a rider settlement finds it.
        $delivery = $this->delivery($rider, Order::STATUS_COMPLETED);

        $session = RegisterSession::create([
            'tenant_id' => $this->tenant->id,
            'terminal' => 'T1',
            'cashier_id' => $this->user->id,
            'opened_by' => $this->user->id,
            'business_date' => '2026-09-05',
            'status' => 'open',
            'opening_float' => 0,
        ]);

        app(DeliveryService::class)->settle(
            $delivery->rider,
            [$delivery->load('order')],
            $session,
            $this->user,
        );

        $this->assertSame(Delivery::STATUS_DELIVERED, $delivery->fresh()->status);
        $this->assertSame(150_00, (int) Commission::where('employee_id', $rider->id)->sole()->amount);
    }

    public function test_a_commission_already_paid_survives_its_source_being_cancelled(): void
    {
        $rider = $this->employee([
            'salary_type' => 'commission', 'base_amount' => 0,
        ], [$this->rule('delivery', 'per_unit', 150_00)]);

        $delivery = $this->delivery($rider);
        app(DeliveryService::class)->deliver($delivery);

        Commission::where('employee_id', $rider->id)->update(['status' => Commission::STATUS_PAID]);

        app(DeliveryService::class)->fail($delivery->fresh(), 'Cancelled after the fact');

        $this->assertSame(1, Commission::where('employee_id', $rider->id)->count());
    }

    public function test_one_order_can_pay_a_waiter_on_two_rules_at_once(): void
    {
        $drinks = Category::create(['tenant_id' => $this->tenant->id, 'name' => 'Drinks', 'is_active' => true]);
        $food = Category::create(['tenant_id' => $this->tenant->id, 'name' => 'Food', 'is_active' => true]);

        $waiter = $this->employee(
            ['salary_type' => 'hybrid', 'base_amount' => 26_000_00],
            [
                $this->rule('order', 'percentage', 2),
                $this->rule('category_sales', 'percentage', 10, ['category_id' => $drinks->id]),
            ],
            'Bilal',
            $this->user->id,
        );

        // 400 of drinks and 600 of food: the order rule pays on 1,000, the
        // category rule only on the drinks.
        $order = $this->order(1_000_00);
        $this->item($order, $drinks, 400_00);
        $this->item($order, $food, 600_00);

        $rows = app(CommissionService::class)->forOrderPaid($order->fresh());

        $this->assertCount(2, $rows);
        $this->assertSame(20_00, (int) $rows->firstWhere('basis', 'order')->amount);

        $category = $rows->firstWhere('basis', 'category_sales');
        $this->assertSame(40_00, (int) $category->amount);
        $this->assertSame($drinks->id, $category->category_id);
        $this->assertSame($waiter->id, $category->employee_id);
    }

    public function test_a_category_rule_pays_nothing_when_the_order_has_none_of_it(): void
    {
        $drinks = Category::create(['tenant_id' => $this->tenant->id, 'name' => 'Drinks', 'is_active' => true]);
        $food = Category::create(['tenant_id' => $this->tenant->id, 'name' => 'Food', 'is_active' => true]);

        $this->employee(
            ['salary_type' => 'hybrid', 'base_amount' => 26_000_00],
            [$this->rule('category_sales', 'percentage', 10, ['category_id' => $drinks->id])],
            'Bilal',
            $this->user->id,
        );

        $order = $this->order(600_00);
        $this->item($order, $food, 600_00);

        $this->assertCount(0, app(CommissionService::class)->forOrderPaid($order->fresh()));
    }

    public function test_a_monthly_target_pays_only_once_the_target_is_beaten(): void
    {
        $employee = $this->employee(
            ['salary_type' => 'hybrid', 'base_amount' => 26_000_00],
            [$this->rule('monthly_target', 'per_unit', 5_000_00, ['target_amount' => 1_500_00])],
            'Bilal',
            $this->user->id,
        );

        // 1,000 sold against a 1,500 target: nothing.
        $this->order(1_000_00);
        $this->assertSame(0, (int) $this->newRun()->lines()->sole()->commission_pay);

        // Another 1,000 takes them past it, so the bonus lands.
        $this->order(1_000_00);
        $line = $this->newRun()->lines()->sole();

        $this->assertSame(5_000_00, (int) $line->commission_pay);
        $this->assertSame(
            Commission::BASIS_MONTHLY_TARGET,
            Commission::where('employee_id', $employee->id)->sole()->basis,
        );
    }

    /* ---- Who a run pays ---------------------------------------------------- */

    public function test_a_run_pays_only_the_employees_it_named(): void
    {
        $paid = $this->employee(['base_amount' => 26_000_00], [], 'Ayesha');
        $this->employee(['base_amount' => 30_000_00], [], 'Bilal');

        $run = app(PayrollService::class)->create([
            'period_start' => '2026-09-01',
            'period_end' => '2026-09-30',
            'employee_ids' => [$paid->id],
            'created_by' => $this->user->id,
        ]);

        $this->assertSame(1, $run->lines()->count());
        $this->assertSame($paid->id, $run->lines()->sole()->employee_id);

        // And it stays that way when the draft is rebuilt.
        $this->assertSame(1, app(PayrollService::class)->calculate($run->fresh())->lines()->count());
    }

    public function test_an_advance_can_be_skipped_for_one_run(): void
    {
        $employee = $this->fullMonth($this->employee(['base_amount' => 26_000_00]));

        Advance::create([
            'tenant_id' => $this->tenant->id, 'employee_id' => $employee->id, 'amount' => 5_000_00,
            'recovered_amount' => 0, 'status' => Advance::STATUS_OUTSTANDING, 'advanced_on' => '2026-09-02',
        ]);

        $run = app(PayrollService::class)->create([
            'period_start' => '2026-09-01',
            'period_end' => '2026-09-30',
            'employee_ids' => [$employee->id],
            'advance_opt_outs' => [$employee->id],
            'created_by' => $this->user->id,
        ]);

        $line = $run->lines()->sole();

        $this->assertSame(0, (int) $line->advance_recovered);
        $this->assertSame(26_000_00, (int) $line->net_pay);
    }

    public function test_a_draft_can_be_edited_and_an_approved_run_cannot(): void
    {
        $ayesha = $this->employee(['base_amount' => 26_000_00], [], 'Ayesha');
        $bilal = $this->employee(['base_amount' => 30_000_00], [], 'Bilal');

        $payroll = app(PayrollService::class);
        $run = $payroll->create([
            'period_start' => '2026-09-01',
            'period_end' => '2026-09-30',
            'employee_ids' => [$ayesha->id],
            'created_by' => $this->user->id,
        ]);

        // Adding somebody rebuilds the lines straight away.
        $run = $payroll->updateDraft($run, [
            'period_start' => '2026-09-01',
            'period_end' => '2026-09-30',
            'employee_ids' => [$ayesha->id, $bilal->id],
            'notes' => 'Added Bilal',
        ]);

        $this->assertSame(2, $run->lines()->count());
        $this->assertSame('Added Bilal', $run->notes);

        $payroll->approve($run->fresh(), $this->user->id);

        $failed = false;
        try {
            $payroll->updateDraft($run->fresh(), ['employee_ids' => [$ayesha->id]]);
        } catch (\RuntimeException) {
            $failed = true;
        }
        $this->assertTrue($failed, 'An approved run should not be editable.');
    }

    /* ---- Salary components -------------------------------------------------- */

    public function test_earnings_and_deductions_land_on_the_payslip(): void
    {
        $employee = $this->fullMonth($this->employee(['base_amount' => 26_000_00]));

        $this->assign($employee, 'House Rent', SalaryComponent::TYPE_EARNING, 'fixed', 5_000_00);
        $this->assign($employee, 'Medical', SalaryComponent::TYPE_EARNING, 'percentage', 10);
        $this->assign($employee, 'Union fee', SalaryComponent::TYPE_DEDUCTION, 'fixed', 500_00);

        $line = $this->newRun()->lines()->sole();

        // 5,000 flat + 10% of the 26,000 base.
        $this->assertSame(7_600_00, (int) $line->earnings_total);
        $this->assertSame(500_00, (int) $line->deductions_total);
        $this->assertSame(33_600_00, (int) $line->gross_pay);
        $this->assertSame(33_100_00, (int) $line->net_pay);

        // And each one is written onto the payslip by name.
        $this->assertSame(3, $line->components()->count());
        $this->assertSame(5_000_00, (int) $line->components()->where('name', 'House Rent')->sole()->amount);
    }

    public function test_an_allowance_is_paid_in_full_even_when_somebody_was_absent(): void
    {
        $employee = $this->employee(['base_amount' => 26_000_00]);
        $this->assign($employee, 'House Rent', SalaryComponent::TYPE_EARNING, 'fixed', 5_000_00);

        foreach (range(1, 24) as $d) {
            $this->attendance($employee, sprintf('2026-09-%02d', $d), Attendance::STATUS_PRESENT);
        }
        $this->attendance($employee, '2026-09-25', Attendance::STATUS_ABSENT, 0);
        $this->attendance($employee, '2026-09-26', Attendance::STATUS_ABSENT, 0);

        $line = $this->newRun()->lines()->sole();

        // Base pay is cut by the two days; the allowance is not.
        $this->assertSame(24_000_00, (int) $line->base_pay);
        $this->assertSame(5_000_00, (int) $line->earnings_total);
    }

    public function test_a_one_off_bonus_is_paid_by_its_own_period_only(): void
    {
        $employee = $this->employee(['base_amount' => 26_000_00]);

        $this->assign($employee, 'Eid Bonus', SalaryComponent::TYPE_EARNING, 'fixed', 10_000_00, [
            'valid_from' => '2026-08-01',
            'valid_to' => '2026-08-31',
        ]);

        // September knows nothing about an August bonus.
        $this->assertSame(0, (int) $this->newRun()->lines()->sole()->earnings_total);

        $august = app(PayrollService::class)->create([
            'period_start' => '2026-08-01',
            'period_end' => '2026-08-31',
            'created_by' => $this->user->id,
        ]);

        $this->assertSame(10_000_00, (int) $august->lines()->sole()->earnings_total);
    }

    public function test_an_inactive_component_is_skipped(): void
    {
        $employee = $this->employee(['base_amount' => 26_000_00]);
        $assignment = $this->assign($employee, 'House Rent', SalaryComponent::TYPE_EARNING, 'fixed', 5_000_00);

        $assignment->update(['is_active' => false]);

        $this->assertSame(0, (int) $this->newRun()->lines()->sole()->earnings_total);
    }

    /* ---- Advances and loans ------------------------------------------------ */

    public function test_a_loan_gives_up_one_instalment_per_run(): void
    {
        $employee = $this->fullMonth($this->employee(['base_amount' => 26_000_00]));

        $loan = app(AdvanceService::class)->issue($employee, [
            'kind' => Advance::KIND_LOAN,
            'recovery_type' => Advance::RECOVERY_INSTALMENT,
            'amount' => 30_000_00,
            'installments_total' => 6,
            'advanced_on' => '2026-09-01',
        ]);

        $this->assertSame(5_000_00, (int) $loan->installment_amount);

        $line = $this->newRun()->lines()->sole();

        // One instalment, not the whole 30,000.
        $this->assertSame(5_000_00, (int) $line->advance_recovered);
        $this->assertSame(21_000_00, (int) $line->net_pay);
    }

    public function test_rebuilding_a_draft_does_not_recover_the_same_instalment_twice(): void
    {
        $employee = $this->fullMonth($this->employee(['base_amount' => 26_000_00]));
        $advances = app(AdvanceService::class);

        $advances->issue($employee, [
            'kind' => Advance::KIND_LOAN,
            'recovery_type' => Advance::RECOVERY_INSTALMENT,
            'amount' => 30_000_00,
            'installments_total' => 6,
            'advanced_on' => '2026-09-01',
        ]);

        $payroll = app(PayrollService::class);
        $run = $payroll->approve($this->newRun(), $this->user->id);

        $loan = Advance::where('employee_id', $employee->id)->sole();
        $this->assertSame(5_000_00, (int) $loan->recovered_amount);
        $this->assertSame(5, (int) $loan->installments_left);

        // A second run takes the next instalment, and rebuilding its draft
        // three times still only takes one.
        $second = $this->newRun();
        $payroll->calculate($second);
        $payroll->calculate($second->fresh());
        $payroll->approve($second->fresh(), $this->user->id);

        $loan = $loan->fresh();
        $this->assertSame(10_000_00, (int) $loan->recovered_amount);
        $this->assertSame(4, (int) $loan->installments_left);
    }

    public function test_an_advance_that_has_not_started_is_left_alone(): void
    {
        $employee = $this->employee(['base_amount' => 26_000_00]);

        app(AdvanceService::class)->issue($employee, [
            'amount' => 5_000_00,
            'advanced_on' => '2026-09-10',
            // Not recovered until next month.
            'starts_on' => '2026-10-01',
        ]);

        $this->assertSame(0, (int) $this->newRun()->lines()->sole()->advance_recovered);
    }

    public function test_a_repayment_in_cash_closes_the_advance(): void
    {
        $employee = $this->employee(['base_amount' => 26_000_00]);
        $advances = app(AdvanceService::class);

        $advance = $advances->issue($employee, ['amount' => 5_000_00, 'advanced_on' => '2026-09-02']);

        $this->assertSame(5_000_00, $advances->repay($advance, 5_000_00, 'Paid back in cash'));

        $advance = $advance->fresh();
        $this->assertSame(Advance::STATUS_RECOVERED, $advance->status);
        $this->assertSame(0, $advance->outstanding());
        $this->assertSame('manual', $advance->deduction_history[0]['source']);

        // And payroll then has nothing to take.
        $this->assertSame(0, (int) $this->newRun()->lines()->sole()->advance_recovered);
    }

    public function test_a_written_off_advance_is_never_recovered(): void
    {
        $employee = $this->employee(['base_amount' => 26_000_00]);
        $advances = app(AdvanceService::class);

        $advance = $advances->issue($employee, ['amount' => 5_000_00, 'advanced_on' => '2026-09-02']);
        $advances->writeOff($advance, 'Goodwill');

        $this->assertSame(0, (int) $this->newRun()->lines()->sole()->advance_recovered);
    }

    /* ---- The payslip ------------------------------------------------------ */

    public function test_a_monthly_salary_is_prorated_by_the_days_actually_payable(): void
    {
        $e = $this->employee(['base_amount' => 26_000_00]);

        // 26 working days in the month: 24 present, 2 absent.
        foreach (range(1, 24) as $d) {
            $this->attendance($e, sprintf('2026-09-%02d', $d), Attendance::STATUS_PRESENT);
        }
        $this->attendance($e, '2026-09-25', Attendance::STATUS_ABSENT, 0);
        $this->attendance($e, '2026-09-26', Attendance::STATUS_ABSENT, 0);

        $line = $this->newRun()->lines()->sole();

        $this->assertSame(24.0, (float) $line->days_worked);
        $this->assertSame(2.0, (float) $line->days_absent);
        $this->assertSame(24_000_00, (int) $line->base_pay);
        $this->assertSame(1_000_00, (int) $line->base_rate);
    }

    public function test_a_mid_period_joiner_is_paid_for_the_days_worked(): void
    {
        $employee = $this->employee(['base_amount' => 26_000_00], [], 'Late Joiner');
        $employee->update(['joining_date' => '2026-09-20']);

        foreach (range(21, 25) as $d) {
            $this->attendance($employee, sprintf('2026-09-%02d', $d), Attendance::STATUS_PRESENT);
        }

        $line = $this->newRun()->lines()->sole();

        // 5 days at Rs 1,000 a day.
        $this->assertSame(5.0, (float) $line->days_worked);
        $this->assertSame(5_000_00, (int) $line->base_pay);
    }

    public function test_a_monthly_employee_with_no_attendance_is_paid_no_base(): void
    {
        $this->employee(['base_amount' => 26_000_00], [], 'No Show');

        $line = $this->newRun()->lines()->sole();

        $this->assertSame(0.0, (float) $line->days_worked);
        $this->assertSame(0, (int) $line->base_pay);
    }

    public function test_a_full_month_never_pays_more_than_the_monthly_salary(): void
    {
        $employee = $this->employee(['base_amount' => 26_000_00], [], 'Every Day');

        // 30 days worked against a 26-day month.
        foreach (range(1, 30) as $d) {
            $this->attendance($employee, sprintf('2026-09-%02d', $d), Attendance::STATUS_PRESENT);
        }

        $this->assertSame(26_000_00, (int) $this->newRun()->lines()->sole()->base_pay);
    }

    public function test_leave_and_days_off_are_paid_or_not_according_to_the_settings(): void
    {
        $e = $this->employee(['base_amount' => 26_000_00]);

        foreach (range(1, 24) as $d) {
            $this->attendance($e, sprintf('2026-09-%02d', $d), Attendance::STATUS_PRESENT);
        }
        $this->attendance($e, '2026-09-25', Attendance::STATUS_LEAVE, 0);
        $this->attendance($e, '2026-09-26', Attendance::STATUS_DAY_OFF, 0);

        // Both paid by default: a full month.
        $this->assertSame(26_000_00, (int) $this->newRun()->lines()->sole()->base_pay);

        PayrollSetting::forTenant($this->tenant->id)->update([
            'pay_leave_days' => false,
            'pay_day_off_days' => false,
        ]);

        $line = $this->newRun()->lines()->sole();

        $this->assertSame(24_000_00, (int) $line->base_pay);
        $this->assertSame(1.0, (float) $line->days_leave);
        $this->assertSame(1.0, (float) $line->days_off);
    }

    public function test_overtime_is_paid_at_the_hourly_rate_times_the_multiplier(): void
    {
        $e = $this->employee(['base_amount' => 26_000_00]);

        foreach (range(1, 26) as $d) {
            $this->attendance($e, sprintf('2026-09-%02d', $d), Attendance::STATUS_PRESENT, 8, $d === 1 ? 4 : 0);
        }

        $line = $this->newRun()->lines()->sole();

        // 26,000 / 26 days = 1,000 a day / 8 hours = 125 an hour.
        $this->assertSame(125_00, (int) $line->hourly_rate);
        // 4 hours at 1.5×.
        $this->assertSame(750_00, (int) $line->overtime_pay);
        $this->assertSame(26_750_00, (int) $line->gross_pay);
    }

    public function test_overtime_can_be_switched_off(): void
    {
        $e = $this->employee(['base_amount' => 26_000_00]);
        $this->attendance($e, '2026-09-01', Attendance::STATUS_PRESENT, 8, 4);

        PayrollSetting::forTenant($this->tenant->id)->update(['pay_overtime' => false]);

        $this->assertSame(0, (int) $this->newRun()->lines()->sole()->overtime_pay);
    }

    public function test_a_hybrid_payslip_adds_the_periods_commission_to_the_base(): void
    {
        $e = $this->employee([
            'salary_type' => 'hybrid', 'base_amount' => 26_000_00,
        ], [$this->rule('delivery', 'per_unit', 150_00)]);

        $this->fullMonth($e);
        $this->earn($e, 2_500_00, '2026-09-10');
        // Outside the period: must not be picked up.
        $this->earn($e, 9_000_00, '2026-08-10');

        $line = $this->newRun()->lines()->sole();

        $this->assertSame(2_500_00, (int) $line->commission_pay);
        $this->assertSame(28_500_00, (int) $line->gross_pay);
    }

    public function test_a_commission_only_payslip_is_topped_up_to_the_guarantee(): void
    {
        $e = $this->employee([
            'salary_type' => 'commission', 'base_amount' => 0, 'minimum_guaranteed' => 20_000_00,
        ], [$this->rule('delivery', 'per_unit', 150_00)]);

        $this->earn($e, 12_000_00, '2026-09-10');

        $line = $this->newRun()->lines()->sole();

        $this->assertSame(0, (int) $line->base_pay);
        $this->assertSame(12_000_00, (int) $line->commission_pay);
        $this->assertSame(8_000_00, (int) $line->minimum_topup);
        $this->assertSame(20_000_00, (int) $line->gross_pay);
    }

    public function test_approving_locks_the_run_recovers_advances_and_marks_commission_paid(): void
    {
        $e = $this->employee([
            'salary_type' => 'hybrid', 'base_amount' => 26_000_00,
        ], [$this->rule('delivery', 'per_unit', 150_00)]);

        $this->fullMonth($e);
        $this->earn($e, 2_000_00, '2026-09-10');

        Advance::create([
            'tenant_id' => $this->tenant->id, 'employee_id' => $e->id, 'amount' => 5_000_00,
            'recovered_amount' => 0, 'status' => Advance::STATUS_OUTSTANDING, 'advanced_on' => '2026-09-02',
        ]);

        $payroll = app(PayrollService::class);
        $run = $payroll->approve($this->newRun(), $this->user->id);
        $line = $run->lines()->sole();

        $this->assertTrue($run->isApproved());
        $this->assertSame(5_000_00, (int) $line->advance_recovered);
        $this->assertSame(23_000_00, (int) $line->net_pay);

        $this->assertSame(Advance::STATUS_RECOVERED, Advance::where('employee_id', $e->id)->sole()->status);

        $commission = Commission::where('employee_id', $e->id)->sole();
        $this->assertSame(Commission::STATUS_PAID, $commission->status);
        $this->assertSame((int) $line->id, (int) $commission->payroll_line_id);

        // Locked: no rebuilding, no approving twice.
        foreach (['calculate', 'approve'] as $method) {
            try {
                $payroll->{$method}($run->fresh());
                $this->fail("{$method}() should refuse an approved run.");
            } catch (\RuntimeException) {
                $this->assertTrue(true);
            }
        }
    }

    public function test_commission_paid_by_one_run_is_never_paid_again_by_the_next(): void
    {
        $e = $this->employee([
            'salary_type' => 'hybrid', 'base_amount' => 26_000_00,
        ], [$this->rule('delivery', 'per_unit', 150_00)]);

        $this->earn($e, 2_000_00, '2026-09-10');

        app(PayrollService::class)->approve($this->newRun(), $this->user->id);

        $this->assertSame(0, (int) $this->newRun()->lines()->sole()->commission_pay);
    }

    public function test_an_approved_run_can_be_marked_paid_but_a_draft_cannot(): void
    {
        $this->employee(['base_amount' => 26_000_00]);
        $payroll = app(PayrollService::class);

        $draft = $this->newRun();

        $failed = false;
        try {
            $payroll->markPaid($draft, $this->user->id);
        } catch (\RuntimeException) {
            $failed = true;
        }
        $this->assertTrue($failed, 'A draft run should not be markable as paid.');

        $paid = $payroll->markPaid($payroll->approve($draft->fresh(), $this->user->id), $this->user->id);

        $this->assertTrue($paid->isPaid());
        $this->assertNotNull($paid->paid_at);
    }

    /* ---- Helpers ---------------------------------------------------------- */

    protected function order(int $total, string $status = Order::STATUS_COMPLETED): Order
    {
        return Order::create([
            'tenant_id' => $this->tenant->id,
            'order_number' => Order::count() + 1,
            'order_type' => 'delivery',
            'status' => $status,
            // Who sold it. Everything but a delivery is credited through the
            // order's waiter or cashier, so the till user is always recorded.
            'cashier_id' => $this->user->id,
            'subtotal' => $total,
            'total' => $total,
            'completed_at' => $status === Order::STATUS_COMPLETED ? '2026-09-05 13:00:00' : null,
        ]);
    }

    /** One line on an order, from a menu item in the given category. */
    protected function item(Order $order, Category $category, int $lineTotal): OrderItem
    {
        $menuItem = MenuItem::create([
            'tenant_id' => $this->tenant->id,
            'category_id' => $category->id,
            'name' => $category->name.' item '.MenuItem::count(),
            'is_active' => true,
        ]);

        return OrderItem::create([
            'tenant_id' => $this->tenant->id,
            'order_id' => $order->id,
            'menu_item_id' => $menuItem->id,
            'name' => $menuItem->name,
            'unit_price' => $lineTotal,
            'quantity' => 1,
            'line_total' => $lineTotal,
            'is_voided' => false,
        ]);
    }

    /**
     * A run on the road. Its bill is open by default, so delivering leaves the
     * run unsettled and it can still fail afterwards; pass a completed order
     * for the settle-the-rider flow, where the bill was paid at the till first.
     */
    protected function delivery(Employee $employee, string $orderStatus = Order::STATUS_OPEN): Delivery
    {
        $rider = Rider::create([
            'tenant_id' => $this->tenant->id,
            'employee_id' => $employee->id,
            'name' => $employee->name,
            'is_active' => true,
        ]);

        return Delivery::create([
            'tenant_id' => $this->tenant->id,
            'order_id' => $this->order(1_200_00, $orderStatus)->id,
            'rider_id' => $rider->id,
            'business_date' => '2026-09-05',
            'status' => Delivery::STATUS_OUT,
        ]);
    }
}
