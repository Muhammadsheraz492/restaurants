<?php

namespace Tests\Feature;

use App\Models\Account;
use App\Models\Branch;
use App\Models\Customer;
use App\Models\CustomerPayment;
use App\Models\CustomerTransaction;
use App\Models\Category;
use App\Models\JournalEntry;
use App\Models\MenuItem;
use App\Models\MenuItemVariant;
use App\Models\Order;
use App\Models\PaymentMethod;
use App\Models\Tenant;
use App\Models\User;
use App\Services\CheckoutService;
use App\Services\CustomerAccountService;
use App\Services\CustomerLedgerService;
use App\Services\LedgerService;
use App\Services\OrderService;
use App\Services\TenantProvisioningService;
use App\Support\TenantContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

/**
 * The customer money trail: a bill on a tab -> a statement -> a receipt.
 *
 * These lock the rules the account side rests on:
 *
 *   1. a tab can be run by a customer attached at the till only while the
 *      charge fits the headroom left under their credit_limit — never on a
 *      bill with no customer, or on a closed account,
 *   2. an opening balance posts once, no matter how often the record is saved,
 *   3. a receipt clears the debt first and only then becomes a deposit, and
 *   4. what the customer subledger says is owed (or held) is exactly what the
 *      Accounts Receivable and Customer Advances control accounts say.
 *
 * If the last one breaks, a customer statement and the balance sheet start
 * telling different stories — the failure nobody notices until a corporate
 * client disputes their month-end invoice.
 */
class CustomerLedgerTest extends TestCase
{
    use RefreshDatabase;

    protected Tenant $tenant;

    protected User $user;

    protected Branch $branch;

    protected MenuItemVariant $variant;

    protected function setUp(): void
    {
        parent::setUp();

        // Kitchen tickets fire on a completed order; there is no broadcaster here.
        config(['broadcasting.default' => 'null']);

        $this->tenant = app(TenantProvisioningService::class)->provision([
            'name' => 'Tab Test Restaurant',
            'slug' => 'tab-test',
            'admin_name' => 'Admin',
            'admin_email' => 'admin@tab.test',
            'admin_password' => 'password',
        ]);

        app(TenantContext::class)->set($this->tenant->id);

        $this->user = User::where('tenant_id', $this->tenant->id)->firstOrFail();
        $this->branch = Branch::where('tenant_id', $this->tenant->id)->firstOrFail();

        $category = Category::firstOrCreate(['name' => 'Mains'], ['sort_order' => 0, 'is_active' => true]);
        $item = MenuItem::create([
            'tenant_id' => $this->tenant->id,
            'category_id' => $category->id,
            'name' => 'Karahi',
            'is_active' => true,
            'is_available' => true,
        ]);
        // Rs 100 a plate keeps the arithmetic in these tests readable.
        $this->variant = MenuItemVariant::create([
            'tenant_id' => $this->tenant->id,
            'menu_item_id' => $item->id,
            'name' => 'Regular',
            'price' => 100_00,
            'is_default' => true,
            'sort_order' => 0,
        ]);
    }

    /* ---- Helpers --------------------------------------------------------- */

    protected function customer(array $attributes = []): Customer
    {
        return Customer::create(array_merge([
            'tenant_id' => $this->tenant->id,
            'code' => Customer::nextCode(),
            'name' => 'Acme Offices',
            'phone' => '0300'.random_int(1000000, 9999999),
            'customer_group' => 'Corporate',
            'payment_terms_days' => 30,
            'credit_limit' => 5_000_00,
            'is_active' => true,
        ], $attributes));
    }

    /** One open bill for `$plates` plates of Rs 100. */
    protected function bill(Customer $customer, int $plates = 1): Order
    {
        $orders = app(OrderService::class);
        $order = $orders->open(['order_type' => 'dine_in', 'customer_id' => $customer->id]);
        $orders->syncItems($order, [[
            'variant_id' => $this->variant->id,
            'quantity' => $plates,
        ]]);

        return $order->fresh();
    }

    protected function onAccountMethod(): PaymentMethod
    {
        return PaymentMethod::where('code', CheckoutService::METHOD_ON_ACCOUNT)->firstOrFail();
    }

    /** Put a whole bill on the tab. Returns the completed order. */
    protected function chargeToAccount(Customer $customer, int $plates = 1): Order
    {
        $order = $this->bill($customer, $plates);
        $due = (int) app(\App\Services\BillCalculator::class)
            ->totals($order->activeItems()->get(), (int) $order->discount_total)['total'];

        return app(CheckoutService::class)->pay($order, [[
            'payment_method_id' => $this->onAccountMethod()->id,
            'amount' => $due,
        ]], $this->user->id);
    }

    protected function receive(Customer $customer, int $amount, array $extra = []): CustomerPayment
    {
        return app(CustomerAccountService::class)->receive($extra + [
            'customer_id' => $customer->id,
            'branch_id' => $this->branch->id,
            'amount' => $amount,
            'created_by' => $this->user->id,
        ]);
    }

    /** An account's balance in its own direction, in paisa. */
    protected function accountBalance(string $code): int
    {
        $account = Account::where('code', $code)->first();

        if (! $account) {
            return 0;
        }

        $totals = JournalEntry::where('account_id', $account->id)
            ->selectRaw('COALESCE(SUM(debit), 0) AS d, COALESCE(SUM(credit), 0) AS c')
            ->first();

        return $account->signedBalance((int) $totals->d, (int) $totals->c);
    }

