<?php

namespace Tests\Feature;

use App\Models\Branch;
use App\Models\Expense;
use App\Models\JournalEntry;
use App\Models\RegisterSession;
use App\Models\Tenant;
use App\Models\User;
use App\Services\LedgerService;
use App\Services\TenantProvisioningService;
use App\Support\TenantContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * The pay-later expense flow (mirrors the inventory-pos reference app).
 *
 * An expense recorded as CREDIT is unpaid: a draft that is not posted and has
 * not touched the ledger or the drawer. It can be edited or deleted while
 * unpaid, then settled through Pay — which chooses the real method, posts the
 * expense to the journal and locks it.
 */
class ExpenseCreditTest extends TestCase
{
    use RefreshDatabase;

    protected Tenant $tenant;

    protected User $user;

    protected function setUp(): void
    {
        parent::setUp();

        $this->tenant = app(TenantProvisioningService::class)->provision([
            'name' => 'Expense Test Restaurant',
            'slug' => 'expense-test',
            'admin_name' => 'Admin',
            'admin_email' => 'admin@expense.test',
            'admin_password' => 'password',
        ]);

        app(TenantContext::class)->set($this->tenant->id);

        $this->user = User::where('tenant_id', $this->tenant->id)->firstOrFail();
        Branch::where('tenant_id', $this->tenant->id)->firstOrFail();

        // Rs 100,000 of cash in hand to pay things with.
        app(LedgerService::class)->post([
            ['account_code' => '1110', 'debit' => self::OPENING_CASH],
            ['account_code' => '3100', 'credit' => self::OPENING_CASH],
        ], now()->toDateString());
    }

    protected const OPENING_CASH = 10_000_000;

    public function test_a_credit_expense_is_accrued_the_day_it_is_recorded(): void
    {
        $response = $this->actingAs($this->user, 'user')->postJson('/api/v1/accounting/expenses', [
            'amount' => 250_000,
            'paid_to' => 'K-Electric',
            'payment_method' => 'credit',
            'description' => 'Electricity bill',
        ]);

        $response->assertStatus(201);

        $expense = Expense::firstOrFail();
        $this->assertTrue($expense->isUnpaid());
        // No money moved…
        $this->assertNull($expense->cash_movement_id);
        $this->assertSame(self::OPENING_CASH, $this->balance('1110'));

        // …but the cost and the debt are both on the books: Dr expense · Cr
        // Accrued Expenses.
        $rows = JournalEntry::where('source_type', Expense::class)->where('source_id', $expense->id)->get();
        $this->assertSame(2, $rows->count());
        $this->assertSame(-250_000, $this->balance('2160'));
    }

    public function test_paying_an_accrued_expense_only_clears_the_debt(): void
    {
        $id = $this->actingAs($this->user, 'user')->postJson('/api/v1/accounting/expenses', [
            'amount' => 250_000, 'payment_method' => 'credit',
        ])->assertCreated()->json('data.id');

        $this->actingAs($this->user, 'user')->postJson("/api/v1/accounting/expenses/{$id}/pay", [
            'payment_method' => 'cash',
        ])->assertOk();

        // The expense was booked once, at accrual; paying moved the debt to cash.
        $this->assertSame(0, $this->balance('2160'));
        $this->assertSame(self::OPENING_CASH - 250_000, $this->balance('1110'));
        $this->assertSame(250_000, $this->expenseTotal());
    }

    public function test_editing_or_deleting_an_accrued_expense_rewrites_its_accrual(): void
    {
        $id = $this->actingAs($this->user, 'user')->postJson('/api/v1/accounting/expenses', [
            'amount' => 100_000, 'payment_method' => 'credit',
        ])->assertCreated()->json('data.id');

        $this->actingAs($this->user, 'user')->putJson("/api/v1/accounting/expenses/{$id}", [
            'amount' => 150_000,
        ])->assertOk();

        $this->assertSame(-150_000, $this->balance('2160'));
        $this->assertSame(150_000, $this->expenseTotal());

        $this->actingAs($this->user, 'user')->deleteJson("/api/v1/accounting/expenses/{$id}")->assertNoContent();

        $this->assertSame(0, $this->balance('2160'));
        $this->assertSame(0, $this->expenseTotal());
    }

    public function test_an_expense_cannot_be_dated_in_the_future(): void
    {
        $this->actingAs($this->user, 'user')->postJson('/api/v1/accounting/expenses', [
            'amount' => 10_000,
            'payment_method' => 'cash',
            'business_date' => '2031-01-01',
        ])->assertStatus(422)->assertJsonValidationErrors('business_date');

        $expense = $this->creditExpense(10_000);
        $this->actingAs($this->user, 'user')->putJson("/api/v1/accounting/expenses/{$expense->id}", [
            'amount' => 10_000,
            'business_date' => now()->addYear()->toDateString(),
        ])->assertStatus(422);

        $this->actingAs($this->user, 'user')->postJson('/api/v1/accounting/expenses', [
            'amount' => 10_000,
            'payment_method' => 'cash',
            'business_date' => now()->subDay()->toDateString(),
        ])->assertCreated();
    }

