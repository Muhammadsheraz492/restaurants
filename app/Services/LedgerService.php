<?php

namespace App\Services;

use App\Exceptions\CashShortfallException;
use App\Models\Account;
use App\Models\Advance;
use App\Models\Customer;
use App\Models\CustomerPayment;
use App\Models\Expense;
use App\Models\GoodsReceipt;
use App\Models\JournalEntry;
use App\Models\Order;
use App\Models\PayrollRun;
use App\Models\PurchaseReturn;
use App\Models\StockCount;
use App\Models\StockMovement;
use App\Models\Supplier;
use App\Models\SupplierPayment;
use Database\Seeders\ChartOfAccountsSeeder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use RuntimeException;

/**
 * Double-entry postings (req Phase 10).
 *
 * Every posting is a set of rows sharing one `reference`, and post() refuses
 * anything that does not balance — so a period always sums to zero across
 * debits and credits and the P&L can be trusted.
 *
 * Accounts are resolved by code out of the chart of accounts that
 * ChartOfAccountsSeeder lays down when a tenant is provisioned. A tenant that
 * predates the seeder, or a test that builds a tenant by hand, still works: the
 * account is created on demand from the seeder's own definition, so the code
 * and the seeded books can never drift apart.
 */
class LedgerService
{
    /* ---- The accounts the system posts to itself -------------------------- */

    public const ACC_CASH = '1110';
    /** Cash separately entrusted to an employee. */
    public const ACC_PETTY_CASH = '1115';
    public const ACC_BANK = '1120';
    /** Where received stock lands until it is sold. */
    public const ACC_INVENTORY = '1140';
    /** Sales tax paid to suppliers, reclaimable. */
    public const ACC_INPUT_TAX = '1170';
    public const ACC_SUPPLIER_ADVANCE = '1180';
    /** Money advanced to staff and not yet recovered — an asset, not an expense. */
    public const ACC_EMPLOYEE_ADVANCE = '1190';
    /** The control account behind every customer statement. */
    public const ACC_RECEIVABLES = '1130';
    /** The control account behind every supplier statement. */
    public const ACC_PAYABLES = '2110';
    public const ACC_WAGES_PAYABLE = '2120';
    public const ACC_ACCRUED_EXPENSES = '2160';
    /** Money held back from a payslip that is owed to somebody else. */
    public const ACC_PAYROLL_DEDUCTIONS = '2125';
    /** Sales tax charged to guests, owed onward. */
    public const ACC_OUTPUT_TAX = '2130';
    /** Money a customer has paid us that they have not eaten yet. */
    public const ACC_CUSTOMER_ADVANCE = '2180';
    public const ACC_OPENING_BALANCE_EQUITY = '3500';
    /** Where owner cash put INTO the restaurant lands. */
    public const ACC_OWNER_CAPITAL = '3100';
    /** The debit-normal equity account an owner's drawings are charged to. */
    public const ACC_OWNER_DRAWINGS = '3400';
    public const ACC_SALES = '4100';
    public const ACC_DELIVERY_INCOME = '4120';
    public const ACC_OTHER_INCOME = '4600';
    public const ACC_COGS = '5100';
    public const ACC_PURCHASE_RETURNS = '5200';
    /** Stock a count could not find. */
    public const ACC_INVENTORY_LOSS = '5500';
    /** Stock a count found more of than the books said. */
    public const ACC_INVENTORY_GAIN = '4700';
    public const ACC_PAYROLL = '6100';
    public const ACC_OPERATING_EXPENSE = '6350';
    /** Cash handed back to a guest out of the drawer. */
    public const ACC_SALES_RETURNS = '4300';
    /** Till shortages and overages found when a drawer closes. */
    public const ACC_CASH_OVER_SHORT = '7600';
    public const ACC_MISC_EXPENSE = '7500';

    /** Which account an expense lands on when its category names none. */
    protected const EXPENSE_BUCKET_ACCOUNTS = [
        'payroll' => self::ACC_PAYROLL,
        'rent' => '6200',
        'utilities' => '6210',
        'operating' => self::ACC_OPERATING_EXPENSE,
        'other' => self::ACC_MISC_EXPENSE,
    ];

    /** code => definition, flattened from the seeded chart of accounts. */
    protected static ?array $definitions = null;

    /**
     * Fetch one of the chart-of-accounts lines for the current tenant.
     *
     * Missing accounts are created from the seeder's definition rather than
     * invented, so a tenant provisioned before this code existed ends up with
     * the same name, type and normal balance as one seeded today.
     */
    public function account(string $code): Account
    {
        $existing = Account::where('code', $code)->first();

        if ($existing) {
            return $existing;
        }

        $definition = self::definitions()[$code] ?? null;

        if (! $definition) {
            throw new RuntimeException("Account {$code} is not part of the chart of accounts.");
        }

        return Account::create([
            'code' => $code,
            'name' => $definition['name'],
            'description' => $definition['description'] ?? null,
            'type' => $definition['type'],
            'subtype' => $definition['subtype'] ?? null,
            'normal_balance' => $definition['normal_balance'] ?? Account::defaultNormalBalance($definition['type']),
            'level' => $definition['level'],
            'is_header' => false,
            'is_system' => true,
            'is_cash' => $definition['is_cash'] ?? false,
            'is_bank_account' => $definition['is_bank_account'] ?? false,
            'is_active' => true,
        ]);
    }

    /**
     * Write one balanced posting.
     *
     * `$entryType` is the business label the journal screen shows — Purchase,
     * Expense, Payment. When a caller does not name one it is read off the
     * source document, so a posting is never left as an unhelpful "General"
     * just because the poster forgot to say what it was.
     *
     * @param  list<array{account_code:string, debit?:int, credit?:int, description?:string}>  $rows
     */
    public function post(
        array $rows,
        string $businessDate,
        ?Model $source = null,
        ?int $userId = null,
        ?int $branchId = null,
        ?string $entryType = null,
        ?string $reversalOf = null,
    ): string {
        // Drop rows that move nothing — callers build these from optional
        // amounts (tax, a variance) that are frequently zero.
        $rows = array_values(array_filter(
            $rows,
            fn ($r) => (int) ($r['debit'] ?? 0) !== 0 || (int) ($r['credit'] ?? 0) !== 0,
        ));

        $debits = array_sum(array_map(fn ($r) => (int) ($r['debit'] ?? 0), $rows));
        $credits = array_sum(array_map(fn ($r) => (int) ($r['credit'] ?? 0), $rows));

        if ($debits !== $credits) {
            throw new RuntimeException("Journal posting does not balance: debits {$debits} vs credits {$credits}.");
        }

        if ($debits === 0) {
            throw new RuntimeException('Nothing to post — the entry is zero on both sides.');
        }

        $reference = 'JE-'.Str::upper(Str::random(10));
        $entryType = $entryType ?: JournalEntry::typeForSource($source?->getMorphClass());

        foreach ($rows as $row) {
            $account = $this->account($row['account_code']);
            if ($account->is_header) {
                throw new RuntimeException("{$account->code} {$account->name} is a header account; post to one of the accounts under it.");
            }
        }

        DB::transaction(function () use ($rows, $businessDate, $source, $userId, $branchId, $reference, $entryType, $reversalOf) {
            foreach ($rows as $row) {
                JournalEntry::create([
                    'branch_id' => $branchId,
                    'account_id' => $this->account($row['account_code'])->id,
                    'business_date' => $businessDate,
                    'reference' => $reference,
                    'entry_type' => $entryType,
                    'reversal_of' => $reversalOf,
                    'description' => $row['description'] ?? null,
                    'debit' => (int) ($row['debit'] ?? 0),
                    'credit' => (int) ($row['credit'] ?? 0),
                    'source_type' => $source?->getMorphClass(),
                    'source_id' => $source?->getKey(),
                    'created_by' => $userId,
                ]);
            }
        });

        return $reference;
    }

