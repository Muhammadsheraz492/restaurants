<?php

namespace App\Services;

use App\Models\Supplier;
use App\Models\SupplierPayment;
use App\Models\SupplierTransaction;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/**
 * Money out to a supplier.
 *
 * Buying here is always on credit, so a supplier's position is a single running
 * balance and settling it is a single act — there is no invoice to allocate
 * against. A payment simply brings the balance down; anything paid past it is
 * held as an advance and consumed by the next delivery.
 */
class SupplierPaymentService
{
    public function __construct(
        protected DocumentNumberService $numbers,
        protected SupplierLedgerService $supplierLedger,
        protected LedgerService $ledger,
    ) {
    }

    /**
     * @param  array{
     *   supplier_id:int, branch_id?:int|null, amount:int, paid_at?:string|null,
     *   method?:string, reference?:string|null, bank_name?:string|null,
     *   cheque_number?:string|null, cheque_date?:string|null, notes?:string|null,
     *   created_by?:int|null
     * }  $data
     */
    public function pay(array $data): SupplierPayment
    {
        $amount = (int) $data['amount'];

        if ($amount <= 0) {
            throw new RuntimeException('The payment amount must be greater than zero.');
        }

        return $this->numbers->locked(SupplierPayment::class, fn () => DB::transaction(function () use ($data, $amount) {
            $supplier = Supplier::findOrFail($data['supplier_id']);

            $payment = SupplierPayment::create([
                'branch_id' => $data['branch_id'] ?? null,
                'supplier_id' => $supplier->id,
                'number' => $this->numbers->next(SupplierPayment::class, 'SPAY-'),
                'paid_at' => $data['paid_at'] ?? BusinessDayService::today(),
                'amount' => $amount,
                'method' => $data['method'] ?? SupplierPayment::METHOD_CASH,
                'reference' => $data['reference'] ?? null,
                'bank_name' => $data['bank_name'] ?? null,
                'cheque_number' => $data['cheque_number'] ?? null,
                'cheque_date' => $data['cheque_date'] ?? null,
                'notes' => $data['notes'] ?? null,
                'created_by' => $data['created_by'] ?? null,
            ]);

            $payment->setRelation('supplier', $supplier);

            // Statement row first: how much of this payment settles the debt
            // and how much becomes an advance depends on what was owed at the
            // moment it landed, which only the locked row knows for certain.
            $row = $this->supplierLedger->debit($supplier, [
                'event' => SupplierTransaction::EVENT_PAYMENT,
                'amount' => $amount,
                'branch_id' => $payment->branch_id,
                'reference' => $payment->number,
                'transaction_date' => $payment->paid_at->toDateString(),
                'note' => $data['notes'] ?? null,
                'created_by' => $data['created_by'] ?? null,
            ], $payment);

            $balanceBefore = $row->balanceBefore();

            $this->supplierLedger->attachJournal(
                $row,
                $this->ledger->postSupplierPayment($payment, $balanceBefore, $data['created_by'] ?? null),
            );

            // Paying past what was owed leaves money with the supplier. Say so
            // on the statement — otherwise the only clue is a balance that has
            // gone below zero, which reads like a bug rather than a prepayment.
            $advance = $amount - min($amount, max(0, $balanceBefore));

            if ($advance > 0) {
                $note = $data['notes'] ?? null;

                $row->forceFill([
                    'note' => trim(($note ? $note.'. ' : '')
                        .'Rs '.number_format($advance / 100, 2).' paid in advance'),
                ])->save();
            }

            return $payment->fresh('supplier');
        }));
    }

    /**
     * Undo a payment — the cheque bounced, or it was keyed against the wrong
     * supplier. The payment row stays as history; a reversing journal entry and
     * a statement line put the debt back.
     */
    public function reverse(SupplierPayment $payment, ?int $userId = null, ?string $reason = null): SupplierTransaction
    {
        return DB::transaction(function () use ($payment, $userId, $reason) {
            $payment = SupplierPayment::query()
                ->with('supplier')
                ->lockForUpdate()
                ->findOrFail($payment->getKey());

            if ($payment->reversed_at !== null) {
                throw new RuntimeException("Payment {$payment->number} has already been reversed.");
            }

            $journalReference = $this->ledger->reverseFor(
                $payment,
                BusinessDayService::today(),
                $userId,
                "Reversed payment {$payment->number}",
            );

            $payment->forceFill([
                'reversed_at' => now(),
                'reversed_by' => $userId,
                'reversal_reason' => $reason,
            ])->save();

            return $this->supplierLedger->credit($payment->supplier, [
                'event' => SupplierTransaction::EVENT_ADJUSTMENT,
                'amount' => (int) $payment->amount,
                'branch_id' => $payment->branch_id,
                'reference' => $payment->number,
                'journal_reference' => $journalReference,
                'transaction_date' => BusinessDayService::today(),
                'note' => $reason ?: "Reversed payment {$payment->number}",
                'created_by' => $userId,
            ], $payment);
        });
    }

    /**
     * Record what a supplier was already owed when they were entered into the
     * system. Posts once and stamps the supplier, so re-saving the record can
     * never double the debt.
     */
    public function postOpeningBalance(Supplier $supplier, ?int $userId = null, ?int $branchId = null): ?SupplierTransaction
    {
        if ((int) $supplier->opening_balance === 0 || $supplier->opening_balance_posted_at !== null) {
            return null;
        }

        return DB::transaction(function () use ($supplier, $userId, $branchId) {
            $date = $supplier->opening_balance_date?->toDateString() ?? BusinessDayService::today();
            $opening = (int) $supplier->opening_balance;

            // A negative opening balance means we had already paid them ahead,
            // so it opens as a prepayment rather than as a debt.
            $row = $this->supplierLedger->record($supplier, [
                'type' => $opening > 0 ? SupplierTransaction::TYPE_CREDIT : SupplierTransaction::TYPE_DEBIT,
                'event' => SupplierTransaction::EVENT_OPENING_BALANCE,
                'amount' => abs($opening),
                'branch_id' => $branchId,
                'reference' => $supplier->code,
                'transaction_date' => $date,
                'note' => $opening > 0
                    ? 'Owed when the supplier was added'
                    : 'Paid in advance before the supplier was added',
                'created_by' => $userId,
            ], $supplier);

            $this->supplierLedger->attachJournal(
                $row,
                $this->ledger->postSupplierOpeningBalance($supplier, $date, $userId, $branchId),
            );

            $supplier->forceFill(['opening_balance_posted_at' => now()])->save();

            return $row;
        });
    }
}
