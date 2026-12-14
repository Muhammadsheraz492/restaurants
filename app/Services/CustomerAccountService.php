<?php

namespace App\Services;

use App\Models\Customer;
use App\Models\CustomerPayment;
use App\Models\CustomerTransaction;
use App\Models\Order;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/**
 * Money in from a customer, and meals put on their tab.
 *
 * A tab is a single running balance rather than a pile of invoices, so settling
 * it is a single act — there is nothing to allocate against. A receipt simply
 * brings the balance down; anything taken past it is held as a deposit and
 * eaten by the next meal.
 */
class CustomerAccountService
{
    public function __construct(
        protected DocumentNumberService $numbers,
        protected CustomerLedgerService $customerLedger,
        protected LedgerService $ledger,
    ) {
    }

    /**
     * Record money received against a customer's account.
     *
     * @param  array{
     *   customer_id:int, branch_id?:int|null, amount:int, received_at?:string|null,
     *   method?:string, reference?:string|null, bank_name?:string|null,
     *   cheque_number?:string|null, cheque_date?:string|null, notes?:string|null,
     *   created_by?:int|null
     * }  $data
     */
    public function receive(array $data): CustomerPayment
    {
        $amount = (int) $data['amount'];

        if ($amount <= 0) {
            throw new RuntimeException('The receipt amount must be greater than zero.');
        }

        return $this->numbers->locked(CustomerPayment::class, fn () => DB::transaction(function () use ($data, $amount) {
            $customer = Customer::findOrFail($data['customer_id']);

            $payment = CustomerPayment::create([
                'branch_id' => $data['branch_id'] ?? null,
                'customer_id' => $customer->id,
                'number' => $this->numbers->next(CustomerPayment::class, 'CRCT-'),
                'received_at' => $data['received_at'] ?? BusinessDayService::today(),
                'amount' => $amount,
                'method' => $data['method'] ?? CustomerPayment::METHOD_CASH,
                'reference' => $data['reference'] ?? null,
                'bank_name' => $data['bank_name'] ?? null,
                'cheque_number' => $data['cheque_number'] ?? null,
                'cheque_date' => $data['cheque_date'] ?? null,
                'notes' => $data['notes'] ?? null,
                'created_by' => $data['created_by'] ?? null,
            ]);

            $payment->setRelation('customer', $customer);

            // Statement row first: how much of this receipt clears the tab and
            // how much becomes a deposit depends on what was owed at the moment
            // it landed, which only the locked row knows for certain.
            $row = $this->customerLedger->credit($customer, [
                'event' => CustomerTransaction::EVENT_PAYMENT,
                'amount' => $amount,
                'branch_id' => $payment->branch_id,
                'reference' => $payment->number,
                'transaction_date' => $payment->received_at->toDateString(),
                'note' => $data['notes'] ?? null,
                'created_by' => $data['created_by'] ?? null,
            ], $payment);

            $balanceBefore = $row->balanceBefore();

            $this->customerLedger->attachJournal(
                $row,
                $this->ledger->postCustomerReceipt($payment, $balanceBefore, $data['created_by'] ?? null),
            );

            // Taking more than was owed leaves the restaurant holding their
            // money. Say so on the statement — otherwise the only clue is a
            // balance gone below zero, which reads like a bug rather than a
            // deposit.
            $deposit = $amount - min($amount, max(0, $balanceBefore));

            if ($deposit > 0) {
                $note = $data['notes'] ?? null;

                $row->forceFill([
                    'note' => trim(($note ? $note.'. ' : '')
                        .'Rs '.number_format($deposit / 100, 2).' held as a deposit'),
                ])->save();
            }

            return $payment->fresh('customer');
        }));
    }

    /**
     * Undo a receipt — the cheque bounced, or it was keyed against the wrong
     * customer. The receipt row stays as history; a reversing journal entry and
     * a statement line put the debt back.
     */
    public function reverse(CustomerPayment $payment, ?int $userId = null, ?string $reason = null): CustomerTransaction
    {
        return DB::transaction(function () use ($payment, $userId, $reason) {
            $payment = CustomerPayment::query()
                ->with('customer')
                ->lockForUpdate()
                ->findOrFail($payment->getKey());

            if ($payment->reversed_at !== null) {
                throw new RuntimeException("Receipt {$payment->number} has already been reversed.");
            }

            $journalReference = $this->ledger->reverseFor(
                $payment,
                BusinessDayService::today(),
                $userId,
                "Reversed receipt {$payment->number}",
            );

            $payment->forceFill([
                'reversed_at' => now(),
                'reversed_by' => $userId,
                'reversal_reason' => $reason,
            ])->save();

            return $this->customerLedger->debit($payment->customer, [
                'event' => CustomerTransaction::EVENT_ADJUSTMENT,
                'amount' => (int) $payment->amount,
                'branch_id' => $payment->branch_id,
                'reference' => $payment->number,
                'journal_reference' => $journalReference,
                'transaction_date' => BusinessDayService::today(),
                'note' => $reason ?: "Reversed receipt {$payment->number}",
                'created_by' => $userId,
            ], $payment);
        });
    }