    /**
     * Undo a document's postings by writing their mirror image.
     *
     * The journal is append-only — nothing is ever edited or deleted — so a
     * cancellation is a new balanced entry with the sides swapped. Because it
     * is built from the rows that were actually written, it reverses exactly
     * what happened even if the original posting logic has since changed.
     *
     * Returns null when the document never posted anything.
     */
    public function reverseFor(Model $source, string $businessDate, ?int $userId = null, ?string $description = null): ?string
    {
        $original = JournalEntry::with('account')
            ->where('source_type', $source->getMorphClass())
            ->where('source_id', $source->getKey())
            ->get();

        if ($original->isEmpty()) {
            return null;
        }

        return $this->reverseRows($original, $businessDate, $userId, $description, $source);
    }

    /**
     * Undo ONE posting — the rows sharing a reference — from the journal screen.
     *
     * Same rule as reverseFor: the mirror is built from what was actually
     * written, the original is left untouched but stamped `reversed_at`, and
     * the new posting points back at it with `reversal_of`. An entry can only
     * be undone once; the reversal itself can be undone in turn, which is how
     * a mistaken reversal is put right.
     */
    public function reverseReference(string $reference, ?string $businessDate = null, ?int $userId = null, ?string $description = null): string
    {
        $original = JournalEntry::with('account')->reference($reference)->get();

        if ($original->isEmpty()) {
            throw new RuntimeException("No journal entry found for {$reference}.");
        }

        if ($original->first()->isReversed()) {
            throw new RuntimeException("{$reference} has already been reversed.");
        }

        $entry = $original->first();
        if ($entry->source_type !== null || ! in_array($entry->entry_type, JournalEntry::REVERSIBLE_TYPES, true)) {
            throw new RuntimeException("{$reference} is a system posting and must be corrected from its source document.");
        }
        $originalDate = optional($entry->business_date)->toDateString();
        $businessDate = $businessDate ?: max(BusinessDayService::today(), $originalDate ?? '');

        return $this->reverseRows(
            $original,
            $businessDate,
            $userId,
            $description ?: "Reversal of {$reference}",
        );
    }

    /**
     * The mirror image of a set of posted rows, written as a new posting.
     *
     * @param  \Illuminate\Support\Collection<int, JournalEntry>  $original
     */
    protected function reverseRows($original, string $businessDate, ?int $userId, ?string $description, ?Model $source = null): ?string
    {
        $reference = $original->first()->reference;

        $rows = $original->map(fn (JournalEntry $e) => [
            'account_code' => $e->account?->code,
            // Swap the sides.
            'debit' => (int) $e->credit,
            'credit' => (int) $e->debit,
            'description' => $description ?: 'Reversal of '.$e->reference,
        ])->filter(fn ($r) => $r['account_code'] !== null)->values()->all();

        if ($rows === []) {
            return null;
        }

        return DB::transaction(function () use ($rows, $businessDate, $source, $userId, $original, $reference) {
            $mirror = $this->post(
                $rows,
                $businessDate,
                $source,
                $userId,
                $original->first()->branch_id,
                JournalEntry::TYPE_REVERSAL,
                $reference,
            );

            // The rows themselves are never edited away — this only records
            // that they have been undone, so the screen can say so and a
            // second reversal is refused. A document that posted more than
            // once has all of its postings marked, not just the first.
            JournalEntry::whereIn('reference', $original->pluck('reference')->unique()->all())
                ->update(['reversed_at' => now()]);

            return $mirror;
        });
    }

    /* ---- Purchasing ------------------------------------------------------- */

    /**
     * Money already sitting with a supplier before they were owed anything —
     * an advance. It is OUR asset, not a negative payable.
     *
     * `$balanceBefore` is the supplier's position before this event: positive
     * means we owed them, negative means they were holding our money.
     *
     * @return array{payable:int, advance:int} how much of `$amount` settles the
     *         debt, and how much becomes (or releases) a prepayment
     */
    protected function splitAgainstDebt(int $amount, int $balanceBefore): array
    {
        $owed = max(0, $balanceBefore);
        $payable = min($amount, $owed);

        return ['payable' => $payable, 'advance' => $amount - $payable];
    }

    /**
     * The mirror of splitAgainstDebt, for an event that INCREASES the debt: any
     * advance we are already holding is consumed first, and only the remainder
     * becomes a payable.
     *
     * @return array{payable:int, advance:int}
     */
    protected function splitAgainstAdvance(int $amount, int $balanceBefore): array
    {
        $advanceHeld = max(0, -$balanceBefore);
        $advance = min($amount, $advanceHeld);

        return ['payable' => $amount - $advance, 'advance' => $advance];
    }

    /**
     * Goods arrived: stock goes up, and we owe the supplier for it.
     *
     *   Dr Inventory              (net — what the stock actually cost)
     *   Dr Input Sales Tax        (the reclaimable tax, not a cost of stock)
     *     Cr Advance to Supplier  (whatever a prepayment already covers)
     *     Cr Accounts Payable     (the rest — what we now owe)
     *
     * This is the only moment a payable is raised: buying is always on credit,
     * and the money is settled later against the supplier's running balance.
     *
     * Sales tax is split out rather than capitalised into stock, or the food
     * cost percentage would be overstated by the GST rate on every purchase.
     *
     * When the supplier was holding an advance, that advance is consumed here
     * rather than leaving an asset and a liability standing against each other
     * on the balance sheet.
     */
    public function postGoodsReceipt(GoodsReceipt $receipt, int $balanceBefore = 0, ?int $userId = null): ?string
    {
        $total = (int) $receipt->total;

        if ($total === 0) {
            return null;
        }

        $label = "Goods received {$receipt->number}";
        $name = $receipt->supplier?->name ?: $label;
        $split = $this->splitAgainstAdvance($total, $balanceBefore);

        return $this->post(
            [
                ['account_code' => self::ACC_INVENTORY, 'debit' => (int) $receipt->subtotal, 'description' => $label],
                ['account_code' => self::ACC_INPUT_TAX, 'debit' => (int) $receipt->tax_total, 'description' => "Sales tax on {$receipt->number}"],
                ['account_code' => self::ACC_SUPPLIER_ADVANCE, 'credit' => $split['advance'], 'description' => "Advance applied — {$name}"],
                ['account_code' => self::ACC_PAYABLES, 'credit' => $split['payable'], 'description' => $name],
            ],
            $receipt->business_date?->toDateString() ?? $receipt->received_at->toDateString(),
            $receipt,
            $userId,
            $receipt->branch_id,
            JournalEntry::TYPE_PURCHASE,
        );
    }