    /**
     * The journal balances, and every customer's position is sitting in the
     * right control account.
     */
    protected function assertLedgerReconciles(): void
    {
        $totals = JournalEntry::selectRaw('COALESCE(SUM(debit), 0) AS d, COALESCE(SUM(credit), 0) AS c')->first();
        $this->assertSame((int) $totals->d, (int) $totals->c, 'The journal does not balance.');

        $owed = 0;
        $held = 0;

        Customer::all()->each(function (Customer $c) use (&$owed, &$held) {
            $balance = (int) $c->current_balance;
            $owed += max(0, $balance);
            $held += max(0, -$balance);
        });

        $this->assertSame($owed, $this->accountBalance(LedgerService::ACC_RECEIVABLES),
            'Accounts Receivable does not match the customer subledger.');
        $this->assertSame($held, $this->accountBalance(LedgerService::ACC_CUSTOMER_ADVANCE),
            'Customer Advances does not match the customer subledger.');
    }

    /* ---- Provisioning and the tender ------------------------------------- */

    public function test_provisioning_seeds_the_receivable_accounts_and_the_on_account_tender(): void
    {
        $receivables = Account::where('code', LedgerService::ACC_RECEIVABLES)->firstOrFail();
        $this->assertSame(Account::TYPE_ASSET, $receivables->type);
        $this->assertSame(Account::BALANCE_DEBIT, $receivables->normal_balance);
        $this->assertFalse($receivables->is_header);

        // Money we are holding for a customer is a liability, not income.
        $advances = Account::where('code', LedgerService::ACC_CUSTOMER_ADVANCE)->firstOrFail();
        $this->assertSame(Account::TYPE_LIABILITY, $advances->type);
        $this->assertSame(Account::BALANCE_CREDIT, $advances->normal_balance);

        // The till needs a tender that is a promise rather than money.
        $tender = $this->onAccountMethod();
        $this->assertFalse((bool) $tender->opens_drawer);
        $this->assertTrue((bool) $tender->is_active);
    }

    public function test_a_customer_gets_a_sequential_code(): void
    {
        $first = $this->customer();
        $second = $this->customer(['name' => 'Beta Ltd', 'code' => Customer::nextCode()]);

        $this->assertSame('CUS-00001', $first->code);
        $this->assertSame('CUS-00002', $second->code);
    }

    /* ---- Who may run a tab ---------------------------------------------- */

    public function test_a_zero_credit_limit_is_cash_only_at_the_till(): void
    {
        // Zero is where every phone number starts, and it is a real answer:
        // no tab at all. The till refuses the charge rather than letting the
        // account run past a ceiling it was never given.
        $customer = $this->customer(['credit_limit' => 0]);

        try {
            $this->chargeToAccount($customer);
            $this->fail('A cash-only account should not be able to run a tab.');
        } catch (ValidationException $e) {
            $this->assertStringContainsString('credit left', $e->getMessage());
        }

        $this->assertSame(0, (int) $customer->fresh()->current_balance);
        $this->assertLedgerReconciles();
    }

    public function test_a_bill_with_no_customer_cannot_go_on_account(): void
    {
        $orders = app(OrderService::class);
        $order = $orders->open(['order_type' => 'dine_in']);
        $orders->syncItems($order, [['variant_id' => $this->variant->id, 'quantity' => 1]]);
        $order->refresh();

        $this->expectExceptionMessage('Choose a customer');
        app(CheckoutService::class)->pay($order, [[
            'payment_method_id' => $this->onAccountMethod()->id,
            'amount' => (int) app(\App\Services\BillCalculator::class)
                ->totals($order->activeItems()->get(), 0)['total'],
        ]], $this->user->id);
    }

    public function test_a_bill_past_the_credit_limit_is_refused(): void
    {
        // Rs 250 on the book, and a Rs 300 bill: the till stops it rather than
        // letting the tab run past the ceiling.
        $customer = $this->customer(['credit_limit' => 250_00]);

        try {
            $this->chargeToAccount($customer, 3);
            $this->fail('A bill past the credit limit should be refused.');
        } catch (ValidationException $e) {
            $this->assertStringContainsString('credit left', $e->getMessage());
        }

        $this->assertSame(0, (int) $customer->fresh()->current_balance);
        $this->assertLedgerReconciles();
    }

    public function test_a_bill_that_fits_the_remaining_headroom_goes_through(): void
    {
        // Rs 500 limit, Rs 300 already owed, Rs 200 bill: exactly the headroom.
        $customer = $this->customer(['credit_limit' => 500_00]);
        $this->chargeToAccount($customer, 3);

        $this->chargeToAccount($customer, 2);

        $this->assertSame(500_00, (int) $customer->fresh()->current_balance);
        $this->assertFalse($customer->fresh()->hasExceededCreditLimit());
        $this->assertLedgerReconciles();
    }

    public function test_only_the_on_account_share_of_a_split_bill_counts_against_the_limit(): void
    {
        // A Rs 250 limit on a Rs 300 bill: the Rs 200 that lands on the tab
        // fits, so paying the rest in cash keeps the sale alive.
        $customer = $this->customer(['credit_limit' => 250_00]);
        $order = $this->bill($customer, 3);
        $cash = PaymentMethod::where('code', 'cash')->firstOrFail();

        app(CheckoutService::class)->pay($order, [
            ['payment_method_id' => $cash->id, 'amount' => 100_00],
            ['payment_method_id' => $this->onAccountMethod()->id, 'amount' => 200_00],
        ], $this->user->id);

        $this->assertSame(200_00, (int) $customer->fresh()->current_balance);
        $this->assertLedgerReconciles();
    }

