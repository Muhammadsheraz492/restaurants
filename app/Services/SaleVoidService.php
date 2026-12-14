<?php

namespace App\Services;

use App\Models\CustomerTransaction;
use App\Models\Order;
use App\Models\Payment;
use App\Models\PaymentRefund;
use App\Models\StockMovement;

/**
 * Undo the money side of a COMPLETED sale before it is voided: reverse its
 * journal entry, put the ingredients back on the shelf, record a refund for
 * every real tender, and credit back a sale that went on a customer's
 * account. Shared by the POS void and the delivery board's cancel, so a paid
 * order is unwound the same way whichever screen voids it.
 *
 * The caller holds a lock on the order and runs this inside its transaction.
 */
class SaleVoidService
{
    public function __construct(
        protected LedgerService $ledger,
        protected StockMovementService $stock,
        protected CustomerLedgerService $customerLedger,
    ) {
    }

    /**
     * @param  string  $label  how the reversal reads in the books, e.g. "Voided sale #1011: wrong order"
     * @return string|null the journal reference of the reversal
     */
    public function reverse(Order $order, int $userId, string $label, string $reasonCode): ?string
    {
        $journalReference = $this->ledger->reverseFor($order, BusinessDayService::today(), $userId, $label);

        $this->restoreStock($order, $userId, $label, $reasonCode);
        $this->recordRefunds($order, $userId, $label);

        // A sale placed on the customer's account also has a subledger row.
        // Reverse that balance with a credit so the customer statement agrees
        // with the general ledger.
        $charge = CustomerTransaction::where('order_id', $order->id)
            ->where('event', CustomerTransaction::EVENT_SALE)
            ->where('type', CustomerTransaction::TYPE_DEBIT)
            ->latest('id')
            ->first();

        if ($charge && $order->customer) {
            $this->customerLedger->credit($order->customer, [
                'event' => CustomerTransaction::EVENT_REFUND,
                'amount' => (int) $charge->amount,
                'branch_id' => $order->branch_id,
                'order_id' => $order->id,
                'reference' => "VOID-{$order->order_number}",
                'journal_reference' => $journalReference,
                'transaction_date' => BusinessDayService::today(),
                'note' => $label,
                'created_by' => $userId,
            ], $order);
        }

        return $journalReference;
    }

    /** Return every ingredient movement written for the sale. */
    protected function restoreStock(Order $order, int $userId, string $label, string $reasonCode): void
    {
        $alreadyRestored = StockMovement::query()
            ->where('source_type', $order->getMorphClass())
            ->where('source_id', $order->getKey())
            ->where('type', StockMovement::TYPE_SALE_REVERSAL)
            ->exists();

        if ($alreadyRestored) {
            return;
        }

        $sales = StockMovement::with(['inventoryItem', 'stock'])
            ->where('source_type', $order->getMorphClass())
            ->where('source_id', $order->getKey())
            ->where('type', StockMovement::TYPE_SALE)
            ->lockForUpdate()
            ->get();

        foreach ($sales as $sale) {
            $options = [
                'branch_id' => $sale->branch_id,
                'unit_cost' => (float) $sale->unit_cost,
                'source' => $order,
                'reason_code' => $reasonCode,
                'reason' => $label,
                'business_date' => BusinessDayService::today(),
                'created_by' => $userId,
                // The order reversal already mirrors COGS and Inventory.
                'post_to_ledger' => false,
            ];

            if ($sale->stock) {
                $options['batch_number'] = $sale->stock->batch_number;
                $options['expiry_date'] = $sale->stock->expiry_date?->toDateString();
            }

            $this->stock->record(
                $sale->inventoryItem,
                StockMovement::TYPE_SALE_REVERSAL,
                abs((float) $sale->quantity_base),
                $options,
            );
        }
    }

    /** Record one refund event for every real tender on the bill. */
    protected function recordRefunds(Order $order, int $userId, string $label): void
    {
        $payments = Payment::with('paymentMethod')
            ->where('order_id', $order->getKey())
            ->lockForUpdate()
            ->get();

        foreach ($payments as $payment) {
            if ((int) $payment->amount <= 0 || $payment->paymentMethod?->code === 'account') {
                continue;
            }

            PaymentRefund::firstOrCreate(
                ['payment_id' => $payment->id],
                [
                    'tenant_id' => $order->tenant_id,
                    'order_id' => $order->getKey(),
                    'payment_method_id' => $payment->payment_method_id,
                    'amount' => (int) $payment->amount,
                    'reference' => "REF-{$order->order_number}-{$payment->id}",
                    'reason' => $label,
                    'created_by' => $userId,
                ],
            );
        }
    }
}