    /**
     * Goods went back to the supplier: stock leaves, and the debt comes down.
     *
     *   Dr Accounts Payable      (as far as the debt goes)
     *   Dr Advance to Supplier   (anything beyond it)
     *     Cr Inventory           (net — the value that left, at receipt cost)
     *     Cr Input Sales Tax     (the reclaim, reversed)
     *
     * The debit side splits exactly as a payment's does. Returning against a
     * supplier who is already square does not create a negative payable — it
     * leaves them holding a credit, which is an asset we have a claim on.
     */
    public function postPurchaseReturn(PurchaseReturn $return, int $balanceBefore = 0, ?int $userId = null): ?string
    {
        $total = (int) $return->total;

        if ($total === 0) {
            return null;
        }

        $label = "Returned {$return->number}";
        $name = $return->supplier?->name ?: $label;
        $split = $this->splitAgainstDebt($total, $balanceBefore);

        return $this->post(
            [
                ['account_code' => self::ACC_PAYABLES, 'debit' => $split['payable'], 'description' => $name],
                ['account_code' => self::ACC_SUPPLIER_ADVANCE, 'debit' => $split['advance'], 'description' => "Credit held — {$name}"],
                ['account_code' => self::ACC_INVENTORY, 'credit' => (int) $return->subtotal, 'description' => $label],
                ['account_code' => self::ACC_INPUT_TAX, 'credit' => (int) $return->tax_total, 'description' => "Sales tax reversed on {$return->number}"],
            ],
            $return->business_date?->toDateString() ?? $return->returned_at->toDateString(),
            $return,
            $userId,
            $return->branch_id,
            JournalEntry::TYPE_PURCHASE_RETURN,
        );
    }

    /**
     * Paying a supplier.
     *
     *   Dr Accounts Payable      (as far as the debt goes)
     *   Dr Advance to Supplier   (anything beyond it)
     *     Cr Cash / Bank
     *
     * Paying more than is owed — a deposit before the delivery, a round figure
     * paid ahead — is a PREPAYMENT, which is an asset we hold a claim on. It
     * must not be booked as a negative payable: that understates both what the
     * business owns and what it owes, and a balance sheet with a negative
     * liability on it is simply wrong.
     */
    public function postSupplierPayment(SupplierPayment $payment, int $balanceBefore = 0, ?int $userId = null): string
    {
        $amount = (int) $payment->amount;
        $label = "Payment {$payment->number}".($payment->reference ? " ({$payment->reference})" : '');
        $name = $payment->supplier?->name ?: $label;
        $split = $this->splitAgainstDebt($amount, $balanceBefore);

        return $this->post(
            [
                ['account_code' => self::ACC_PAYABLES, 'debit' => $split['payable'], 'description' => $name],
                ['account_code' => self::ACC_SUPPLIER_ADVANCE, 'debit' => $split['advance'], 'description' => "Advance paid — {$name}"],
                ['account_code' => $this->cashAccountFor($payment->method), 'credit' => $amount, 'description' => $label],
            ],
            $payment->paid_at->toDateString(),
            $payment,
            $userId,
            $payment->branch_id,
            JournalEntry::TYPE_PAYMENT,
        );
    }

    /**
     * What stood between us and a supplier the day the system went live. The
     * other side is Opening Balance Equity — the position is real, but no
     * transaction in this system created it.
     *
     * A negative opening balance means we had already paid them ahead, so it
     * opens as a prepayment asset rather than a negative payable.
     */
    public function postSupplierOpeningBalance(Supplier $supplier, string $businessDate, ?int $userId = null, ?int $branchId = null): ?string
    {
        $amount = (int) $supplier->opening_balance;

        if ($amount === 0) {
            return null;
        }

        $label = "Opening balance — {$supplier->name}";

        $rows = $amount > 0
            ? [
                ['account_code' => self::ACC_OPENING_BALANCE_EQUITY, 'debit' => $amount, 'description' => $label],
                ['account_code' => self::ACC_PAYABLES, 'credit' => $amount, 'description' => $label],
            ]
            : [
                ['account_code' => self::ACC_SUPPLIER_ADVANCE, 'debit' => -$amount, 'description' => $label],
                ['account_code' => self::ACC_OPENING_BALANCE_EQUITY, 'credit' => -$amount, 'description' => $label],
            ];

        return $this->post($rows, $businessDate, $supplier, $userId, $branchId, JournalEntry::TYPE_OPENING);
    }

    /* ---- Customers -------------------------------------------------------- */