    public function test_a_null_credit_limit_is_unlimited(): void
    {
        $customer = $this->customer(['credit_limit' => null]);

        $this->assertNull($customer->availableCredit());
        $this->assertFalse($customer->hasExceededCreditLimit());

        // Fifty plates — Rs 5,000, and still no ceiling on the book either.
        $this->chargeToAccount($customer, 50);

        $this->assertSame(5_000_00, (int) $customer->fresh()->current_balance);
        $this->assertFalse($customer->fresh()->hasExceededCreditLimit());
        $this->assertLedgerReconciles();
    }

    public function test_a_closed_account_cannot_be_charged(): void
    {
        $customer = $this->customer(['is_active' => false]);

        $this->expectExceptionMessage('account is closed');
        $this->chargeToAccount($customer);
    }

    /* ---- Charging a bill to the tab -------------------------------------- */

    public function test_a_bill_on_account_moves_the_tab_and_posts_the_sale(): void
    {
        $customer = $this->customer();
        $order = $this->chargeToAccount($customer, 2);

        $this->assertSame(Order::STATUS_COMPLETED, $order->status);
        $this->assertSame(200_00, (int) $customer->fresh()->current_balance);

        $row = CustomerTransaction::firstOrFail();
        $this->assertSame(CustomerTransaction::TYPE_DEBIT, $row->type);
        $this->assertSame(CustomerTransaction::EVENT_SALE, $row->event);
        $this->assertSame(200_00, (int) $row->amount);
        $this->assertSame(200_00, (int) $row->balance_after);
        $this->assertSame($order->id, $row->order_id);
        // The bill number, as text — a statement shows it, it never adds it up.
        $this->assertSame((string) $order->order_number, $row->reference);
        // Every statement row can be traced to the double entry behind it.
        $this->assertNotNull($row->journal_reference);

        // The whole bill reached the books as a receivable: nothing was paid in
        // money, so there is no till side to post. Dr Accounts Receivable / Cr
        // Sales — one order is ONE journal entry, whichever tenders actually
        // landed (see the split test below).
        $this->assertSame(200_00, $this->accountBalance(LedgerService::ACC_RECEIVABLES));
        $this->assertSame(200_00, $this->accountBalance(LedgerService::ACC_SALES));
        $this->assertSame(0, $this->accountBalance(LedgerService::ACC_CASH));
        $this->assertLedgerReconciles();
    }

    public function test_a_split_bill_only_puts_the_credit_half_on_the_tab(): void
    {
        $customer = $this->customer();
        $order = $this->bill($customer, 2);
        $due = (int) app(\App\Services\BillCalculator::class)
            ->totals($order->activeItems()->get(), 0)['total'];
        $cash = PaymentMethod::where('code', 'cash')->firstOrFail();

        // Half in cash, half on the tab.
        app(CheckoutService::class)->pay($order, [
            ['payment_method_id' => $cash->id, 'amount' => intdiv($due, 2), 'tendered' => intdiv($due, 2)],
            ['payment_method_id' => $this->onAccountMethod()->id, 'amount' => $due - intdiv($due, 2)],
        ], $this->user->id);

        $this->assertSame(100_00, (int) $customer->fresh()->current_balance);
        $this->assertSame(1, CustomerTransaction::count());

        // Only the credit half reached Accounts Receivable; the cash half is
        // money in the drawer, not a receivable. Each half is booked exactly
        // once — the till and the tab post separately, and the two of them
        // account for the whole Rs 200 bill between them.
        $this->assertSame(100_00, $this->accountBalance(LedgerService::ACC_RECEIVABLES));
        $this->assertSame(100_00, $this->accountBalance(LedgerService::ACC_CASH));
        $this->assertSame(200_00, $this->accountBalance(LedgerService::ACC_SALES));
        $this->assertLedgerReconciles();
    }

    public function test_a_fully_cash_bill_never_touches_the_tab(): void
    {
        $customer = $this->customer();
        $order = $this->bill($customer, 1);
        $due = (int) app(\App\Services\BillCalculator::class)
            ->totals($order->activeItems()->get(), 0)['total'];
        $cash = PaymentMethod::where('code', 'cash')->firstOrFail();

        app(CheckoutService::class)->pay($order, [
            ['payment_method_id' => $cash->id, 'amount' => $due, 'tendered' => $due],
        ], $this->user->id);

        $this->assertSame(0, (int) $customer->fresh()->current_balance);
        $this->assertSame(0, CustomerTransaction::count());

        // A bill settled in money still reaches the books: Dr Cash / Cr Sales,
        // with nothing raised against the customer. A cash sale is not a
        // receivable and must not post as one.
        $this->assertSame($due, $this->accountBalance(LedgerService::ACC_CASH));
        $this->assertSame($due, $this->accountBalance(LedgerService::ACC_SALES));
        $this->assertSame(0, $this->accountBalance(LedgerService::ACC_RECEIVABLES));
        $this->assertLedgerReconciles();
    }

