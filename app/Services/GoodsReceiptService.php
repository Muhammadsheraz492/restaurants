<?php

namespace App\Services;

use App\Models\GoodsReceipt;
use App\Models\GoodsReceiptLine;
use App\Models\PurchaseOrder;
use App\Models\PurchaseOrderLine;
use App\Models\StockMovement;
use App\Models\SupplierTransaction;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/**
 * Receiving stock against a confirmed purchase order.
 *
 * This is the hinge of the whole purchasing flow — the only step that moves
 * stock, and the moment the supplier's money claim becomes real. For every line
 * it
 *   1. checks the quantity against what is still outstanding on the order,
 *   2. converts it from its purchase unit to base units,
 *   3. writes a positive `purchase` movement through StockMovementService,
 *   4. recalculates the item's WEIGHTED-AVERAGE cost per base unit, and
 *   5. credits the ordered line so the PO's status can advance.
 *
 * Then it raises the payable: a credit on the supplier's statement and a
 * balanced Dr Inventory / Dr Input Tax / Cr Accounts Payable posting. Buying is
 * always on credit; the money is settled later through supplier_payments.
 *
 * You cannot receive more than you ordered. A delivery that arrives over is a
 * conversation with the supplier, not a quantity to key in — the order is
 * amended, or the excess is refused.
 *
 * Receipts are immutable once posted — a mistake is corrected with a stock
 * adjustment or a return, never by editing history.
 */
class GoodsReceiptService
{
    public function __construct(
        protected UnitConverter $units,
        protected StockMovementService $stock,
        protected DocumentNumberService $numbers,
        protected BusinessDayService $businessDays,
        protected PurchaseOrderService $purchaseOrders,
        protected SupplierLedgerService $supplierLedger,
        protected LedgerService $ledger,
    ) {
    }

    /**
     * Post a receipt against a purchase order.
     *
     * @param  array{purchase_order_id:int, received_at?:string|null, reference?:string|null, notes?:string|null, branch_id?:int|null, created_by?:int|null}  $data
     * @param  list<array{purchase_order_line_id:int, quantity:float|int, unit_price?:int|null}>  $lines
     */
    public function receive(array $data, array $lines): GoodsReceipt
    {
        $lines = array_values(array_filter($lines, fn ($l) => (float) ($l['quantity'] ?? 0) > 0));

        if ($lines === []) {
            throw new RuntimeException('Enter a quantity against at least one line to receive this delivery.');
        }

        return $this->numbers->locked(GoodsReceipt::class, fn () => DB::transaction(function () use ($data, $lines) {
            $po = PurchaseOrder::with('supplier')->lockForUpdate()->findOrFail($data['purchase_order_id']);

            if (! $po->canReceive()) {
                throw new RuntimeException($po->status === PurchaseOrder::STATUS_DRAFT
                    ? 'Confirm this order before receiving stock against it.'
                    : 'This order is not open for deliveries.');
            }

            $branchId = $data['branch_id'] ?? $po->branch_id;
            $receivedAt = $data['received_at'] ?? BusinessDayService::today();
            $terms = (int) ($po->supplier?->payment_terms_days ?? 0);

            $receipt = GoodsReceipt::create([
                'branch_id' => $branchId,
                'supplier_id' => $po->supplier_id,
                'purchase_order_id' => $po->id,
                'number' => $this->numbers->next(GoodsReceipt::class, 'GRN-'),
                'reference' => $data['reference'] ?? null,
                'received_at' => $receivedAt,
                'business_date' => $receivedAt,
                // No invoice document carries a due date any more, so it comes
                // from the supplier's terms at the moment of delivery.
                'due_date' => Carbon::parse($receivedAt)->addDays($terms)->toDateString(),
                'notes' => $data['notes'] ?? null,
                'created_by' => $data['created_by'] ?? null,
            ]);

            $subtotal = 0;
            $taxTotal = 0;

            foreach ($lines as $line) {
                [$net, $tax] = $this->receiveLine($receipt, $po, $line, $branchId, $receivedAt, $data['created_by'] ?? null);
                $subtotal += $net;
                $taxTotal += $tax;
            }

            $receipt->update([
                'subtotal' => $subtotal,
                'tax_total' => $taxTotal,
                'total' => $subtotal + $taxTotal,
            ]);

            $this->purchaseOrders->refreshReceiptStatus($po);
            $this->raisePayable($receipt->fresh(['supplier']), $po, $data['created_by'] ?? null);

            return $receipt->fresh(['lines', 'supplier', 'purchaseOrder']);
        }));
    }