    /**
     * The WHOLE of a completed order in ONE balanced journal entry — whether
     * it was paid in money, put on a customer's tab, or both, and including
     * what the meal took off the shelf:
     *
     *   Dr Cash / Bank             (each money tender's account)
     *   Dr Accounts Receivable     (the part carried on a customer's tab)
     *   Dr Customer Advances       (a held deposit the tab ate into, if any)
     *   Dr Cost of Sales           (the ingredients the sale consumed)
     *     Cr Sales Revenue         (the whole bill, net of tax)
     *     Cr Output Sales Tax      (the tax charged on it, owed onward)
     *     Cr Inventory             (those ingredients leaving the shelf)
     *
     * A deposit already held is consumed FIRST (Cr-free on the receivable
     * side): a liability the restaurant owes back in food, discharged in food —
     * leaving it in place while raising a receivable would show the same money
     * as both owed to us and owed by us.
     *
     * Before this the money half, the credit half and each ingredient's cost
     * were separate entries against one order, so the journal read as a pile
     * of references for a single bill. One order is one entry now.
     *
     * @param  array<string, int>  $tenders  payment method code => money taken
     * @param  int  $onAccountAmount  the part put on the customer's tab
     * @param  int  $cogs  what the sale's ingredients cost, from the sale movements
     */
    public function postOrder(
        Order $order,
        array $tenders,
        int $moneyTax,
        int $onAccountAmount,
        int $onAccountTax,
        int $balanceBefore,
        int $cogs,
        ?int $userId = null,
        int $deliveryFee = 0,
    ): ?string {
        $order->loadMissing('registerSession');
        $paid = array_sum($tenders) + $onAccountAmount;

        if ($paid <= 0) {
            return null;
        }

        $tax = $moneyTax + $onAccountTax;
        $net = $paid - $tax;
        $label = "Order {$order->order_number}";
        $name = $order->customer?->name ?: ($order->customer_name ?: 'Account customer');
        $rows = [];

        // Money tenders, summed per account — a card and a wallet both reach
        // the bank, and the books care where money landed, not which terminal.
        $byAccount = [];

        foreach ($tenders as $code => $amount) {
            // Cash received while an employee's petty cash is active remains
            // accountable to that employee until the session is closed. Cash a
            // rider collects at the door (`cod`) is the same money on a detour:
            // it reaches the drawer when the rider settles, and the close hands
            // it on to Cash in Hand with the rest. Card, bank and other
            // electronic tenders continue directly to Bank.
            $account = in_array($code, ['cash', 'cod'], true) && $order->registerSession?->isOpen()
                ? self::ACC_PETTY_CASH
                : $this->cashAccountFor($code);
            $byAccount[$account] = ($byAccount[$account] ?? 0) + (int) $amount;
        }

        foreach ($byAccount as $account => $amount) {
            $rows[] = ['account_code' => $account, 'debit' => $amount, 'description' => $label];
        }

        // The part carried on the customer's tab raises a receivable; a held
        // deposit that the tab ate into is drawn down instead.
        if ($onAccountAmount > 0) {
            $split = $this->splitAgainstAdvanceHeld($onAccountAmount, $balanceBefore);

            if ($split['receivable'] > 0) {
                $rows[] = ['account_code' => self::ACC_RECEIVABLES, 'debit' => $split['receivable'], 'description' => "{$label} — {$name}"];
            }

            if ($split['advance'] > 0) {
                $rows[] = ['account_code' => self::ACC_CUSTOMER_ADVANCE, 'debit' => $split['advance'], 'description' => "Deposit applied — {$name}"];
            }
        }

        // The meal's ingredients left the shelf, so Cost of Sales faces the
        // Inventory credit in the same entry — one bill, one story.
        if ($cogs > 0) {
            $rows[] = ['account_code' => self::ACC_COGS, 'debit' => $cogs, 'description' => "Cost of sales — {$label}"];
            $rows[] = ['account_code' => self::ACC_INVENTORY, 'credit' => $cogs, 'description' => $label];
        }

        $delivery = max(0, min($deliveryFee, $net));
        // Rounding the bill to a payable figure is not food sold: kept apart,
        // Food Sales matches the net sales the reports show.
        $rounding = (int) $order->rounding_adjustment;
        $food = $net - $delivery - $rounding;
        if ($food > 0) {
            $rows[] = ['account_code' => self::ACC_SALES, 'credit' => $food, 'description' => $label];
        }
        if ($delivery > 0) {
            $rows[] = ['account_code' => self::ACC_DELIVERY_INCOME, 'credit' => $delivery, 'description' => "Delivery charge — {$label}"];
        }
        if ($rounding > 0) {
            $rows[] = ['account_code' => self::ACC_OTHER_INCOME, 'credit' => $rounding, 'description' => "Rounding — {$label}"];
        } elseif ($rounding < 0) {
            $rows[] = ['account_code' => self::ACC_OTHER_INCOME, 'debit' => -$rounding, 'description' => "Rounding — {$label}"];
        }

        if ($tax > 0) {
            $rows[] = ['account_code' => self::ACC_OUTPUT_TAX, 'credit' => $tax, 'description' => "Sales tax on {$order->order_number}"];
        }

        return $this->post(
            $rows,
            optional($order->completed_at)->toDateString() ?? BusinessDayService::today(),
            $order,
            $userId,
            $order->branch_id,
            JournalEntry::TYPE_SALES,
        );
    }
    /**
     * A customer settling their tab.
     *
     *   Dr Cash / Bank
     *     Cr Accounts Receivable           (as far as the debt goes)
     *     Cr Customer Advances & Deposits  (anything beyond it)
     *
     * Taking more than is owed — a deposit on a function booking, a round
     * figure paid ahead — is money the restaurant still owes back in food, so
     * it is a LIABILITY. It must not be booked as a negative receivable: that
     * overstates what the business is owed and puts a negative asset on the
     * balance sheet, which is simply wrong.
     */
    public function postCustomerReceipt(CustomerPayment $payment, int $balanceBefore = 0, ?int $userId = null): string
    {
        $amount = (int) $payment->amount;
        $label = "Receipt {$payment->number}".($payment->reference ? " ({$payment->reference})" : '');
        $name = $payment->customer?->name ?: ($payment->customer?->phone ?: $label);
        $split = $this->splitAgainstDebt($amount, $balanceBefore);

        return $this->post(
            [
                ['account_code' => $this->cashAccountFor($payment->method), 'debit' => $amount, 'description' => $label],
                ['account_code' => self::ACC_RECEIVABLES, 'credit' => $split['payable'], 'description' => $name],
                ['account_code' => self::ACC_CUSTOMER_ADVANCE, 'credit' => $split['advance'], 'description' => "Deposit received — {$name}"],
            ],
            $payment->received_at->toDateString(),
            $payment,
            $userId,
            $payment->branch_id,
            JournalEntry::TYPE_RECEIPT,
        );
    }

    /**
     * What a customer owed us the day the system went live. The other side is
     * Opening Balance Equity — the position is real, but no transaction in this
     * system created it.
     *
     * A negative opening balance means they had already paid ahead, so it opens
     * as a deposit liability rather than a negative receivable.
     */
    public function postCustomerOpeningBalance(Customer $customer, string $businessDate, ?int $userId = null, ?int $branchId = null): ?string
    {
        $amount = (int) $customer->opening_balance;

        if ($amount === 0) {
            return null;
        }

        $label = 'Opening balance — '.($customer->name ?: $customer->phone);

        $rows = $amount > 0
            ? [
                ['account_code' => self::ACC_RECEIVABLES, 'debit' => $amount, 'description' => $label],
                ['account_code' => self::ACC_OPENING_BALANCE_EQUITY, 'credit' => $amount, 'description' => $label],
            ]
            : [
                ['account_code' => self::ACC_OPENING_BALANCE_EQUITY, 'debit' => -$amount, 'description' => $label],
                ['account_code' => self::ACC_CUSTOMER_ADVANCE, 'credit' => -$amount, 'description' => $label],
            ];

        return $this->post($rows, $businessDate, $customer, $userId, $branchId, JournalEntry::TYPE_OPENING);
    }