    public function test_the_ingredients_of_a_sale_leave_inventory_as_cost_of_sales(): void
    {
        // Chicken at Rs 500 a kilo; one Rs 100 plate eats 200 g of it, which
        // is Rs 100 of food leaving the shelf.
        $kg = \App\Models\Unit::where('code', 'kg')->firstOrFail();
        $chicken = \App\Models\InventoryItem::create([
            'name' => 'Chicken',
            'sku' => 'CHK-TAB',
            'base_unit_id' => $kg->id,
            'cost_per_base_unit' => 500_00,
            'on_hand_base' => 0,
            'is_active' => true,
        ]);
        app(\App\Services\StockMovementService::class)->record(
            $chicken,
            \App\Models\StockMovement::TYPE_PURCHASE,
            1,
            ['unit_cost' => 500_00, 'reason' => 'GRN-1'],
        );

        \App\Models\Recipe::create([
            'recipeable_type' => \App\Models\MenuItemVariant::class,
            'recipeable_id' => $this->variant->id,
        ])->lines()->create([
            'inventory_item_id' => $chicken->id,
            'unit_id' => $kg->id,
            'quantity' => 0.2,
            'quantity_base' => 0.2,
            'waste_pct' => 0,
        ]);

        // Sell one plate for cash. The deduction listener runs synchronously
        // in tests, so by the time pay() returns the ingredients have left.
        $orders = app(OrderService::class);
        $order = $orders->open(['order_type' => 'takeaway']);
        $orders->syncItems($order, [['variant_id' => $this->variant->id, 'quantity' => 1]]);
        $due = (int) app(\App\Services\BillCalculator::class)
            ->totals($order->activeItems()->get(), 0)['total'];
        $cash = PaymentMethod::where('code', 'cash')->firstOrFail();

        app(CheckoutService::class)->pay($order, [
            ['payment_method_id' => $cash->id, 'amount' => $due, 'tendered' => $due],
        ], $this->user->id);

        $movement = \App\Models\StockMovement::where('type', \App\Models\StockMovement::TYPE_SALE)->firstOrFail();
        $this->assertSame(-0.2, (float) $movement->quantity_base);
        $this->assertSame(-10_000, (int) $movement->value);
        // The ledger row names the bill that ate the stock, so the movements
        // screen shows "Order 1001" rather than an anonymous line.
        $this->assertStringContainsString('Order ', (string) $movement->reason);
        // The deduction is booked: Dr Cost of Sales, Cr Inventory. Without
        // this the food left the shelf but stayed on the balance sheet, so
        // every plate sold looked like pure profit.
        $this->assertSame(10_000, $this->accountBalance('5100'));
        $inventory = JournalEntry::whereHas('account', fn ($q) => $q->where('code', LedgerService::ACC_INVENTORY))
            ->selectRaw('COALESCE(SUM(debit), 0) AS d, COALESCE(SUM(credit), 0) AS c')
            ->first();
        // Stock LEAVES on a sale, so the Inventory side of the entry is a
        // credit; the food only left the shelf once.
        $this->assertSame(0, (int) $inventory->d);
        $this->assertSame(10_000, (int) $inventory->c);
        $this->assertLedgerReconciles();
    }

    /* ---- Opening balances ------------------------------------------------ */

    public function test_an_opening_balance_posts_once_and_only_once(): void
    {
        $customer = $this->customer([
            'opening_balance' => 1_200_00,
            'opening_balance_date' => now()->subMonth()->toDateString(),
        ]);

        $accounts = app(CustomerAccountService::class);

        $first = $accounts->postOpeningBalance($customer, $this->user->id);
        $this->assertNotNull($first);
        $this->assertSame(CustomerTransaction::EVENT_OPENING_BALANCE, $first->event);
        $this->assertSame(1_200_00, (int) $customer->fresh()->current_balance);
        $this->assertNotNull($customer->fresh()->opening_balance_posted_at);

        // Saving the record again must never double the debt.
        $this->assertNull($accounts->postOpeningBalance($customer->fresh(), $this->user->id));
        $this->assertSame(1_200_00, (int) $customer->fresh()->current_balance);
        $this->assertSame(1, CustomerTransaction::count());
        $this->assertLedgerReconciles();
    }

    public function test_a_negative_opening_balance_opens_as_a_deposit_we_hold(): void
    {
        $customer = $this->customer([
            'opening_balance' => -500_00,
            'opening_balance_date' => now()->subMonth()->toDateString(),
        ]);

        $row = app(CustomerAccountService::class)->postOpeningBalance($customer, $this->user->id);

        $this->assertSame(CustomerTransaction::TYPE_CREDIT, $row->type);
        $this->assertSame(-500_00, (int) $customer->fresh()->current_balance);
        // It is a liability — their money, sitting with us.
        $this->assertSame(500_00, $this->accountBalance(LedgerService::ACC_CUSTOMER_ADVANCE));
        $this->assertSame(0, $this->accountBalance(LedgerService::ACC_RECEIVABLES));
        $this->assertLedgerReconciles();
    }

    /* ---- Receipts -------------------------------------------------------- */

    public function test_a_receipt_brings_the_tab_down(): void
    {
        $customer = $this->customer();
        $this->chargeToAccount($customer, 3);
        $this->assertSame(300_00, (int) $customer->fresh()->current_balance);

        $payment = $this->receive($customer, 120_00);

        $this->assertSame('CRCT-000001', $payment->number);
        $this->assertSame(180_00, (int) $customer->fresh()->current_balance);
        $this->assertSame(180_00, $this->accountBalance(LedgerService::ACC_RECEIVABLES));
        // Cash in hand went up by what was received.
        $this->assertSame(120_00, $this->accountBalance(LedgerService::ACC_CASH));
        $this->assertLedgerReconciles();
    }

    public function test_overpaying_clears_the_debt_first_and_the_rest_is_held_as_a_deposit(): void
    {
        $customer = $this->customer();
        $this->chargeToAccount($customer, 1);

        // Rs 250 against a Rs 100 tab: Rs 100 clears it, Rs 150 is theirs.
        $this->receive($customer, 250_00);

        $this->assertSame(-150_00, (int) $customer->fresh()->current_balance);
        $this->assertSame(0, $this->accountBalance(LedgerService::ACC_RECEIVABLES));
        $this->assertSame(150_00, $this->accountBalance(LedgerService::ACC_CUSTOMER_ADVANCE));

        // The statement says so in words, so a negative balance does not read
        // as a bug.
        $row = CustomerTransaction::where('event', CustomerTransaction::EVENT_PAYMENT)->firstOrFail();
        $this->assertStringContainsString('held as a deposit', (string) $row->note);
        $this->assertLedgerReconciles();
    }

