<?php

namespace App\Services;

use App\Events\OrderCompleted;
use App\Models\Customer;
use App\Models\Order;
use App\Models\OrderSplit;
use App\Models\Payment;
use App\Models\PaymentMethod;
use App\Models\StockMovement;
use App\Support\Money;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\ValidationException;

/**
 * Finalises an order at payment. Tax is computed HERE, not when lines are added
 * (req: "Tax finalised at payment, not at line-add"). Split payments each carry
 * their proportional share of the tax (req: "per-payment tax attribution").
 */
class CheckoutService
{
    /** The seeded tender whose "payment" is a promise rather than money. */
    public const METHOD_ON_ACCOUNT = 'account';

    public function __construct(
        protected OrderNumberService $numbers,
        protected BillCalculator $bills,
        protected CustomerAccountService $accounts,
        protected LedgerService $ledger,
        protected CommissionService $commissions,
    ) {}

    /**
     * Take the rest of the bill in one go: the payments must cover exactly
     * what is still owed, and the order completes.
     *
     * @param  array<int, array<string, mixed>>  $payments
     */
    public function pay(Order $order, array $payments, ?int $cashierId = null): Order
    {
        return $this->settle($order, $payments, $cashierId);
    }

    public function paySplit(Order $order, OrderSplit $split, array $payments, ?int $cashierId = null): Order
    {
        return $this->settle($order, $payments, $cashierId, $split);
    }