    /**
     * How a new charge splits when the customer is already in credit: the
     * deposit we hold is eaten first, and only the remainder becomes a
     * receivable. The mirror of splitAgainstDebt, for the other direction.
     *
     * @return array{receivable:int, advance:int}
     */
    protected function splitAgainstAdvanceHeld(int $amount, int $balanceBefore): array
    {
        $held = max(0, -$balanceBefore);
        $advance = min($amount, $held);

        return ['receivable' => $amount - $advance, 'advance' => $advance];
    }


    public function postStockMovement(StockMovement $movement, ?int $userId = null): ?string
    {
        $accountCode = $movement->accountCode();
        $value = abs((int) $movement->value);

        if ($accountCode === null || $value === 0) {
            return null;
        }

        $item = $movement->inventoryItem?->name ?? 'stock';
        $label = StockMovement::label($movement->type)." — {$item}";
        $isOut = $movement->direction() === 'out';

        return $this->post(
            [
                ['account_code' => $isOut ? $accountCode : self::ACC_INVENTORY, 'debit' => $value, 'description' => $label],
                ['account_code' => $isOut ? self::ACC_INVENTORY : $accountCode, 'credit' => $value, 'description' => $movement->reason ?: $label],
            ],
            optional($movement->business_date)->toDateString() ?? BusinessDayService::today(),
            $movement,
            $userId,
            $movement->branch_id,
            JournalEntry::TYPE_INVENTORY,
        );
    }

    /**
     * A posted stock count, as ONE entry rather than one per line.
     *
     * A count finds both shortfalls and surpluses, and they are different
     * stories — stock that walked out is a loss, stock that turned up is a
     * windfall — so they are never netted into a single figure. Inventory
     * itself IS netted, because only the difference actually changed what is
     * on the shelf:
     *
     *   Dr Inventory Adjustment Loss  (everything that was missing)
     *     Cr Inventory Adjustment Gain (everything that was found)
     *   plus the net movement on Inventory, on whichever side it falls.
     */
    public function postStockCount(StockCount $count, ?int $userId = null): ?string
    {
        $lines = $count->lines()->get();

        // variance_value is signed: negative is missing stock, positive found.
        $shortfall = (int) $lines->where('variance_value', '<', 0)->sum(fn ($l) => abs((int) $l->variance_value));
        $surplus = (int) $lines->where('variance_value', '>', 0)->sum('variance_value');

        if ($shortfall === 0 && $surplus === 0) {
            return null;
        }

        $label = "Stock count {$count->number}";

        return $this->post(
            [
                ['account_code' => self::ACC_INVENTORY_LOSS, 'debit' => $shortfall, 'description' => "Stock missing — {$count->number}"],
                ['account_code' => self::ACC_INVENTORY_GAIN, 'credit' => $surplus, 'description' => "Stock found — {$count->number}"],
                ['account_code' => self::ACC_INVENTORY, 'debit' => max(0, $surplus - $shortfall), 'description' => $label],
                ['account_code' => self::ACC_INVENTORY, 'credit' => max(0, $shortfall - $surplus), 'description' => $label],
            ],
            optional($count->business_date)->toDateString() ?? BusinessDayService::today(),
            $count,
            $userId,
            $count->branch_id,
            JournalEntry::TYPE_INVENTORY,
        );
    }

    /* ---- Payroll and expenses --------------------------------------------- */

    /** Payroll: the cost is an expense, the unpaid net is a liability. */
    /**
     * Approving a run: the whole cost is an expense, and what is not paid out
     * is split by WHERE it went.
     *
     *   Dr Payroll expense          the gross cost of the period
     *     Cr Wages payable          what staff are owed
     *     Cr Advance to employee    what an advance took back (an asset going down)
     *     Cr Payroll deductions     what is held to pay somebody else
     *
     * Recovering an advance is not an expense — the money was already spent
     * when it was handed over — so it clears the asset instead.
     */
    public function postPayroll(PayrollRun $run, ?int $userId = null): string
    {
        $run->loadMissing('lines');

        $gross = (int) $run->gross_total;
        $net = (int) $run->net_total;
        $advances = (int) $run->lines->sum('advance_recovered');
        // Whatever is left over is ordinary withholding.
        $deductions = max(0, $gross - $net - $advances);

        $rows = [
            ['account_code' => self::ACC_PAYROLL, 'debit' => $gross, 'description' => "Payroll {$run->number}"],
            ['account_code' => self::ACC_WAGES_PAYABLE, 'credit' => $net, 'description' => "Net pay {$run->number}"],
            ['account_code' => self::ACC_EMPLOYEE_ADVANCE, 'credit' => $advances, 'description' => "Advances recovered {$run->number}"],
            ['account_code' => self::ACC_PAYROLL_DEDUCTIONS, 'credit' => $deductions, 'description' => "Deductions withheld {$run->number}"],
        ];

        return $this->post(
            $rows,
            $run->period_end->toDateString(),
            $run,
            $userId,
            $run->branch_id,
            JournalEntry::TYPE_PAYROLL,
        );
    }

    /**
     * Paying the run out: the debt to staff is settled with money.
     *
     *   Dr Wages payable
     *     Cr Cash / Bank
     */
    public function postPayrollPayment(PayrollRun $run, ?string $method = null, ?int $userId = null): string
    {
        $net = (int) $run->net_total;

        return $this->post(
            [
                ['account_code' => self::ACC_WAGES_PAYABLE, 'debit' => $net, 'description' => "Salaries paid {$run->number}"],
                ['account_code' => $this->cashAccountFor($method), 'credit' => $net, 'description' => "Payroll {$run->number}"],
            ],
            ($run->paid_at ?? now())->toDateString(),
            $run,
            $userId,
            $run->branch_id,
            JournalEntry::TYPE_PAYMENT,
        );
    }

    /**
     * Paying a run that was never accrued — the usual case for a restaurant
     * that pays in cash. One entry does the lot on the day the money leaves:
     *
     *   Dr Payroll expense          the gross cost
     *     Cr Advance to employee    what an advance took back
     *     Cr Payroll deductions     what is held to pay somebody else
     *     Cr Cash / Bank            what actually went out
     */
    public function postPayrollCash(PayrollRun $run, ?string $method = null, ?int $userId = null): string
    {
        $run->loadMissing('lines');

        $gross = (int) $run->gross_total;
        $net = (int) $run->net_total;
        $advances = (int) $run->lines->sum('advance_recovered');
        $deductions = max(0, $gross - $net - $advances);

        return $this->post(
            [
                ['account_code' => self::ACC_PAYROLL, 'debit' => $gross, 'description' => "Payroll {$run->number}"],
                ['account_code' => self::ACC_EMPLOYEE_ADVANCE, 'credit' => $advances, 'description' => "Advances recovered {$run->number}"],
                ['account_code' => self::ACC_PAYROLL_DEDUCTIONS, 'credit' => $deductions, 'description' => "Deductions withheld {$run->number}"],
                ['account_code' => $this->cashAccountFor($method), 'credit' => $net, 'description' => "Salaries paid {$run->number}"],
            ],
            ($run->paid_at ?? now())->toDateString(),
            $run,
            $userId,
            $run->branch_id,
            JournalEntry::TYPE_PAYROLL,
        );
    }