    public function test_a_deposit_is_eaten_by_the_next_meal(): void
    {
        $customer = $this->customer();

        // They pay Rs 200 up front with nothing owed.
        $this->receive($customer, 200_00);
        $this->assertSame(-200_00, (int) $customer->fresh()->current_balance);
        $this->assertSame(200_00, $this->accountBalance(LedgerService::ACC_CUSTOMER_ADVANCE));

        // A Rs 300 meal: Rs 200 comes out of the deposit, Rs 100 is now owed.
        $this->chargeToAccount($customer, 3);

        $this->assertSame(100_00, (int) $customer->fresh()->current_balance);
        $this->assertSame(0, $this->accountBalance(LedgerService::ACC_CUSTOMER_ADVANCE));
        $this->assertSame(100_00, $this->accountBalance(LedgerService::ACC_RECEIVABLES));
        // The whole Rs 300 is still revenue, however it was funded.
        $this->assertSame(300_00, $this->accountBalance(LedgerService::ACC_SALES));
        $this->assertLedgerReconciles();
    }

    public function test_a_bank_receipt_lands_in_the_bank_rather_than_the_drawer(): void
    {
        $customer = $this->customer();
        $this->chargeToAccount($customer, 2);

        $this->receive($customer, 200_00, [
            'method' => CustomerPayment::METHOD_CHEQUE,
            'cheque_number' => '778812',
            'bank_name' => 'Meezan',
        ]);

        $this->assertSame(200_00, $this->accountBalance(LedgerService::ACC_BANK));
        $this->assertSame(0, $this->accountBalance(LedgerService::ACC_CASH));
        $this->assertLedgerReconciles();
    }

    public function test_a_reversed_receipt_puts_the_debt_back(): void
    {
        $customer = $this->customer();
        $this->chargeToAccount($customer, 2);
        $payment = $this->receive($customer, 200_00);
        $this->assertSame(0, (int) $customer->fresh()->current_balance);

        app(CustomerAccountService::class)->reverse($payment, $this->user->id, 'Cheque bounced');

        $this->assertSame(200_00, (int) $customer->fresh()->current_balance);
        $this->assertSame(200_00, $this->accountBalance(LedgerService::ACC_RECEIVABLES));
        $this->assertSame(0, $this->accountBalance(LedgerService::ACC_CASH));
        // The receipt itself stays as history.
        $this->assertNotNull($payment->fresh());

        try {
            app(CustomerAccountService::class)->reverse($payment, $this->user->id, 'Duplicate reversal');
            $this->fail('A customer receipt can only be reversed once.');
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString('already been reversed', $e->getMessage());
        }

        $this->assertNotNull($payment->fresh()->reversed_at);
        $this->assertSame(1, CustomerTransaction::where('source_type', $payment->getMorphClass())
            ->where('source_id', $payment->id)
            ->where('event', CustomerTransaction::EVENT_ADJUSTMENT)
            ->count());
        $this->assertLedgerReconciles();
    }

    public function test_a_receipt_of_nothing_is_refused(): void
    {
        $this->expectExceptionMessage('greater than zero');
        $this->receive($this->customer(), 0);
    }

    /* ---- The statement and the ageing ------------------------------------ */

    public function test_the_statement_opens_where_the_window_opens(): void
    {
        $customer = $this->customer();
        $ledger = app(CustomerLedgerService::class);

        // Last month: a Rs 400 charge, half settled.
        $ledger->debit($customer, [
            'event' => CustomerTransaction::EVENT_SALE,
            'amount' => 400_00,
            'transaction_date' => now()->subMonth()->toDateString(),
        ]);
        $ledger->credit($customer, [
            'event' => CustomerTransaction::EVENT_PAYMENT,
            'amount' => 200_00,
            'transaction_date' => now()->subMonth()->toDateString(),
        ]);
        // This month: another Rs 150.
        $ledger->debit($customer, [
            'event' => CustomerTransaction::EVENT_SALE,
            'amount' => 150_00,
            'transaction_date' => now()->toDateString(),
        ]);

        $full = $ledger->statement($customer);
        $this->assertSame(0, $full['opening']);
        $this->assertSame(350_00, $full['closing']);
        $this->assertCount(3, $full['rows']);

        // A window that starts today opens on what was already owed.
        $window = $ledger->statement($customer, now()->toDateString());
        $this->assertSame(200_00, $window['opening']);
        $this->assertSame(350_00, $window['closing']);
        $this->assertCount(1, $window['rows']);
        $this->assertSame(350_00, (int) $window['rows']->first()->getAttribute('running_balance'));

        // The cache and the rows agree.
        $this->assertSame(350_00, $ledger->balance($customer));
        $this->assertSame(350_00, (int) $customer->fresh()->current_balance);
    }

    public function test_rebuilding_repairs_a_stale_cached_balance(): void
    {
        $customer = $this->customer();
        $this->chargeToAccount($customer, 4);

        // Something reached in and broke the cache.
        $customer->forceFill(['current_balance' => 999_99])->save();

        $this->assertSame(400_00, app(CustomerLedgerService::class)->rebuild($customer->fresh()));
        $this->assertSame(400_00, (int) $customer->fresh()->current_balance);
    }