    /**
     * Receive one ordered line.
     *
     * @return array{0:int, 1:int} the line's net and tax, in paisa
     */
    protected function receiveLine(GoodsReceipt $receipt, PurchaseOrder $po, array $line, ?int $branchId, string $receivedAt, ?int $userId): array
    {
        $poLine = PurchaseOrderLine::with('inventoryItem')->findOrFail($line['purchase_order_line_id']);

        if ((int) $poLine->purchase_order_id !== (int) $po->id) {
            throw new RuntimeException('That line belongs to a different purchase order.');
        }

        $item = $poLine->inventoryItem;
        $quantity = (float) $line['quantity'];
        $quantityBase = $this->units->toBase($quantity, (int) $poLine->unit_id, (int) $item->base_unit_id);

        // The cap. Anything over what is still outstanding is refused outright
        // rather than quietly clamped — silently receiving less than was keyed
        // in would leave the stock count and the paperwork disagreeing.
        $remaining = $poLine->remainingBase();

        if ($quantityBase > $remaining + PurchaseOrder::EPSILON) {
            $over = round($poLine->remaining(), 4);
            $unit = $poLine->unit?->code ?? '';

            throw new RuntimeException(
                "Cannot receive {$quantity} {$unit} of {$item->name} — only {$over} {$unit} is still outstanding on this order."
            );
        }

        $unitPrice = array_key_exists('unit_price', $line) && $line['unit_price'] !== null
            ? (int) $line['unit_price']
            : (int) $poLine->unit_price;
        $lineTotal = (int) round($quantity * $unitPrice);
        $taxRate = (float) $poLine->tax_rate;
        $taxAmount = (int) round($lineTotal * $taxRate / 100);

        // Landed cost per BASE unit, NET of tax — reclaimable sales tax is not
        // part of what the stock cost. Guard a zero-base conversion (bad unit
        // setup) so the average cost never divides by nothing.
        $unitCostBase = $quantityBase != 0.0 ? $lineTotal / $quantityBase : 0.0;

        // What arrived may be dated differently from what was ordered, so the
        // receipt's own date wins and the order's is only the default.
        $expiryDate = $line['expiry_date'] ?? optional($poLine->expiry_date)->toDateString();
        $sellingPrice = isset($line['selling_price']) ? (int) $line['selling_price'] : null;

        GoodsReceiptLine::create([
            'goods_receipt_id' => $receipt->id,
            'purchase_order_line_id' => $poLine->id,
            'inventory_item_id' => $item->id,
            'unit_id' => (int) $poLine->unit_id,
            'quantity' => $quantity,
            'quantity_base' => $quantityBase,
            'expiry_date' => $expiryDate,
            'unit_price' => $unitPrice,
            'line_total' => $lineTotal,
            'tax_rate' => $taxRate,
            'tax_amount' => $taxAmount,
            'unit_cost_base' => $unitCostBase,
            'selling_price' => $sellingPrice,
        ]);

        // Ledger first (it reads the item's CURRENT on-hand implicitly via the
        // DB), then move the average cost to include this delivery.
        //
        // The delivery becomes its own BATCH, carrying what it cost and when it
        // goes off, so a dearer delivery does not silently re-value what is
        // already on the shelf and the short-dated goods are used up first.
        $this->stock->record($item, StockMovement::TYPE_PURCHASE, $quantityBase, [
            'branch_id' => $branchId,
            'unit_cost' => $unitCostBase,
            'source' => $receipt,
            'reason_code' => 'goods_receipt',
            'reason' => $receipt->number,
            'business_date' => $receivedAt,
            'created_by' => $userId,
            'batch_number' => $receipt->number,
            'expiry_date' => $expiryDate,
            'selling_price' => $sellingPrice,
        ]);

        $this->recalculateAverageCost($item, $quantityBase, $unitCostBase);

        $poLine->update([
            'received_quantity_base' => (float) $poLine->received_quantity_base + $quantityBase,
        ]);

        return [$lineTotal, $taxAmount];
    }

    /**
     * The delivery is on the books, so now record that we owe for it: one
     * credit on the supplier's statement, and one balanced journal posting
     * carrying the same reference so the two can be tied together.
     *
     * The statement row is written FIRST because the journal split depends on
     * the supplier's position before this delivery — if they were holding an
     * advance, that advance is consumed instead of a payable being raised —
     * and the row is the only place that position is recorded under a lock.
     */
    protected function raisePayable(GoodsReceipt $receipt, PurchaseOrder $po, ?int $userId): void
    {
        if ((int) $receipt->total === 0) {
            return;
        }

        $row = $this->supplierLedger->credit($receipt->supplier, [
            'event' => SupplierTransaction::EVENT_GOODS_RECEIPT,
            'amount' => (int) $receipt->total,
            'branch_id' => $receipt->branch_id,
            'purchase_order_id' => $po->id,
            'reference' => $receipt->number,
            'transaction_date' => $receipt->business_date?->toDateString() ?? $receipt->received_at->toDateString(),
            'note' => trim("Against {$po->number}".($receipt->reference ? ", supplier ref {$receipt->reference}" : '')),
            'created_by' => $userId,
        ], $receipt);

        $this->supplierLedger->attachJournal(
            $row,
            $this->ledger->postGoodsReceipt($receipt, $row->balanceBefore(), $userId),
        );
    }

    /**
     * Weighted-average cost per base unit, recalculated on every receipt:
     *
     *   new avg = (on_hand_before x old_avg + received_qty x landed_cost)
     *             / (on_hand_before + received_qty)
     *
     * on_hand_before is read AFTER the movement was written, so the received
     * quantity is subtracted back out. Negative or zero stock before the
     * delivery has no meaningful average to blend, so the landed cost simply
     * becomes the new average.
     */
    protected function recalculateAverageCost($item, float $receivedBase, float $landedCostPerBase): void
    {
        $onHandAfter = (float) $item->fresh()->on_hand_base;
        $onHandBefore = $onHandAfter - $receivedBase;
        $oldAverage = (float) $item->cost_per_base_unit;

        $newAverage = ($onHandBefore > 0 && $onHandAfter > 0)
            ? (($onHandBefore * $oldAverage) + ($receivedBase * $landedCostPerBase)) / $onHandAfter
            : $landedCostPerBase;

        // Query-builder update: skips the tenant scope and model events, and
        // never clobbers on_hand_base (owned by StockMovementService).
        DB::table('inventory_items')
            ->where('id', $item->id)
            ->update([
                'cost_per_base_unit' => round($newAverage, 4),
                'updated_at' => now(),
            ]);
    }
}