    /**
     * Handing an advance or a loan to somebody: money leaves, and the business
     * is owed it back.
     *
     *   Dr Advance to employee
     *     Cr Cash / Bank
     */
    public function postEmployeeAdvance(Advance $advance, ?string $method = null, ?int $userId = null): string
    {
        $advance->loadMissing('employee');
        $label = Advance::kindLabels()[$advance->kind] ?? 'Advance';

        return $this->post(
            [
                ['account_code' => self::ACC_EMPLOYEE_ADVANCE, 'debit' => (int) $advance->amount, 'description' => "{$label} {$advance->reference} — {$advance->employee?->name}"],
                ['account_code' => $this->cashAccountFor($method), 'credit' => (int) $advance->amount, 'description' => "{$label} {$advance->reference}"],
            ],
            $advance->advanced_on->toDateString(),
            $advance,
            $userId,
            $advance->branch_id ?? $advance->employee?->branch_id,
            JournalEntry::TYPE_PAYMENT,
        );
    }

    /**
     * They handed money back outside payroll: the asset clears, the till fills.
     *
     *   Dr Cash / Bank
     *     Cr Advance to employee
     */
    public function postEmployeeRepayment(Advance $advance, int $amount, ?string $method = null, ?int $userId = null): string
    {
        $advance->loadMissing('employee');

        return $this->post(
            [
                ['account_code' => $this->cashAccountFor($method), 'debit' => $amount, 'description' => "Repayment {$advance->reference}"],
                ['account_code' => self::ACC_EMPLOYEE_ADVANCE, 'credit' => $amount, 'description' => "Repayment {$advance->reference} — {$advance->employee?->name}"],
            ],
            BusinessDayService::today(),
            $advance,
            $userId,
            $advance->branch_id ?? $advance->employee?->branch_id,
            JournalEntry::TYPE_RECEIPT,
        );
    }

    /**
     * Giving up on getting it back: what is left stops being an asset and
     * becomes a staff cost.
     *
     *   Dr Payroll expense
     *     Cr Advance to employee
     */
    public function postEmployeeAdvanceWriteOff(Advance $advance, int $amount, ?int $userId = null): string
    {
        $advance->loadMissing('employee');

        return $this->post(
            [
                ['account_code' => self::ACC_PAYROLL, 'debit' => $amount, 'description' => "Written off {$advance->reference} — {$advance->employee?->name}"],
                ['account_code' => self::ACC_EMPLOYEE_ADVANCE, 'credit' => $amount, 'description' => "Written off {$advance->reference}"],
            ],
            BusinessDayService::today(),
            $advance,
            $userId,
            $advance->branch_id ?? $advance->employee?->branch_id,
            JournalEntry::TYPE_ADJUSTMENT,
        );
    }

    /** An expense: cost debited to its category's account, payment source credited. */
    public function postExpense(Expense $expense, ?int $userId = null): string
    {
        $expense->loadMissing('category.account');

        return $this->post(
            [
                ['account_code' => $this->expenseAccountCode($expense), 'debit' => (int) $expense->amount, 'description' => $expense->description ?: $expense->number],
                ['account_code' => $this->expensePaymentAccountCode($expense), 'credit' => (int) $expense->amount, 'description' => 'Paid '.($expense->paid_to ?: '')],
            ],
            $expense->business_date->toDateString(),
            $expense,
            $userId,
            $expense->branch_id,
            JournalEntry::TYPE_EXPENSE,
        );
    }
    public function accrueExpense(Expense $expense, ?int $userId = null): string
    {
        $expense->loadMissing('category.account');

        return $this->post(
            [
                ['account_code' => $this->expenseAccountCode($expense), 'debit' => (int) $expense->amount, 'description' => $expense->description ?: $expense->number],
                ['account_code' => self::ACC_ACCRUED_EXPENSES, 'credit' => (int) $expense->amount, 'description' => 'Owed '.($expense->paid_to ?: '')],
            ],
            $expense->business_date->toDateString(),
            $expense,
            $userId,
            $expense->branch_id,
            JournalEntry::TYPE_EXPENSE,
        );
    }

    public function expenseAccrualReference(Expense $expense): ?string
    {
        return JournalEntry::query()
            ->where('source_type', $expense->getMorphClass())
            ->where('source_id', $expense->getKey())
            ->where('entry_type', JournalEntry::TYPE_EXPENSE)
            ->whereNull('reversed_at')
            ->where('credit', '>', 0)
            ->whereHas('account', fn ($q) => $q->where('code', self::ACC_ACCRUED_EXPENSES))
            ->value('reference');
    }

    public function settleExpense(Expense $expense, string $paidOn, ?int $userId = null): string
    {
        if ($this->expenseAccrualReference($expense) === null) {
            return $this->postExpense($expense, $userId);
        }

        return $this->post(
            [
                ['account_code' => self::ACC_ACCRUED_EXPENSES, 'debit' => (int) $expense->amount, 'description' => $expense->number],
                ['account_code' => $this->expensePaymentAccountCode($expense), 'credit' => (int) $expense->amount, 'description' => 'Paid '.($expense->paid_to ?: '')],
            ],
            $paidOn,
            $expense,
            $userId,
            $expense->branch_id,
            JournalEntry::TYPE_PAYMENT,
        );
    }

    /** Undo an unpaid expense's accrual — it is being edited or deleted. */
    public function reverseExpenseAccrual(Expense $expense, ?int $userId = null, ?string $description = null): ?string
    {
        $reference = $this->expenseAccrualReference($expense);

        if ($reference === null) {
            return null;
        }

        // Written against the expense itself, so its own history shows the
        // accrual and its undoing side by side.
        return $this->reverseRows(
            JournalEntry::with('account')->reference($reference)->get(),
            $expense->business_date->toDateString(),
            $userId,
            $description ?: "Reversal of {$reference}",
            $expense,
        );
    }

    /** Cash taken from an open drawer leaves Petty Cash, not Cash in Hand. */
    public function expensePaymentAccountCode(Expense $expense): string
    {
        return $expense->cash_movement_id !== null
            ? self::ACC_PETTY_CASH
            : $this->cashAccountFor($expense->payment_method);
    }