    public function test_ageing_counts_from_the_day_the_charge_fell_due(): void
    {
        // 30-day terms: a meal eaten 20 days ago is not overdue yet.
        $customer = $this->customer(['payment_terms_days' => 30]);
        $ledger = app(CustomerLedgerService::class);

        $ledger->debit($customer, [
            'event' => CustomerTransaction::EVENT_SALE,
            'amount' => 100_00,
            'transaction_date' => now()->subDays(20)->toDateString(),
        ]);

        $ageing = $ledger->ageing($customer->fresh());
        $this->assertSame(100_00, $ageing['current']);
        $this->assertSame(0, $ageing['d1_30']);
        $this->assertSame(100_00, $ageing['total']);

        // A meal eaten 50 days ago fell due 20 days ago.
        $ledger->debit($customer, [
            'event' => CustomerTransaction::EVENT_SALE,
            'amount' => 300_00,
            'transaction_date' => now()->subDays(50)->toDateString(),
        ]);

        $ageing = $ledger->ageing($customer->fresh());
        $this->assertSame(100_00, $ageing['current']);
        $this->assertSame(300_00, $ageing['d1_30']);
        $this->assertSame(400_00, $ageing['total']);
    }

    public function test_a_customer_in_credit_ages_to_nothing(): void
    {
        $customer = $this->customer();
        $this->receive($customer, 500_00);

        $ageing = app(CustomerLedgerService::class)->ageing($customer->fresh());

        $this->assertSame(0, $ageing['total']);
        $this->assertSame(0, $ageing['d90_plus']);
    }

    public function test_a_write_off_lets_them_off_without_touching_the_journal(): void
    {
        $customer = $this->customer();
        $this->chargeToAccount($customer, 2);
        $journalRows = JournalEntry::count();

        $row = app(CustomerAccountService::class)->adjust($customer, -50_00, 'Goodwill', $this->user->id);

        $this->assertSame(CustomerTransaction::EVENT_WRITE_OFF, $row->event);
        $this->assertSame(CustomerTransaction::TYPE_CREDIT, $row->type);
        $this->assertSame(150_00, (int) $customer->fresh()->current_balance);
        // Deliberate: which account carries a write-off is a decision the books
        // have not been asked to make, so nothing is posted.
        $this->assertSame($journalRows, JournalEntry::count());
    }

    /* ---- The API surface -------------------------------------------------- */

    protected function index(string $query = ''): array
    {
        return $this->actingAs($this->user, 'user')
            ->getJson('/api/v1/customers'.($query ? "?{$query}" : ''))
            ->assertOk()
            ->json();
    }

    public function test_the_index_counts_the_whole_book_while_the_table_shows_a_slice(): void
    {
        $owing = $this->customer(['name' => 'Acme Offices']);
        $this->chargeToAccount($owing, 3);

        $inCredit = $this->customer(['name' => 'Beta Ltd', 'code' => Customer::nextCode()]);
        $this->receive($inCredit, 150_00);

        // Cash-only, and switched off.
        $this->customer([
            'name' => 'Old Regular', 'code' => Customer::nextCode(),
            'credit_limit' => 0, 'is_active' => false,
        ]);

        $kpis = $this->index()['meta']['kpis'];

        $this->assertSame(3, $kpis['total']);
        $this->assertSame(2, $kpis['active']);
        $this->assertSame(2, $kpis['on_credit']);
        $this->assertSame(300_00, $kpis['receivable']);
        $this->assertSame(150_00, $kpis['deposits']);
        $this->assertSame(0, $kpis['over_limit']);

        // The KPI row describes the book even when the table is filtered down.
        $filtered = $this->index('balance=owing');
        $this->assertCount(1, $filtered['data']);
        $this->assertSame('Acme Offices', $filtered['data'][0]['name']);
        $this->assertSame(3, $filtered['meta']['kpis']['total']);

        $this->assertCount(1, $this->index('balance=credit')['data']);
        $this->assertCount(1, $this->index('status=inactive')['data']);
        $this->assertCount(1, $this->index('q=Beta')['data']);
    }

    public function test_the_index_flags_a_tab_that_has_gone_over_its_limit(): void
    {
        // Charged to the ceiling, then the ceiling was lowered.
        $customer = $this->customer(['credit_limit' => 500_00]);
        $this->chargeToAccount($customer, 4);
        $customer->update(['credit_limit' => 300_00]);

        $row = $this->index('balance=over_limit')['data'];

        $this->assertCount(1, $row);
        $this->assertTrue($row[0]['over_limit']);
        $this->assertSame(0, $row[0]['available_credit']);
        $this->assertSame(1, $this->index()['meta']['kpis']['over_limit']);
    }

    public function test_creating_a_customer_through_the_api_codes_them_and_posts_the_opening_balance(): void
    {
        $response = $this->actingAs($this->user, 'user')->postJson('/api/v1/customers', [
            'name' => 'Zenith Trading',
            'phone' => '03001112233',
            'customer_group' => 'Corporate',
            'payment_terms_days' => 15,
            'credit_limit' => 2_000_00,
            'opening_balance' => 750_00,
            'opening_balance_date' => now()->subWeek()->toDateString(),
        ])->assertCreated()->json('data');

        $this->assertSame('CUS-00001', $response['code']);
        $this->assertSame(750_00, $response['current_balance']);
        $this->assertTrue($response['opening_balance_locked']);
        $this->assertSame(1_250_00, $response['available_credit']);
        $this->assertSame(750_00, $this->accountBalance(LedgerService::ACC_RECEIVABLES));
        $this->assertLedgerReconciles();
    }