    public function test_a_cash_payout_beyond_cash_in_hand_needs_confirming(): void
    {
        $as = $this->actingAs($this->user, 'user');
        $tooMuch = self::OPENING_CASH + 100;

        $as->postJson('/api/v1/accounting/expenses', ['amount' => $tooMuch, 'payment_method' => 'cash'])
            ->assertStatus(422)
            ->assertJsonPath('code', 'cash_shortfall')
            ->assertJsonPath('cash_balance', self::OPENING_CASH);
        $this->assertSame(0, Expense::count());

        // The bank has its own overdraft; only Cash in Hand is checked.
        $as->postJson('/api/v1/accounting/expenses', ['amount' => $tooMuch, 'payment_method' => 'bank'])->assertCreated();

        // Paying an unpaid bill in cash is held to the same rule.
        $bill = $this->creditExpense($tooMuch);
        $as->postJson("/api/v1/accounting/expenses/{$bill->id}/pay", ['payment_method' => 'cash'])
            ->assertStatus(422)->assertJsonPath('code', 'cash_shortfall');
        $this->assertTrue($bill->fresh()->isUnpaid());

        // Someone who has looked at the balance can still go ahead.
        $as->postJson("/api/v1/accounting/expenses/{$bill->id}/pay", ['payment_method' => 'cash', 'confirm_overdraw' => true])->assertOk();
        $this->assertSame(-100, $this->balance('1110'));
    }

    /** Debit minus credit on one account, across the whole journal. */
    protected function balance(string $code): int
    {
        $rows = JournalEntry::whereHas('account', fn ($q) => $q->where('code', $code))->get();

        return (int) $rows->sum('debit') - (int) $rows->sum('credit');
    }

    /** Net debit on the expense side of every expense posting. */
    protected function expenseTotal(): int
    {
        return (int) JournalEntry::where('source_type', Expense::class)
            ->whereHas('account', fn ($q) => $q->where('type', 'expense'))
            ->get()
            ->sum(fn ($r) => (int) $r->debit - (int) $r->credit);
    }

    public function test_a_credit_expense_cannot_be_taken_from_the_drawer(): void
    {
        $this->actingAs($this->user, 'user')->postJson('/api/v1/accounting/expenses', [
            'amount' => 100_000,
            'payment_method' => 'credit',
            'from_drawer' => true,
        ])->assertStatus(422);

        $this->assertSame(0, Expense::count());
    }

    public function test_paying_an_unpaid_expense_posts_it_to_the_ledger(): void
    {
        $expense = $this->creditExpense(250_000);

        $response = $this->actingAs($this->user, 'user')->postJson("/api/v1/accounting/expenses/{$expense->id}/pay", [
            'payment_method' => 'cash',
        ]);

        $response->assertStatus(200);

        $expense->refresh();
        $this->assertFalse($expense->isUnpaid());
        $this->assertSame('cash', $expense->payment_method);

        // One balanced posting: Dr expense · Cr cash.
        $rows = JournalEntry::where('source_type', Expense::class)->where('source_id', $expense->id)->get();
        $this->assertSame(2, $rows->count());
        $this->assertSame((int) $rows->sum('debit'), (int) $rows->sum('credit'));
        $this->assertSame(250_000, (int) $rows->sum('debit'));

        // The cash side is what actually left.
        $cashCode = $rows->firstWhere('credit', '>', 0)->account->code;
        $this->assertSame('1110', $cashCode);
    }

    public function test_a_paid_expense_cannot_be_paid_again(): void
    {
        $expense = $this->creditExpense(100_000);

        $this->actingAs($this->user, 'user')->postJson("/api/v1/accounting/expenses/{$expense->id}/pay", [
            'payment_method' => 'bank',
        ])->assertStatus(200);

        $this->actingAs($this->user, 'user')->postJson("/api/v1/accounting/expenses/{$expense->id}/pay", [
            'payment_method' => 'cash',
        ])->assertStatus(422);

        $this->assertSame(2, JournalEntry::where('source_type', Expense::class)
            ->where('source_id', $expense->id)
            ->count());
    }

    public function test_repeated_pay_with_the_same_idempotency_key_is_replayed(): void
    {
        $expense = $this->creditExpense(100_000);
        $headers = ['Idempotency-Key' => 'expense-pay-1'];

        $this->actingAs($this->user, 'user')
            ->postJson("/api/v1/accounting/expenses/{$expense->id}/pay", ['payment_method' => 'cash'], $headers)
            ->assertOk();

        $this->actingAs($this->user, 'user')
            ->postJson("/api/v1/accounting/expenses/{$expense->id}/pay", ['payment_method' => 'cash'], $headers)
            ->assertOk()
            ->assertHeader('Idempotent-Replayed', 'true');

        $this->assertSame(2, JournalEntry::where('source_type', Expense::class)
            ->where('source_id', $expense->id)
            ->count());
    }