    /**
     * Which account this expense is debited to. The category's own account
     * wins; failing that the bucket decides, so an expense always lands
     * somewhere sensible even on a category nobody configured.
     */
    public function expenseAccountCode(Expense $expense): string
    {
        if ($code = $expense->category?->account?->code) {
            return $code;
        }

        return self::EXPENSE_BUCKET_ACCOUNTS[$expense->category?->bucket ?? 'other']
            ?? self::ACC_MISC_EXPENSE;
    }

    /** What the books say is in Cash in Hand right now. */
    public function cashInHand(): int
    {
        return (int) JournalEntry::query()
            ->whereHas('account', fn ($q) => $q->where('code', self::ACC_CASH))
            ->selectRaw('COALESCE(SUM(debit), 0) - COALESCE(SUM(credit), 0) as balance')
            ->value('balance');
    }
    public function assertCashCovers(string $accountCode, int $amount, bool $confirmed = false, ?int $userId = null, string $what = 'cash payout'): void
    {
        if ($accountCode !== self::ACC_CASH || $amount <= 0) {
            return;
        }

        $balance = $this->cashInHand();

        if ($amount <= $balance) {
            return;
        }

        if (! $confirmed) {
            throw new CashShortfallException($amount, $balance);
        }

        Log::warning('Cash payout confirmed beyond Cash in Hand', [
            'what' => $what,
            'amount' => $amount,
            'cash_in_hand' => $balance,
            'user_id' => $userId,
        ]);
    }

    /** Cash left the till, or the bank. Cheques clear the bank. */
    public function cashAccountFor(?string $method): string
    {
        // `cod` (cash a rider collected) is Cash in Hand too — it is not in the
        // drawer yet, but it is the restaurant's cash.
        return in_array($method, ['bank', 'cheque', 'card', 'transfer', 'wallet', 'online'], true)
            ? self::ACC_BANK
            : self::ACC_CASH;
    }

    /* ---- Reporting -------------------------------------------------------- */

    /**
     * Trial balance for a period: every account with its movement. Used by the
     * P&L summary and as the proof that postings balance.
     */
    public function trialBalance(string $from, string $to)
    {
        return $this->summarize(
            JournalEntry::whereBetween('business_date', [$from, $to]),
        );
    }

    /**
     * Trial balance across everything posted on or before a date — the "as of"
     * figure the Balance Sheet and the Trial Balance report both start from.
     */
    public function trialBalanceAsOf(string $date)
    {
        return $this->summarize(
            JournalEntry::where('business_date', '<=', $date),
        );
    }

    /**
     * One row per account: the summed movement, and the movement signed so a
     * credit-normal account reads positive when it is in credit.
     *
     * The summing happens in the DATABASE — a year of postings is millions of
     * rows, and pulling them into PHP to add them up would fall over long
     * before the books did.
     *
     * @param  \Illuminate\Database\Eloquent\Builder  $query
     */
    protected function summarize($query)
    {
        // toBase(), not getQuery() — the tenant global scope has to be applied
        // before the query drops to the base builder, or the sums would run
        // across every tenant in the database.
        $totals = $query
            ->toBase()
            ->select('account_id')
            ->selectRaw('SUM(debit) as debit_total')
            ->selectRaw('SUM(credit) as credit_total')
            ->groupBy('account_id')
            ->get();

        $accounts = Account::whereIn('id', $totals->pluck('account_id'))->get()->keyBy('id');

        return collect($totals)
            ->map(function ($row) use ($accounts) {
                $account = $accounts->get($row->account_id);
                $debit = (int) $row->debit_total;
                $credit = (int) $row->credit_total;

                return [
                    'account_id' => $account?->id,
                    'code' => $account?->code,
                    'name' => $account?->name,
                    'type' => $account?->type,
                    'subtype' => $account?->subtype,
                    'normal_balance' => $account?->normal_balance ?? Account::defaultNormalBalance((string) $account?->type),
                    'debit' => $debit,
                    'credit' => $credit,
                    'balance' => $debit - $credit,
                    // The same figure in the account's own direction, so a
                    // payable of 10,000 reads as 10,000 rather than -10,000.
                    'signed_balance' => $account?->signedBalance($debit, $credit) ?? ($debit - $credit),
                ];
            })
            ->values()
            ->sortBy('code')
            ->values();
    }

    /**
     * Profit & loss for a period.
     *
     * The chart separates cost of sales (subtype `cost_of_goods_sold` plus the
     * purchase returns/discounts that reduce it) from operating expenses, so
     * gross profit is a real number rather than revenue minus everything.
     *
     * @return array<string, mixed>
     */
    public function profitLoss(string $from, string $to): array
    {
        $accounts = collect($this->trialBalance($from, $to))->filter(fn (array $a) => $a['signed_balance'] !== 0);

        $isCostOfSales = fn (array $a) => $a['type'] === Account::TYPE_EXPENSE
            && in_array($a['subtype'], ['cost_of_goods_sold', 'purchase_return', 'purchase_discount'], true);

        $revenue = $accounts->filter(fn (array $a) => $a['type'] === Account::TYPE_INCOME)->values()->all();
        $cogs = $accounts->filter($isCostOfSales)->values()->all();
        $expenses = $accounts
            ->filter(fn (array $a) => $a['type'] === Account::TYPE_EXPENSE && ! $isCostOfSales($a))
            ->values()
            ->all();

        $total = fn (array $rows) => (int) array_sum(array_column($rows, 'signed_balance'));
        $revenueTotal = $total($revenue);
        $cogsTotal = $total($cogs);
        $expensesTotal = $total($expenses);
        $net = $revenueTotal - $cogsTotal - $expensesTotal;

        return [
            'period' => ['start_date' => $from, 'end_date' => $to],
            'revenue' => ['accounts' => $revenue, 'total' => $revenueTotal],
            'cost_of_goods_sold' => $cogsTotal,
            'gross_profit' => $revenueTotal - $cogsTotal,
            'expenses' => ['accounts' => $expenses, 'total' => $expensesTotal],
            'net_income' => $net,
            // 0 when nothing was sold, so the frontend never divides by zero.
            'net_income_percentage' => $revenueTotal > 0 ? round($net / $revenueTotal * 100, 1) : 0,
        ];
    }