    public function test_an_opening_balance_cannot_start_the_account_over_its_credit_limit(): void
    {
        $this->actingAs($this->user, 'user')->postJson('/api/v1/customers', [
            'name' => 'Optimistic Diner',
            'phone' => '03004445566',
            'credit_limit' => 500_00,
            'opening_balance' => 1_500_00,
        ])->assertStatus(422)->assertJsonValidationErrors('opening_balance');

        $this->assertSame(0, Customer::count());
    }

    public function test_a_zero_credit_limit_leaves_no_room_for_an_opening_balance_but_a_deposit_is_still_fine(): void
    {
        // Zero is a real answer — no tab at all — so a debt cannot be carried in.
        $this->actingAs($this->user, 'user')->postJson('/api/v1/customers', [
            'name' => 'Cash Only Cafe',
            'phone' => '03005556677',
            'credit_limit' => 0,
            'opening_balance' => 100_00,
        ])->assertStatus(422)->assertJsonValidationErrors('opening_balance');

        // Money paid ahead is not a tab, so the ceiling does not apply to it.
        $this->actingAs($this->user, 'user')->postJson('/api/v1/customers', [
            'name' => 'Cash Only Cafe',
            'phone' => '03005556677',
            'credit_limit' => 0,
            'opening_balance' => -100_00,
        ])->assertCreated();
    }

    public function test_an_unlimited_credit_limit_has_no_ceiling_for_the_opening_balance_to_breach(): void
    {
        $data = $this->actingAs($this->user, 'user')->postJson('/api/v1/customers', [
            'name' => "The Owner's Own Tab",
            'phone' => '03006667788',
            'credit_limit' => null,
            'opening_balance' => 99_000_00,
        ])->assertCreated()->json('data');

        $this->assertNull($data['credit_limit']);
        $this->assertNull($data['available_credit']);
        $this->assertSame(99_000_00, $data['current_balance']);
        $this->assertLedgerReconciles();
    }

    public function test_a_posted_opening_balance_cannot_be_edited_away(): void
    {
        $customer = $this->customer([
            'opening_balance' => 400_00,
            'opening_balance_date' => now()->subWeek()->toDateString(),
        ]);
        app(CustomerAccountService::class)->postOpeningBalance($customer, $this->user->id);

        $data = $this->actingAs($this->user, 'user')
            ->putJson("/api/v1/customers/{$customer->id}", [
                'name' => 'Acme Offices',
                'opening_balance' => 9_999_00,
                'payment_terms_days' => 45,
            ])->assertOk()->json('data');

        // The editable field moved; the posted balance did not.
        $this->assertSame(45, $data['payment_terms_days']);
        $this->assertSame(400_00, $data['opening_balance']);
        $this->assertSame(400_00, $data['current_balance']);
        $this->assertSame(1, CustomerTransaction::count());
    }

    public function test_the_statement_endpoint_reads_as_debits_and_credits(): void
    {
        $customer = $this->customer();
        $this->chargeToAccount($customer, 3);
        $this->receive($customer, 100_00);

        $response = $this->actingAs($this->user, 'user')
            ->getJson("/api/v1/customers/{$customer->id}/statement")
            ->assertOk()->json();

        $this->assertCount(2, $response['data']);

        [$sale, $receipt] = $response['data'];
        $this->assertSame('Sale on account', $sale['event_label']);
        $this->assertSame(300_00, $sale['debit']);
        $this->assertSame(0, $sale['credit']);
        $this->assertSame(300_00, $sale['running_balance']);

        $this->assertSame('Receipt', $receipt['event_label']);
        $this->assertSame($this->branch->name, $receipt['branch']);
        $this->assertSame(100_00, $receipt['credit']);
        $this->assertSame(200_00, $receipt['running_balance']);

        $this->assertSame(0, $response['meta']['opening']);
        $this->assertSame(200_00, $response['meta']['closing']);
        $this->assertSame(300_00, $response['meta']['debit']);
        $this->assertSame(100_00, $response['meta']['credit']);

        // The event filter narrows the rows without breaking the meta.
        $filtered = $this->actingAs($this->user, 'user')
            ->getJson("/api/v1/customers/{$customer->id}/statement?event=payment")
            ->assertOk()->json();
        $this->assertCount(1, $filtered['data']);
        $this->assertSame(100_00, $filtered['meta']['credit']);
    }

    public function test_the_documents_endpoint_lists_the_bills_and_the_receipts(): void
    {
        $customer = $this->customer();
        $order = $this->chargeToAccount($customer, 2);
        $this->receive($customer, 50_00);

        $data = $this->actingAs($this->user, 'user')
            ->getJson("/api/v1/customers/{$customer->id}/documents")
            ->assertOk()->json('data');

        $this->assertCount(1, $data['orders']);
        $this->assertSame($order->id, $data['orders'][0]['id']);
        $this->assertSame(200_00, $data['orders'][0]['total']);

        $this->assertCount(1, $data['payments']);
        $this->assertSame('CRCT-000001', $data['payments'][0]['number']);
        $this->assertSame($this->branch->name, $data['payments'][0]['branch']);
    }