    /**
     * @param  array<int, array<string, mixed>>  $payments
     */
    protected function settle(Order $order, array $payments, ?int $cashierId, ?OrderSplit $share = null): Order
    {
        [$order, $completed, $deliveryFee] = $this->numbers->locked(OrderNumberService::INVOICE, fn () => DB::transaction(function () use ($order, $payments, $cashierId, $share) {
            $order = Order::whereKey($order->getKey())->lockForUpdate()->firstOrFail();

        if (! $order->isOpen()) {
            throw ValidationException::withMessages(['order' => 'This order is not open.']);
        }

        $items = $order->activeItems()->get();
        if ($items->isEmpty()) {
            throw ValidationException::withMessages(['order' => 'Cannot pay an empty order.']);
        }

        // The SAME calculator the till used, so the amount on screen and the
        // amount demanded here can never disagree.
        $totals = $this->bills->forOrder($order);
        $taxTotal = $totals['tax_total'];
        $total = $totals['total'];

        $due = $total - (int) $order->payments()->sum('amount');

        $paid = 0;
        foreach ($payments as $p) {
            $amount = (int) ($p['amount'] ?? 0);
            if ($amount < 0) {
                throw ValidationException::withMessages([
                    'payments' => 'Payment amounts cannot be negative.',
                ]);
            }
            $paid += $amount;
        }

            // A share must be paid in full, and never for more than the bill
            // still owes; the whole bill must be paid exactly.
            if ($share !== null) {
                $share = OrderSplit::whereKey($share->getKey())->lockForUpdate()->firstOrFail();
                $expected = min($share->outstanding(), $due);

                if ($expected <= 0) {
                    throw ValidationException::withMessages(['payments' => 'That bill is already settled.']);
                }
                if ($paid !== $expected) {
                    throw ValidationException::withMessages([
                        'payments' => "Payments ({$paid}) must total this bill's outstanding amount ({$expected}).",
                    ]);
                }
            } elseif ($paid !== $due) {
                throw ValidationException::withMessages([
                    'payments' => "Payments ({$paid}) must total the amount still due ({$due}).",
                ]);
            }

            $completes = $paid === $due;

            // Tax rides along with the money. The payment that settles the
            // bill takes whatever tax is still unattributed, so the shares
            // always add up to the bill's tax exactly; an earlier share
            // carries its proportion of it.
            $amounts = array_map(fn($p) => (int) ($p['amount'] ?? 0), $payments);
            $alreadyAttributedTax = (int) $order->payments()->sum('tax_attributed');
            $taxToAllocate = $completes
                ? $taxTotal - $alreadyAttributedTax
                : ($total > 0 ? (int) round($taxTotal * $paid / $total) : 0);

            $taxShares = $taxToAllocate > 0 && array_sum($amounts) > 0
                ? Money::fromPaisa($taxToAllocate)->allocate($amounts)
                : array_fill(0, count($amounts), Money::zero());

            // Tenders that go ON ACCOUNT are not money — they are a promise. The
            // order must name a customer, and that has to be settled BEFORE the
            // sale is written: a bill that is already paid cannot be un-paid
            // because the account turned out to be the wrong one. The charge must
            // also fit the headroom left on the tab, so credit_limit is a real
            // ceiling at the till and not just a note on the customer's page.
            $batch = $this->splitTenders($payments, $amounts, $taxShares);

            if ($batch['account']['amount'] > 0) {
                $this->assertCanChargeToAccount($order, $batch['account']['amount']);
            }

            // Load payment method codes once for the loop
            $paymentCodes = PaymentMethod::pluck('code', 'id')->all();

            foreach ($payments as $i => $p) {
                $tendered = isset($p['tendered']) ? (int) $p['tendered'] : null;
                $change = null;

                if ($tendered !== null && $tendered > 0) {
                    $methodCode = $paymentCodes[(int) ($p['payment_method_id'] ?? 0)] ?? 'cash';

                    if ($methodCode === 'cash') {
                        $change = max(0, $tendered - $amounts[$i]);
                    } else {
                        $tendered = $amounts[$i];
                        $change = 0;
                    }
                }

                Payment::create([
                    'tenant_id' => $order->tenant_id,
                    'order_id' => $order->id,
                    'order_split_id' => $share?->id,
                    'payment_method_id' => $p['payment_method_id'] ?? null,
                    'amount' => $amounts[$i],
                    'tax_attributed' => $taxShares[$i]->paisa,
                    'tendered' => $tendered,
                    'change' => $change,
                    'reference' => $p['reference'] ?? null,
                    'created_by' => $cashierId,
                ]);
            }

            if ($share !== null) {
                app(OrderSplitService::class)->markPaid($share, $paid);
            }

            if ($completes) {
                $this->complete($order, $totals);
            }

            return [$order->refresh(), $completes, $totals['delivery_fee']];
        }));

        // A share that leaves part of the bill owing is only money in: the
        // sale is booked once, with every payment, when the last share lands.
        if (! $completed) {
            return $order;
        }

        // Every tender on the bill — one payment, or one per guest.
        $split = $this->tendersOnFile($order);
        $onAccount = $split['account'];

        // The sale is committed. One order must read as ONE journal entry, so
        // the pieces of the bill are gathered first and booked together below:
        // what the guest paid in money, what went on their tab, and what the
        // meal took off the shelf.
        $customer = null;

        if ($onAccount['amount'] > 0 && $order->customer_id) {
            $customer = $order->customer ?? Customer::find($order->customer_id);
        }

        // What the tab already carried when this charge lands decides how much
        // is a new receivable and how much eats a held deposit.
        $orderBranchId = $order->branch_id ? (int) $order->branch_id : null;
        $balanceBefore = $customer
            ? $customer->balanceForBranch($orderBranchId) : 0;

        // Ingredient stock leaves the shelf now, inline (a missing queue worker
        // can never leave a paid sale's stock sitting there). Each movement
        // posts nothing on its own — its Cost of Sales side joins the order's
        // single entry below.

        $movements = StockMovement::where('source_type', Order::class)
            ->where('source_id', $order->id)
            ->where('type', StockMovement::TYPE_SALE)
            ->get();

        $cogs = (int) abs($movements->sum('value'));

        if ($movements->isEmpty()) {
            Log::warning('No stock movements found for order', [
                'order_id' => $order->id,
                'tenant_id' => $order->tenant_id,
            ]);
        }

        // The whole bill in one entry: Dr Cash/Bank + Dr AR (or Advance eaten)
        // + Dr Cost of Sales against Cr Sales + Cr Output Tax + Cr Inventory.
        try {
            $reference = $this->ledger->postOrder(
                $order,
                $split['tenders'],
                $split['tax'],
                $onAccount['amount'],
                $onAccount['tax'],
                $balanceBefore,
                $cogs,
                $cashierId,
                $deliveryFee,
            );

            if ($reference !== null && isset($movements)) {
                StockMovement::whereIn('id', $movements->pluck('id'))
                    ->update(['journal_reference' => $reference]);
            }

            if ($customer && $onAccount['amount'] > 0) {
                $this->accounts->chargeOrder($order, $onAccount['amount'], $cashierId, $reference);
            }
        } catch (\Exception $e) {
            // Log but don't fail - the sale is already complete
            Log::error('Ledger/account posting failed', [
                'order_id' => $order->id,
                'error' => $e->getMessage(),
            ]);
        }

        // The bill is settled, so whoever served it has earned their cut. Kept
        // apart from the ledger's try block: a commission rule going wrong must
        // never look like — or cost us — a failed posting.
        try {
            $this->commissions->forOrderPaid($order);
        } catch (\Exception $e) {
            Log::error('Commission recording failed', [
                'order_id' => $order->id,
                'error' => $e->getMessage(),
            ]);
        }

        return $order;
    }