    /**
     * Balance sheet as of a date: what the restaurant owns and owes.
     *
     * The year's profit (income minus expenses) is folded into equity as
     * retained earnings — the books never close to Retained Earnings on their
     * own, so the statement does it for them.
     *
     * @return array<string, mixed>
     */
    public function balanceSheet(string $date): array
    {
        $accounts = collect($this->trialBalanceAsOf($date))->filter(fn (array $a) => $a['signed_balance'] !== 0)
            ->map(fn (array $a) => $a + [
                'amount' => Account::defaultNormalBalance((string) $a['type']) === Account::BALANCE_DEBIT
                    ? $a['balance']
                    : -$a['balance'],
            ]);

        $assets = $accounts->filter(fn (array $a) => $a['type'] === Account::TYPE_ASSET)->values()->all();
        $liabilities = $accounts->filter(fn (array $a) => $a['type'] === Account::TYPE_LIABILITY)->values()->all();
        $equityAccounts = $accounts->filter(fn (array $a) => $a['type'] === Account::TYPE_EQUITY)->values()->all();

        $incomeNet = (int) $accounts->filter(fn (array $a) => $a['type'] === Account::TYPE_INCOME)->sum('amount');
        $expenseNet = (int) $accounts->filter(fn (array $a) => $a['type'] === Account::TYPE_EXPENSE)->sum('amount');
        // Income grows on credit and expenses on debit, so the period profit is
        // income − expenses; sales discounts and purchase returns net off.
        $retainedEarnings = $incomeNet - $expenseNet;

        $assetsTotal = (int) array_sum(array_column($assets, 'amount'));
        $liabilitiesTotal = (int) array_sum(array_column($liabilities, 'amount'));
        $equityAccountsTotal = (int) array_sum(array_column($equityAccounts, 'amount'));
        $equityTotal = $equityAccountsTotal + $retainedEarnings;

        return [
            'as_of_date' => $date,
            'assets' => ['accounts' => $assets, 'total' => $assetsTotal],
            'liabilities' => ['accounts' => $liabilities, 'total' => $liabilitiesTotal],
            'equity' => [
                'accounts' => $equityAccounts,
                'retained_earnings' => $retainedEarnings,
                'total' => $equityTotal,
            ],
            'total_liabilities_and_equity' => $liabilitiesTotal + $equityTotal,
            // Balanced books make assets equal what they are funded by; a paisa
            // either way is rounding, not a leak.
            'is_balanced' => abs($assetsTotal - ($liabilitiesTotal + $equityTotal)) <= 1,
        ];
    }

    /**
     * Cash flow over a period: everything that moved through the cash and bank
     * accounts, classified by what was on the other side of each posting.
     *
     * Sales, supplier payments, payroll and the everyday run of postings are
     * operating; buying a fixed asset is investing; borrowing, owner's capital
     * and drawings are financing. Anything the classifier does not recognise
     * stays in operating, so the report always foots even for hand-posted
     * entries.
     *
     * @return array<string, mixed>
     */
    public function cashFlow(string $from, string $to): array
    {
        $cashAccountIds = Account::where('is_cash', true)->pluck('id');

        $opening = $this->cashBalanceBefore($from);

        if ($cashAccountIds->isEmpty()) {
            return $this->emptyCashFlow($from, $to, $opening);
        }

        $cashLines = JournalEntry::whereBetween('business_date', [$from, $to])
            ->whereIn('account_id', $cashAccountIds)
            ->get();

        if ($cashLines->isEmpty()) {
            return $this->emptyCashFlow($from, $to, $opening);
        }

        $references = $cashLines->pluck('reference')->unique()->values();
        $postings = JournalEntry::with('account')
            ->whereIn('reference', $references)
            ->get()
            ->groupBy('reference');

        $rows = [];

        foreach ($postings as $reference => $lines) {
            $cash = $lines->filter(fn (JournalEntry $e) => $cashAccountIds->contains($e->account_id));
            $netCash = (int) $cash->sum('debit') - (int) $cash->sum('credit');
            if ($netCash === 0) {
                continue;
            }

            $counter = $lines
                ->reject(fn (JournalEntry $e) => $cashAccountIds->contains($e->account_id))
                ->sortByDesc(fn (JournalEntry $e) => abs((int) $e->debit - (int) $e->credit))
                ->first();

            $rows[] = [
                'business_date' => $lines->first()?->business_date?->toDateString(),
                'reference' => $reference,
                'description' => $lines->first(fn (JournalEntry $e) => $e->description)?->description,
                'account_code' => $counter?->account?->code,
                'account_name' => $counter?->account?->name,
                'category' => $this->cashCategory($counter?->account),
                // Positive moves cash in; negative pays it out.
                'amount' => $netCash,
            ];
        }

        $totalFor = function (string $category) use ($rows): int {
            return (int) collect($rows)->where('category', $category)->sum('amount');
        };

        $operating = $totalFor('operating');
        $investing = $totalFor('investing');
        $financing = $totalFor('financing');
        $net = $operating + $investing + $financing;

        return [
            'period' => ['start_date' => $from, 'end_date' => $to],
            'rows' => collect($rows)->sortBy('business_date')->values()->all(),
            'categories' => [
                'operating' => $operating,
                'investing' => $investing,
                'financing' => $financing,
            ],
            'net_change' => $net,
            'opening' => $opening,
            'closing' => $opening + $net,
        ];
    }

    /** Cash and bank balances carried into a period (day before its start). */
    protected function cashBalanceBefore(string $date): int
    {
        return (int) JournalEntry::where('business_date', '<', $date)
            ->whereHas('account', fn ($q) => $q->where('is_cash', true))
            ->sum(DB::raw('debit - credit'));
    }

    /** Where on the statement the other side of a cash movement belongs. */
    protected function cashCategory(?Account $account): string
    {
        if (! $account) {
            return 'operating';
        }

        if ($account->type === Account::TYPE_EQUITY) {
            return 'financing';
        }

        // Loans sit on liability rows; equity covers capital, and everything
        // else on the liability side is the everyday run of payables/tax/tips.
        if (str_contains(strtolower((string) $account->name), 'loan')) {
            return 'financing';
        }

        if ($account->subtype === 'fixed_asset' || $account->subtype === 'other_asset') {
            return 'investing';
        }

        return 'operating';
    }

    /** @return array<string, mixed> */
    protected function emptyCashFlow(string $from, string $to, int $opening): array
    {
        return [
            'period' => ['start_date' => $from, 'end_date' => $to],
            'rows' => [],
            'categories' => ['operating' => 0, 'investing' => 0, 'financing' => 0],
            'net_change' => 0,
            'opening' => $opening,
            'closing' => $opening,
        ];
    }

    /**
     * code => account definition, flattened out of the seeded chart of accounts
     * so on-demand creation and the seeder can never disagree.
     *
     * @return array<string, array<string, mixed>>
     */
    protected static function definitions(): array
    {
        if (self::$definitions !== null) {
            return self::$definitions;
        }

        $flat = [];

        $walk = function (array $nodes, int $level) use (&$walk, &$flat) {
            foreach ($nodes as $node) {
                $children = $node['children'] ?? null;
                unset($node['children']);

                $flat[$node['code']] = $node + ['level' => $level];

                if ($children) {
                    $walk($children, $level + 1);
                }
            }
        };

        $walk(ChartOfAccountsSeeder::tree(), 1);

        return self::$definitions = $flat;
    }
}
