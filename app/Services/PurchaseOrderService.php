<?php

namespace App\Services;

use App\Models\InventoryItem;
use App\Models\PurchaseOrder;
use App\Models\PurchaseOrderLine;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/**
 * Purchase orders: intent to buy, and the only document a buyer writes.
 *
 *   draft ──confirm──> confirmed ──receive──> partially_received ──> received
 *
 * A PO never moves stock and never owes anyone money — receiving does both.
 * Lines arrive in purchase units (2 bags, 24 pcs) and are converted to the
 * item's base unit on write via UnitConverter, so every downstream figure
 * (receiving, costing, ledger) speaks one unit per item.
 */
class PurchaseOrderService
{
    public function __construct(
        protected UnitConverter $units,
        protected DocumentNumberService $numbers,
    ) {
    }

    /**
     * Create a PO with its lines. Always starts as a draft — committing to the
     * supplier is a separate, deliberate act.
     *
     * @param  array{supplier_id:int, expected_at?:string|null, reference?:string|null, notes?:string|null, branch_id?:int|null, created_by?:int|null}  $data
     * @param  list<array{inventory_item_id:int, unit_id:int, quantity:float|int, unit_price:int, tax_rate?:float}>  $lines
     */
    public function create(array $data, array $lines): PurchaseOrder
    {
        return $this->numbers->locked(PurchaseOrder::class, fn () => DB::transaction(function () use ($data, $lines) {
            $po = PurchaseOrder::create([
                'branch_id' => $data['branch_id'] ?? null,
                'supplier_id' => $data['supplier_id'],
                'number' => $this->numbers->next(PurchaseOrder::class, 'PO-'),
                'reference' => $data['reference'] ?? null,
                'status' => PurchaseOrder::STATUS_DRAFT,
                'expected_at' => $data['expected_at'] ?? null,
                'notes' => $data['notes'] ?? null,
                'created_by' => $data['created_by'] ?? null,
            ]);

            $this->replaceLines($po, $lines);

            return $po->fresh(['lines']);
        }));
    }

    /**
     * Update a draft's header and lines.
     *
     * @param  array{supplier_id?:int, expected_at?:string|null, reference?:string|null, notes?:string|null}  $data
     * @param  list<array{inventory_item_id:int, unit_id:int, quantity:float|int, unit_price:int, tax_rate?:float}>|null  $lines
     */
    public function update(PurchaseOrder $po, array $data, ?array $lines = null): PurchaseOrder
    {
        if (! $po->isEditable()) {
            throw new RuntimeException('Only a draft purchase order can be edited. Confirmed orders are what the supplier is working to.');
        }

        return DB::transaction(function () use ($po, $data, $lines) {
            // Only touch the keys the caller actually sent, so a partial update
            // never blanks the expected date or notes by omission.
            foreach (['supplier_id', 'expected_at', 'reference', 'notes'] as $key) {
                if (array_key_exists($key, $data)) {
                    $po->{$key} = $data[$key];
                }
            }
            $po->save();

            if ($lines !== null) {
                $this->replaceLines($po, $lines);
            }

            return $po->fresh(['lines']);
        });
    }

    /**
     * Commit the order. From here the lines are frozen and stock can be
     * received against them.
     */
    public function confirm(PurchaseOrder $po, ?int $userId = null): PurchaseOrder
    {
        if ($po->status !== PurchaseOrder::STATUS_DRAFT) {
            throw new RuntimeException('Only a draft purchase order can be confirmed.');
        }

        if (! $po->lines()->exists()) {
            throw new RuntimeException('Add at least one item before confirming this order.');
        }

        $po->update([
            'status' => PurchaseOrder::STATUS_CONFIRMED,
            'confirmed_at' => now(),
            'confirmed_by' => $userId,
        ]);

        return $po->fresh(['lines']);
    }

    /** Back to draft, so a confirmed order can be corrected before it ships. */
    public function revertToDraft(PurchaseOrder $po): PurchaseOrder
    {
        if ($po->status !== PurchaseOrder::STATUS_CONFIRMED) {
            throw new RuntimeException('Only a confirmed order with nothing received can go back to draft.');
        }

        $po->update(['status' => PurchaseOrder::STATUS_DRAFT, 'confirmed_at' => null, 'confirmed_by' => null]);

        return $po;
    }