    /**
     * Close a fully paid bill: final figures, invoice, and the event that
     * takes its ingredients off the shelf. Runs inside settle()'s lock.
     *
     * @param  array<string, int>  $totals  BillCalculator::forOrder()
     */
    protected function complete(Order $order, array $totals): void
    {
        $order->update([
            'subtotal' => $totals['subtotal'],
            'discount_total' => $totals['discount'],
            'tax_total' => $totals['tax_total'],
            'rounding_adjustment' => $totals['rounding'],
            'delivery_fee' => $totals['delivery_fee'],
            'total' => $totals['total'],
            'status' => Order::STATUS_COMPLETED,
            'completed_at' => now(),
        ]);

        $order->invoice()->create([
            'tenant_id' => $order->tenant_id,
            'branch_id' => $order->branch_id,
            'invoice_number' => $this->numbers->nextInvoiceNumber(),
            'subtotal' => $totals['subtotal'],
            'discount_total' => $totals['discount'],
            'tax_total' => $totals['tax_total'],
            'rounding_adjustment' => $totals['rounding'],
            'delivery_fee' => $totals['delivery_fee'],
            'total' => $totals['total'],
            'issued_at' => now(),
        ]);

        OrderCompleted::dispatch($order->id, $order->tenant_id);
    }

    protected function tendersOnFile(Order $order): array
    {
        $rows = $order->payments()->get(['payment_method_id', 'amount', 'tax_attributed']);

        return $this->splitTenders(
            $rows->map(fn (Payment $p) => ['payment_method_id' => $p->payment_method_id])->all(),
            $rows->map(fn (Payment $p) => (int) $p->amount)->all(),
            $rows->map(fn (Payment $p) => Money::fromPaisa((int) $p->tax_attributed))->all(),
        );
    }

    /**
     * Sort the tenders into the promise and the money.
     *
     * The tab and the till are two different postings — one raises a receivable
     * against a named customer, the other banks what was actually taken — so
     * checkout has to know which of each a split bill contains, and what share
     * of the tax rides along with it.
     *
     * Money is returned keyed by method CODE rather than id, because the books
     * care whether something reached the drawer or the bank, not which of three
     * card machines it came through.
     *
     * @param  array<int, array<string, mixed>>  $payments
     * @param  array<int, int>  $amounts
     * @return array{account: array{amount:int, tax:int}, tenders: array<string, int>, tax: int}
     */
    protected function splitTenders(array $payments, array $amounts, array $taxShares): array
    {
        $codes = PaymentMethod::pluck('code', 'id')->all();

        $account = ['amount' => 0, 'tax' => 0];
        $tenders = [];
        $moneyTax = 0;

        foreach ($payments as $i => $p) {
            // An unknown method is treated as cash: the money is real either
            // way, and leaving it off the books would be the worse answer.
            $code = $codes[(int) ($p['payment_method_id'] ?? 0)] ?? 'cash';
            $tax = $taxShares[$i]->paisa;

            if ($code === self::METHOD_ON_ACCOUNT) {
                $account['amount'] += $amounts[$i];
                $account['tax'] += $tax;

                continue;
            }

            $tenders[$code] = ($tenders[$code] ?? 0) + $amounts[$i];
            $moneyTax += $tax;
        }

        return ['account' => $account, 'tenders' => $tenders, 'tax' => $moneyTax];
    }

    /**
     * The reasons a picked customer cannot take the bill on credit.
     *
     * The order must name an open account, and the charge must fit whatever
     * headroom is left under the agreed ceiling. A null limit is unlimited
     * (the owner's own account); a zero limit is cash only, so it leaves no
     * room for a tab at all.
     */
    protected function assertCanChargeToAccount(Order $order, int $amount): void
    {
        if (! $order->customer_id) {
            throw ValidationException::withMessages([
                'payments' => 'Choose a customer before putting this bill on credit.',
            ]);
        }

        $customer = Customer::find($order->customer_id);

        if (! $customer || ! $customer->is_active) {
            throw ValidationException::withMessages([
                'payments' => 'That customer account is closed.',
            ]);
        }

        $available = $customer->availableCredit($order->branch_id ? (int) $order->branch_id : null);

        if ($available === null || $amount <= $available) {
            return;
        }

        throw ValidationException::withMessages([
            'payments' => sprintf(
                '%s has %s of credit left, but this bill needs %s on account.',
                $customer->name ?: 'That customer',
                Money::fromPaisa($available)->format(),
                Money::fromPaisa($amount)->format(),
            ),
        ]);
    }
}