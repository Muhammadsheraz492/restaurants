<?php

namespace Tests\Feature;

use App\Models\Account;
use App\Models\Branch;
use App\Models\CashMovement;
use App\Models\JournalEntry;
use App\Models\RegisterSession;
use App\Models\User;
use App\Services\CashMovementService;
use App\Services\LedgerService;
use App\Services\RegisterSessionService;
use App\Services\TenantProvisioningService;
use App\Support\TenantContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * A drawer's cash in, pay-outs and closing shortage are money too: once the
 * drawer closes, the books must hold every rupee of it and Petty Cash must
 * come back to zero.
 */
class RegisterCloseLedgerTest extends TestCase
{
    use RefreshDatabase;

    protected User $user;

    protected RegisterSession $session;

    protected function setUp(): void
    {
        parent::setUp();

        $tenant = app(TenantProvisioningService::class)->provision([
            'name' => 'Drawer Test Restaurant',
            'slug' => 'drawer-test',
            'admin_name' => 'Admin',
            'admin_email' => 'admin@drawer.test',
            'admin_password' => 'password',
        ]);

        app(TenantContext::class)->set($tenant->id);

        $this->user = User::where('tenant_id', $tenant->id)->firstOrFail();
        $branch = Branch::where('tenant_id', $tenant->id)->firstOrFail();

        // A Rs 5,000 float, counted and taken up by the cashier.
        $this->session = RegisterSession::create([
            'tenant_id' => $tenant->id,
            'branch_id' => $branch->id,
            'cashier_id' => $this->user->id,
            'opened_by' => $this->user->id,
            'business_date' => now()->toDateString(),
            'status' => RegisterSession::STATUS_OPEN,
            'opening_float' => 500_000,
            'counted_float' => 500_000,
            'opened_at' => now(),
        ]);
    }

    protected function balance(string $code): int
    {
        $account = Account::where('code', $code)->firstOrFail();

        return (int) JournalEntry::where('account_id', $account->id)->sum('debit')
            - (int) JournalEntry::where('account_id', $account->id)->sum('credit');
    }

    public function test_the_x_z_report_adds_up_line_by_line(): void
    {
        // QA's cashier drawer: Rs 3,000 issued, Rs 2,990 counted at the start.
        $this->session->update(['opening_float' => 300_000, 'counted_float' => 299_000, 'float_variance' => -1_000]);

        // One completed sale: Rs 1,000 of food, Rs 100 off, 16% tax added on
        // top of the Rs 900, a Rs 250 delivery fee — Rs 1,294 collected.
        \App\Models\Order::create([
            'tenant_id' => $this->session->tenant_id, 'branch_id' => $this->session->branch_id,
            'register_session_id' => $this->session->id, 'order_number' => 1001,
            'order_type' => 'delivery', 'status' => 'completed', 'cashier_id' => $this->user->id,
            'subtotal' => 100_000, 'discount_total' => 10_000, 'tax_total' => 14_400,
            'delivery_fee' => 25_000, 'rounding_adjustment' => 0, 'total' => 129_400,
            'completed_at' => now(),
        ]);

        $summary = app(RegisterSessionService::class)->summary($this->session->fresh());
        $o = $summary['orders'];

        $this->assertSame(100_000, $o['gross']);
        $this->assertSame(90_000, $o['net']);
        $this->assertSame(14_400, $o['tax_added']);
        $this->assertSame(
            $o['total'],
            $o['gross'] - $o['discount'] + $o['tax_added'] + $o['delivery_fees'] + $o['rounding'],
        );

        // The float line is the counted float — the same basis Expected uses —
        // so opening float + sales + in − out = expected, on paper.
        $c = $summary['cash'];
        $this->assertSame(299_000, $c['opening_float']);
        $this->assertSame(300_000, $c['issued_float']);
        $this->assertSame($c['expected'], $c['opening_float'] + $c['cash_sales'] + $c['cash_in'] - $c['cash_out']);
    }

    public function test_the_close_dialog_figures_add_up_to_the_expected_cash(): void
    {
        // Run 2: Rs 5,000 issued, Rs 4,990 counted, then Rs 500 in and Rs 200 out.
        $this->session->update(['opening_float' => 500_000, 'counted_float' => 499_000, 'float_variance' => -1_000]);
        $movements = app(CashMovementService::class);
        $movements->record($this->session->fresh(), CashMovement::TYPE_CASH_IN, 50_000, $this->user, null, 'Change top-up');
        $movements->record($this->session->fresh(), CashMovement::TYPE_PAYOUT, 20_000, $this->user, null, 'Ice');

        $row = $this->actingAs($this->user, 'user')
            ->getJson("/api/v1/register/sessions/{$this->session->id}")->assertOk()->json('data');

        $this->assertSame(500_000, $row['opening_float']);
        $this->assertSame(499_000, $row['counted_float']);
        $this->assertSame(50_000, $row['cash_in']);
        $this->assertSame(20_000, $row['cash_out']);
        $this->assertSame($row['expected_cash'], $row['counted_float'] + $row['cash_sales'] + $row['cash_in'] - $row['cash_out']);
    }

    public function test_a_pay_out_larger_than_the_drawer_holds_is_refused(): void
    {
        $movements = app(CashMovementService::class);

        // Rs 999,999 out of a drawer holding Rs 5,000.
        try {
            $movements->record($this->session, CashMovement::TYPE_PETTY_CASH_OUT, 99_999_900, $this->user, null, 'Typo');
            $this->fail('A pay-out bigger than the drawer was accepted.');
        } catch (\Illuminate\Validation\ValidationException $e) {
            $this->assertArrayHasKey('amount', $e->errors());
        }
        $this->assertSame(0, CashMovement::count());

        // Exactly what it holds is fine; cash in is never limited.
        $movements->record($this->session->fresh(), CashMovement::TYPE_PAYOUT, 500_000, $this->user, null, 'Everything');
        $movements->record($this->session->fresh(), CashMovement::TYPE_CASH_IN, 99_999_900, $this->user, null, 'Change');
        $this->assertSame(2, CashMovement::count());
    }

    public function test_drawer_movements_and_the_closing_shortage_reach_the_books(): void
    {
        $movements = app(CashMovementService::class);
        $movements->record($this->session, CashMovement::TYPE_CASH_IN, 50_000, $this->user, null, 'Change from the bank');
        $movements->record($this->session, CashMovement::TYPE_PAYOUT, 20_000, $this->user, null, 'Ice');

        // Expected 5,000 + 500 − 200 = 5,300; the manager counts 5,280.
        $closed = app(RegisterSessionService::class)->close($this->session->fresh(), $this->user, 528_000);
        $this->assertSame(-2_000, (int) $closed->variance);

        // Everything that went through the drawer is on the books, so Petty
        // Cash is square again once the drawer is closed.
        $this->assertSame(0, $this->balance(LedgerService::ACC_PETTY_CASH));
    }
}