    public function test_paying_an_expense_from_the_drawer_credits_petty_cash(): void
    {
        $branch = Branch::where('tenant_id', $this->tenant->id)->firstOrFail();

        RegisterSession::create([
            'tenant_id' => $this->tenant->id,
            'branch_id' => $branch->id,
            'cashier_id' => $this->user->id,
            'opened_by' => $this->user->id,
            'business_date' => now()->toDateString(),
            'status' => RegisterSession::STATUS_OPEN,
            // Enough in the drawer to pay it: a pay-out larger than the drawer
            // holds is refused (POS-009).
            'opening_float' => 200_000,
            'opened_at' => now(),
        ]);

        $expense = $this->creditExpense(125_000);

        $this->actingAs($this->user, 'user')
            ->postJson("/api/v1/accounting/expenses/{$expense->id}/pay", [
                'payment_method' => 'cash',
                'from_drawer' => true,
            ])
            ->assertOk();

        $expense->refresh();
        $this->assertNotNull($expense->cash_movement_id);

        $credit = JournalEntry::where('source_type', Expense::class)
            ->where('source_id', $expense->id)
            ->where('credit', '>', 0)
            ->firstOrFail();

        $this->assertSame('1115', $credit->account->code);
    }

    public function test_an_unpaid_expense_is_editable_until_it_is_paid(): void
    {
        $expense = $this->creditExpense(100_000);

        $this->actingAs($this->user, 'user')->putJson("/api/v1/accounting/expenses/{$expense->id}", [
            'amount' => 150_000,
            'paid_to' => 'Edited payee',
            'business_date' => now()->toDateString(),
        ])->assertStatus(200);

        $expense->refresh();
        $this->assertSame(150_000, (int) $expense->amount);
        $this->assertSame('Edited payee', $expense->paid_to);
        $this->assertTrue($expense->isUnpaid());

        // Settle it, and the same edit is refused — paid is locked.
        $this->actingAs($this->user, 'user')->postJson("/api/v1/accounting/expenses/{$expense->id}/pay", [
            'payment_method' => 'cash',
        ])->assertStatus(200);

        $this->actingAs($this->user, 'user')->putJson("/api/v1/accounting/expenses/{$expense->id}", [
            'amount' => 200_000,
        ])->assertStatus(422);
    }

    public function test_an_unpaid_expense_can_be_deleted_but_a_paid_one_cannot(): void
    {
        $expense = $this->creditExpense(100_000);

        $this->actingAs($this->user, 'user')->deleteJson("/api/v1/accounting/expenses/{$expense->id}")
            ->assertStatus(204);

        $this->assertSame(0, Expense::count());

        $paid = $this->creditExpense(100_000);
        $this->actingAs($this->user, 'user')->postJson("/api/v1/accounting/expenses/{$paid->id}/pay", [
            'payment_method' => 'cheque',
        ])->assertStatus(200);

        $this->actingAs($this->user, 'user')->deleteJson("/api/v1/accounting/expenses/{$paid->id}")
            ->assertStatus(422);
        $this->assertSame(1, Expense::count());
    }

    public function test_a_cash_expense_still_posts_immediately(): void
    {
        $response = $this->actingAs($this->user, 'user')->postJson('/api/v1/accounting/expenses', [
            'amount' => 75_000,
            'paid_to' => 'Stationery shop',
            'payment_method' => 'cash',
        ]);

        $response->assertStatus(201);

        $expense = Expense::firstOrFail();
        $this->assertFalse($expense->isUnpaid());

        $rows = JournalEntry::where('source_type', Expense::class)->where('source_id', $expense->id)->get();
        $this->assertSame(2, $rows->count());
        $this->assertSame((int) $rows->sum('debit'), (int) $rows->sum('credit'));
    }

    public function test_the_list_flags_unpaid_and_paid_expenses(): void
    {
        $unpaid = $this->creditExpense(50_000);
        $this->actingAs($this->user, 'user')->postJson('/api/v1/accounting/expenses', [
            'amount' => 30_000,
            'payment_method' => 'cash',
        ])->assertStatus(201);

        $response = $this->actingAs($this->user, 'user')->getJson('/api/v1/accounting/expenses');
        $response->assertOk();

        $byId = collect($response->json('data'))->keyBy('id');
        $this->assertSame('unpaid', $byId[$unpaid->id]['status']);
        $this->assertSame('credit', $byId[$unpaid->id]['payment_method']);
        $this->assertContains('paid', collect($byId)->pluck('status'));
    }

    /* ---- Helpers --------------------------------------------------------- */

    protected function creditExpense(int $amount): Expense
    {
        return Expense::create([
            'branch_id' => $this->user->branch_id,
            'number' => 'EXP-TEST-'.str_pad((string) (Expense::max('id') + 1), 4, '0', STR_PAD_LEFT),
            'business_date' => now()->toDateString(),
            'amount' => $amount,
            'paid_to' => 'Test supplier',
            'payment_method' => Expense::METHOD_CREDIT,
            'created_by' => $this->user->id,
        ]);
    }
}