    public function cancel(PurchaseOrder $po, ?int $userId = null, ?string $reason = null): PurchaseOrder
    {
        if (! $po->canCancel()) {
            // Part-received orders are deliberately excluded: the stock is
            // already in and owed for, and cancelling would leave the receipt
            // pointing at a dead order.
            throw new RuntimeException('An order with deliveries against it cannot be cancelled.');
        }

        $po->update([
            'status' => PurchaseOrder::STATUS_CANCELLED,
            'cancelled_at' => now(),
            'cancelled_by' => $userId,
            'cancel_reason' => $reason,
        ]);

        return $po;
    }

    /**
     * Recompute the PO status from what has been received across its lines.
     * Called by the goods-receipt service after each delivery.
     */
    public function refreshReceiptStatus(PurchaseOrder $po): PurchaseOrder
    {
        $po->load('lines');

        $ordered = (float) $po->lines->sum('quantity_base');
        $received = (float) $po->lines->sum('received_quantity_base');

        // Tiny epsilon so 4dp rounding never leaves a PO stuck one crumb short.
        $status = match (true) {
            $received <= PurchaseOrder::EPSILON => PurchaseOrder::STATUS_CONFIRMED,
            $received + PurchaseOrder::EPSILON >= $ordered => PurchaseOrder::STATUS_RECEIVED,
            default => PurchaseOrder::STATUS_PARTIALLY_RECEIVED,
        };

        if ($po->status !== PurchaseOrder::STATUS_CANCELLED && $po->status !== $status) {
            $po->update([
                'status' => $status,
                'completed_at' => $status === PurchaseOrder::STATUS_RECEIVED ? now() : null,
            ]);
        }

        return $po;
    }

    /**
     * Replace every line and re-total the order.
     *
     * Only reachable on a draft, and a draft has no receipts against it, so
     * there is no receiving history to preserve here.
     *
     * @param  list<array{inventory_item_id:int, unit_id:int, quantity:float|int, unit_price:int, tax_rate?:float}>  $lines
     */
    protected function replaceLines(PurchaseOrder $po, array $lines): void
    {
        if ($lines === []) {
            throw new RuntimeException('A purchase order needs at least one item.');
        }

        $po->lines()->delete();

        $subtotal = 0;
        $taxTotal = 0;

        foreach ($lines as $line) {
            $item = InventoryItem::findOrFail($line['inventory_item_id']);
            $quantity = (float) $line['quantity'];

            if ($quantity <= 0) {
                throw new RuntimeException("Ordered quantity for {$item->name} must be greater than zero.");
            }

            $quantityBase = $this->units->toBase($quantity, (int) $line['unit_id'], (int) $item->base_unit_id);
            $unitPrice = (int) $line['unit_price'];
            $lineTotal = (int) round($quantity * $unitPrice);

            // Tax per line, so an order can mix zero-rated produce with
            // standard-rated packaging.
            $taxRate = round((float) ($line['tax_rate'] ?? 0), 2);
            $taxAmount = (int) round($lineTotal * $taxRate / 100);

            PurchaseOrderLine::create([
                'purchase_order_id' => $po->id,
                'inventory_item_id' => $item->id,
                'unit_id' => (int) $line['unit_id'],
                'quantity' => $quantity,
                'quantity_base' => $quantityBase,
                // What was ordered short-dated to. The delivery may arrive with
                // a different date and that one wins — this is the expectation,
                // and the default the receiving screen offers.
                'expiry_date' => $line['expiry_date'] ?? null,
                'unit_price' => $unitPrice,
                'line_total' => $lineTotal,
                'tax_rate' => $taxRate,
                'tax_amount' => $taxAmount,
                'received_quantity_base' => 0,
            ]);

            $subtotal += $lineTotal;
            $taxTotal += $taxAmount;
        }

        $po->update([
            'subtotal' => $subtotal,
            'tax_total' => $taxTotal,
            'total' => $subtotal + $taxTotal,
        ]);
    }
}