    /**
     * Record what a customer already owed when they were entered into the
     * system. Posts once and stamps the customer, so re-saving the record can
     * never double the debt.
     */
    public function postOpeningBalance(Customer $customer, ?int $userId = null, ?int $branchId = null): ?CustomerTransaction
    {
        if ((int) $customer->opening_balance === 0 || $customer->opening_balance_posted_at !== null) {
            return null;
        }

        return DB::transaction(function () use ($customer, $userId, $branchId) {
            $date = $customer->opening_balance_date?->toDateString() ?? BusinessDayService::today();
            $opening = (int) $customer->opening_balance;

            // A negative opening balance means they had already paid ahead, so
            // it opens as a deposit we hold rather than as a debt they owe.
            $row = $this->customerLedger->record($customer, [
                'type' => $opening > 0 ? CustomerTransaction::TYPE_DEBIT : CustomerTransaction::TYPE_CREDIT,
                'event' => CustomerTransaction::EVENT_OPENING_BALANCE,
                'amount' => abs($opening),
                'branch_id' => $branchId,
                'reference' => $customer->code,
                'transaction_date' => $date,
                'note' => $opening > 0
                    ? 'Owed when the customer was added'
                    : 'Paid in advance before the customer was added',
                'created_by' => $userId,
            ], $customer);

            $this->customerLedger->attachJournal(
                $row,
                $this->ledger->postCustomerOpeningBalance($customer, $date, $userId, $branchId),
            );

            $customer->forceFill(['opening_balance_posted_at' => now()])->save();

            return $row;
        });
    }

    /**
     * Put a completed order on a customer's tab.
     *
     * Called from checkout once the sale is committed, for the part of the bill
     * tendered "on account". The journal side is NOT written here — checkout
     * books the whole order as ONE entry (cash, tab and Cost of Sales together)
     * and hands its reference in, so the statement row and the ingredient
     * movements all point at the same single posting.
     */
    public function chargeOrder(Order $order, int $amount, ?int $userId = null, ?string $journalReference = null): ?CustomerTransaction
    {
        if ($amount <= 0 || ! $order->customer_id) {
            return null;
        }

        return DB::transaction(function () use ($order, $amount, $userId, $journalReference) {
            $customer = Customer::findOrFail($order->customer_id);

            $row = $this->customerLedger->debit($customer, [
                'event' => CustomerTransaction::EVENT_SALE,
                'amount' => $amount,
                'branch_id' => $order->branch_id,
                'order_id' => $order->id,
                'reference' => $order->order_number,
                'transaction_date' => optional($order->completed_at)->toDateString() ?? BusinessDayService::today(),
                'note' => 'Charged to account at checkout',
                'created_by' => $userId,
            ], $order);

            $order->setRelation('customer', $customer);

            if ($journalReference !== null) {
                $this->customerLedger->attachJournal($row, $journalReference);
            }

            return $row;
        });
    }

    /**
     * A hand-written correction to a tab — a goodwill write-off, a balance
     * agreed with the customer, a keying error found later.
     *
     * `$amount` is signed the way the balance reads: positive charges them
     * more, negative lets them off. There is no journal posting yet, because
     * which account the other side belongs on (bad debt, discount given,
     * goodwill) is a decision the books have not been asked to make.
     */
    public function adjust(Customer $customer, int $amount, string $note, ?int $userId = null, ?int $branchId = null): ?CustomerTransaction
    {
        if ($amount === 0) {
            return null;
        }

        return $this->customerLedger->record($customer, [
            'type' => $amount > 0 ? CustomerTransaction::TYPE_DEBIT : CustomerTransaction::TYPE_CREDIT,
            'event' => $amount < 0 ? CustomerTransaction::EVENT_WRITE_OFF : CustomerTransaction::EVENT_ADJUSTMENT,
            'amount' => abs($amount),
            'branch_id' => $branchId,
            'transaction_date' => BusinessDayService::today(),
            'note' => $note,
            'created_by' => $userId,
        ], $customer);
    }
}