    public function test_a_receipt_can_be_taken_through_the_api(): void
    {
        $customer = $this->customer();
        $this->chargeToAccount($customer, 2);

        $data = $this->actingAs($this->user, 'user')->postJson('/api/v1/customer-payments', [
            'customer_id' => $customer->id,
            'amount' => 200_00,
            'method' => CustomerPayment::METHOD_BANK,
            'reference' => 'TT-9981',
        ])->assertCreated()->json('data');

        $this->assertSame('CRCT-000001', $data['number']);
        $this->assertSame($this->branch->name, $data['branch']);
        $this->assertSame(200_00, $data['amount']);
        $this->assertSame(0, (int) $customer->fresh()->current_balance);
        $this->assertLedgerReconciles();

        $list = $this->actingAs($this->user, 'user')
            ->getJson('/api/v1/customer-payments')->assertOk()->json();
        $this->assertCount(1, $list['data']);
        $this->assertSame($this->branch->name, $list['data'][0]['branch']);
        $this->assertSame(200_00, $list['meta']['kpis']['bank']);
        $this->assertSame(0, $list['meta']['kpis']['cash']);
    }

    public function test_a_customer_with_history_is_deactivated_rather_than_deleted(): void
    {
        $customer = $this->customer();
        $this->chargeToAccount($customer, 1);

        $this->actingAs($this->user, 'user')
            ->deleteJson("/api/v1/customers/{$customer->id}")
            ->assertOk();

        // Still on file — historical orders and statement rows point at them.
        $this->assertFalse((bool) $customer->fresh()->is_active);
    }

    public function test_an_untouched_customer_is_deleted_outright(): void
    {
        $customer = $this->customer();

        $this->actingAs($this->user, 'user')
            ->deleteJson("/api/v1/customers/{$customer->id}")
            ->assertOk();

        $this->assertNull($customer->fresh());
    }

    public function test_the_filters_endpoint_offers_only_groups_that_exist(): void
    {
        $this->customer(['customer_group' => 'Corporate']);
        $this->customer(['name' => 'Staff Meal', 'code' => Customer::nextCode(), 'customer_group' => 'Staff']);
        $this->customer(['name' => 'Walk-in', 'code' => Customer::nextCode(), 'customer_group' => null]);

        $data = $this->actingAs($this->user, 'user')
            ->getJson('/api/v1/customers/filters')->assertOk()->json('data');

        $this->assertSame(['Corporate', 'Staff'], $data['groups']);
        $this->assertContains(CustomerPayment::METHOD_CHEQUE, $data['methods']);
    }

    /* ---- The receipt ----------------------------------------------------- */

    /** The receipt's rows as label => value, for the lines that carry money. */
    protected function receiptRows(Order $order): array
    {
        $rows = [];
        foreach (app(\App\Services\PrintingService::class)->receiptDirectives($order) as $d) {
            if ($d['kind'] === 'row') {
                $rows[trim($d['left'])] = $d['right'];
            } elseif ($d['kind'] === 'text' && str_starts_with($d['text'], '***')) {
                $rows['status'] = trim($d['text'], '* ');
            }
        }

        return $rows;
    }

    public function test_the_receipt_shows_the_customer_what_was_received_and_the_change(): void
    {
        $customer = $this->customer(['name' => 'Sana Khan', 'phone' => '03001234567']);
        $order = $this->bill($customer, 2);
        $cash = PaymentMethod::where('code', 'cash')->firstOrFail();

        // Rs 200 owed, a Rs 500 note handed over.
        $order = app(CheckoutService::class)->pay($order, [[
            'payment_method_id' => $cash->id,
            'amount' => 200_00,
            'tendered' => 500_00,
            'change' => 300_00,
        ]], $this->user->id);

        $rows = $this->receiptRows($order);

        $this->assertSame('Sana Khan', $rows['Customer']);
        // The guest's contact details are deliberately NOT printed on the
        // receipt — the name is enough, and the paper is read by strangers.
        $this->assertArrayNotHasKey('Phone', $rows);
        $this->assertArrayNotHasKey('Address', $rows);
        $this->assertSame('Dine-in', $rows['Type']);
        $this->assertSame('Rs 200.00', $rows['Cash']);
        $this->assertSame('Rs 500.00', $rows['Received']);
        $this->assertSame('Rs 300.00', $rows['Change']);
        $this->assertSame('Rs 200.00', $rows['Total Paid']);
        $this->assertSame('PAID', $rows['status']);
        $this->assertArrayNotHasKey('Previous Balance', $rows);
    }

    public function test_the_receipt_shows_the_tab_when_part_of_the_bill_goes_on_account(): void
    {
        $customer = $this->customer();
        // Rs 100 already on the book from an earlier visit.
        $this->chargeToAccount($customer, 1);

        $order = $this->bill($customer, 3);
        $cash = PaymentMethod::where('code', 'cash')->firstOrFail();

        // Rs 300 owed: Rs 120 in cash, the Rs 180 rest on the tab.
        $order = app(CheckoutService::class)->pay($order, [
            ['payment_method_id' => $cash->id, 'amount' => 120_00, 'tendered' => 120_00, 'change' => 0],
            ['payment_method_id' => $this->onAccountMethod()->id, 'amount' => 180_00],
        ], $this->user->id);

        $rows = $this->receiptRows($order->fresh());

        $this->assertSame('Rs 120.00', $rows['Cash']);
        $this->assertSame('Rs 120.00', $rows['Total Paid']);
        $this->assertSame('Rs 180.00', $rows['On Credit']);
        $this->assertArrayNotHasKey('Received', $rows, 'exact cash is not repeated as "received"');
        $this->assertArrayNotHasKey('Change', $rows);
        $this->assertSame('PARTIAL', $rows['status']);

        $this->assertSame('Rs 100.00', $rows['Previous Balance']);
        $this->assertSame('Rs 180.00', $rows['This Sale Credit']);
        $this->assertSame('Rs 280.00', $rows['Total Outstanding']);
    }
}
