<?php

namespace App\Services;

use App\Models\GoodsReceiptLine;
use App\Models\InventoryItem;
use App\Models\PurchaseOrder;
use App\Models\PurchaseReturn;
use App\Models\PurchaseReturnLine;
use App\Models\StockMovement;
use App\Models\Supplier;
use App\Models\SupplierTransaction;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/**
 * Goods going back to a supplier.
 *
 * A return belongs to the SUPPLIER, not to one delivery — the operator picks a
 * supplier, then any of its items that are still on the shelf, and the return
 * is drawn out of the actual deliveries OLDEST-first (FIFO). Slicing by
 * delivery is what keeps the money right: each slice leaves at the price, tax
 * rate and cost that delivery arrived at, never at today's average.
 *
 * Lifecycle: DRAFT holds intent only — nothing has moved. CONFIRM is the act:
 * it re-checks every slice against the live shelf (a draft created yesterday
 * may have been overtaken by sales), clamps what shrank, refuses what is gone,
 * then reverses stock, credits the supplier and posts the journal entry.
 * Confirmed returns are immutable, exactly as receipts are.
 */
class PurchaseReturnService
{
    public function __construct(
        protected UnitConverter $units,
        protected StockMovementService $stock,
        protected DocumentNumberService $numbers,
        protected SupplierLedgerService $supplierLedger,
        protected LedgerService $ledger,
    ) {
    }

    /**
     * The delivered lines this supplier could still take back: every goods
     * receipt line from `$supplierId` (in `$branchId` when given) that has
     * something left to return, oldest delivery first.
     *
     * @return Collection<int, GoodsReceiptLine>
     */
    protected function slices(int $supplierId, ?int $branchId): Collection
    {
        return GoodsReceiptLine::query()
            ->whereHas('goodsReceipt', fn (Builder $q) => $q
                ->where('supplier_id', $supplierId)
                ->when($branchId, fn (Builder $sub) => $sub->where('branch_id', $branchId)))
            ->with(['inventoryItem', 'unit', 'goodsReceipt'])
            ->orderBy('goods_receipt_id')->orderBy('id')
            ->get()
            ->filter(fn (GoodsReceiptLine $l) => $l->returnableBase() > PurchaseOrder::EPSILON)
            ->values();
    }

    /**
     * What the return screen may offer for one supplier, one row per item.
     *
     * "Available" is the quantity that can physically leave the shelf: no more
     * than the item's CURRENT on-hand, and no more than this supplier has
     * delivered (and not already had returned). The unit shown is the purchase
     * unit of the delivery holding the largest returnable balance, and the
     * estimated unit price is the weighted gross (net + tax) of everything
     * this supplier still has coming back — the exact figure is settled by the
     * FIFO allocation, slice by slice.
     *
     * @return list<array<string, mixed>>
     */
    public function returnableItems(int $supplierId, ?int $branchId, ?string $search = null): array
    {
        $slices = $this->slices($supplierId, $branchId);

        if ($slices->isEmpty()) {
            return [];
        }

        $rows = [];

        $slices->groupBy('inventory_item_id')->each(function (Collection $group) use (&$rows) {
            $item = $group->first()->inventoryItem;
            $candidateBase = (float) $group->sum(fn ($l) => $l->returnableBase());
            $onHand = (float) $item->on_hand_base;
            $availableBase = max(0.0, min($candidateBase, $onHand));

            // The unit of the delivery that holds the most to return — the
            // natural unit to key a quantity in.
            $rowSlice = $group->sortByDesc(fn ($l) => $l->returnableBase())->first();
            $unit = $rowSlice->unit;
            $toBase = $this->factorToBase($item, $unit->id);

            // Weighted gross per base unit across what is still returnable, so
            // the estimate reflects the blend of delivery prices.
            $gross = 0.0;
            $weight = 0.0;

            foreach ($group as $slice) {
                $netPerBase = (float) $slice->unit_cost_base;
                $gross += $slice->returnableBase() * $netPerBase * (1 + (float) $slice->tax_rate / 100);
                $weight += $slice->returnableBase();
            }

            $estGrossPerBase = $weight > 0 ? $gross / $weight : 0.0;

            $rows[] = [
                'inventory_item_id' => $item->id,
                'name' => $item->name,
                'unit_id' => $unit->id,
                'unit' => $unit->code,
                'base_unit' => $item->baseUnit?->code ?? '',
                'available_base' => round($availableBase, 4),
                'available' => $toBase > 0 ? round($availableBase / $toBase, 4) : 0.0,
                // Whole paisa per purchase unit, tax included — an estimate.
                'est_unit_price' => (int) round($estGrossPerBase * $toBase),
                'is_out_of_stock' => $availableBase <= PurchaseOrder::EPSILON,
            ];
        });

        if ($search) {
            $needle = mb_strtolower(trim($search));
            $rows = array_values(array_filter($rows, fn ($r) => str_contains(mb_strtolower($r['name']), $needle)));
        }

        usort($rows, fn ($a, $b) => strcmp($a['name'], $b['name']));

        return $rows;
    }

    /**
     * Save a draft: allocate every requested item across the supplier's
     * deliveries and snapshot the slice rows. Nothing moves yet.
     *
     * @param  array{supplier_id:int, returned_at?:string|null, reason?:string, notes?:string|null, branch_id?:int|null, created_by?:int|null}  $data
     * @param  list<array{inventory_item_id:int, unit_id:int, quantity:float|string}>  $lines  quantity in the unit each line names
     */
    public function createDraft(array $data, array $lines): PurchaseReturn
    {
        $supplier = Supplier::findOrFail($data['supplier_id']);
        $branchId = $data['branch_id'] ?? null;

        $lines = $this->nonEmptyLines($lines);
        $allocated = $this->allocate($supplier, $branchId, $lines);

        return $this->numbers->locked(PurchaseReturn::class, fn () => DB::transaction(function () use ($data, $allocated, $branchId) {
            $returnedAt = $data['returned_at'] ?? BusinessDayService::today();

            $return = PurchaseReturn::create([
                'branch_id' => $branchId,
                'supplier_id' => $data['supplier_id'],
                'number' => $this->numbers->next(PurchaseReturn::class, 'PRTN-'),
                'returned_at' => $returnedAt,
                'business_date' => $returnedAt,
                'status' => PurchaseReturn::STATUS_DRAFT,
                'reason' => $data['reason'] ?? PurchaseReturn::REASON_OTHER,
                'notes' => $data['notes'] ?? null,
                'subtotal' => 0,
                'tax_total' => 0,
                'total' => 0,
                'created_by' => $data['created_by'] ?? null,
            ]);

            $this->writeSlices($return, $allocated);

            return $return->fresh(['lines', 'supplier']);
        }));
    }

    /**
     * Replace a draft's lines (and supplier, when it changed) and re-allocate.
     * Only a draft can be edited — a confirmed return is history.
     *
     * @param  array{supplier_id?:int, returned_at?:string|null, reason?:string, notes?:string|null}  $data
     * @param  list<array{inventory_item_id:int, unit_id:int, quantity:float|string}>  $lines
     */
    public function updateDraft(PurchaseReturn $return, array $data, array $lines): PurchaseReturn
    {
        if (! $return->isDraft()) {
            throw new RuntimeException('Only a draft can be edited — this return has already been confirmed.');
        }

        $lines = $this->nonEmptyLines($lines);
        $allocated = $this->allocate($return->supplier_id === (int) ($data['supplier_id'] ?? $return->supplier_id)
            ? $return->supplier
            : Supplier::findOrFail($data['supplier_id']), $return->branch_id, $lines);

        return DB::transaction(function () use ($return, $data, $allocated) {
            $return->lines()->delete();

            $return->update([
                'supplier_id' => $data['supplier_id'] ?? $return->supplier_id,
                'returned_at' => $data['returned_at'] ?? $return->returned_at->toDateString(),
                'business_date' => $data['returned_at'] ?? $return->returned_at->toDateString(),
                'reason' => $data['reason'] ?? $return->reason,
                'notes' => array_key_exists('notes', $data) ? $data['notes'] : $return->notes,
                'subtotal' => 0,
                'tax_total' => 0,
                'total' => 0,
            ]);

            $this->writeSlices($return, $allocated);

            return $return->fresh(['lines', 'supplier']);
        });
    }

    /**
     * Delete an unconfirmed draft. The number stays used, exactly as a draft
     * purchase order's does.
     */
    public function deleteDraft(PurchaseReturn $return): void
    {
        if (! $return->isDraft()) {
            throw new RuntimeException('Only a draft can be deleted — this return has already been confirmed.');
        }

        $return->delete();
    }

    /**
     * Post the draft: stock physically leaves, the supplier is owed less, and
     * the journal entry is written.
     *
     * The live shelf is re-checked slice by slice because a draft holds
     * intent, not stock — sales may have moved the very goods since it was
     * saved. What shrank is clamped and reported; what is gone entirely
     * refuses the confirm so the operator edits the draft instead.
     *
     * @return array{return_: PurchaseReturn, capped: list<array<string, mixed>>}
     */
    public function confirm(PurchaseReturn $return, ?int $userId = null): array
    {
        if (! $return->isDraft()) {
            throw new RuntimeException('This return has already been confirmed.');
        }

        $return->load(['lines.inventoryItem', 'lines.goodsReceiptLine.inventoryItem', 'lines.goodsReceiptLine.goodsReceipt', 'lines.unit']);

        if ($return->lines->isEmpty()) {
            throw new RuntimeException('Add at least one line before confirming this return.');
        }

        $capped = [];

        $posted = DB::transaction(function () use ($return, $userId, &$capped) {
            // How much of each item is physically on the shelf right now. One
            // budget per item for the whole document, so two lines of the same
            // item cannot each take the same stock.
            $budget = [];

            $subtotal = 0;
            $taxTotal = 0;

            foreach ($return->lines as $row) {
                $line = $row->goodsReceiptLine;

                // A delivered line that is being returned in another (already
                // confirmed) document is capped by its remaining returnable.
                $liveRemaining = $line->returnableBase();
                $budgetKey = (int) $row->inventory_item_id;

                if (! array_key_exists($budgetKey, $budget)) {
                    $budget[$budgetKey] = max(0.0, (float) $row->inventoryItem->fresh()->on_hand_base);
                }

                $wanted = (float) $row->quantity_base;
                $allowed = max(0.0, min($wanted, $liveRemaining, $budget[$budgetKey]));

                if ($allowed <= PurchaseOrder::EPSILON) {
                    throw new RuntimeException(
                        "{$row->inventoryItem->name} is no longer returnable — it has already left the shelf. Edit this draft and reduce or remove the line."
                    );
                }

                if ($allowed < $wanted - PurchaseOrder::EPSILON) {
                    $this->reslice($row, $allowed);
                    $capped[] = [
                        'name' => $row->inventoryItem->name,
                        'unit' => $row->unit?->code ?? '',
                        'from' => round($wanted / max(0.0001, $this->factorToBase($row->inventoryItem, (int) $row->unit_id)), 4),
                        'to' => round((float) $row->quantity, 4),
                    ];
                }

                $budget[$budgetKey] -= (float) $row->quantity_base;

                $subtotal += (int) $row->line_total;
                $taxTotal += (int) $row->tax_amount;
            }

            $return->forceFill([
                'subtotal' => $subtotal,
                'tax_total' => $taxTotal,
                'total' => $subtotal + $taxTotal,
            ])->save();

            $returnedAt = $return->returned_at?->toDateString() ?? BusinessDayService::today();

            foreach ($return->lines as $row) {
                $item = $row->inventoryItem;
                $quantityBase = (float) $row->quantity_base;
                $unitCostBase = (float) $row->unit_cost_base;

                // The stock physically leaves, valued at what THIS slice came
                // in at rather than at today's average — and drawn from that
                // delivery's own batch, so the layer that loses it is the one
                // that carries that cost.
                $this->stock->record($item, StockMovement::TYPE_PURCHASE_RETURN, -$quantityBase, [
                    'branch_id' => $return->branch_id,
                    'unit_cost' => $unitCostBase,
                    'batch_number' => $row->goodsReceiptLine?->goodsReceipt?->number,
                    'source' => $return,
                    'reason_code' => $return->reason,
                    'reason' => $return->number,
                    'business_date' => $returnedAt,
                    'created_by' => $userId,
                ]);

                $this->unwindAverageCost($item, $quantityBase, $unitCostBase);

                $row->goodsReceiptLine->update([
                    'returned_quantity_base' => (float) $row->goodsReceiptLine->returned_quantity_base + $quantityBase,
                ]);
            }

            $this->reduceDebt($return, $userId);

            $return->forceFill([
                'status' => PurchaseReturn::STATUS_CONFIRMED,
                'confirmed_at' => now(),
                'confirmed_by' => $userId,
            ])->save();

            return $return->fresh(['lines', 'supplier']);
        });

        return ['return_' => $posted, 'capped' => $capped];
    }

    /* ---- Allocation ------------------------------------------------------ */

    /**
     * Turn the requested item quantities into exact per-delivery slices.
     *
     * Each item's request is walked across that supplier's deliveries oldest
     * first. A slice is capped by how much of THAT delivery is still returnable
     * and by what is left of the item on the shelf, so a return can never send
     * back more than physically exists — and never more than this supplier
     * delivered. Anything that cannot be covered throws, naming the item and
     * the shortfall.
     *
     * @param  list<array{inventory_item_id:int, unit_id:int, quantity:float|string}>  $lines
     * @return list<array{line:GoodsReceiptLine, quantity_base:float}>
     */
    protected function allocate(Supplier $supplier, ?int $branchId, array $lines): array
    {
        $slices = $this->slices((int) $supplier->id, $branchId)->groupBy('inventory_item_id');
        $onHand = $this->onHandMap($lines);

        $allocated = [];

        foreach ($lines as $wanted) {
            $itemId = (int) $wanted['inventory_item_id'];
            $item = InventoryItem::findOrFail($itemId);

            if (! $slices->has($itemId)) {
                throw new RuntimeException("Nothing from {$supplier->name} is returnable for {$item->name}.");
            }

            // Slices() already walks the deliveries oldest-first; that FIFO
            // order is what allocation must keep, so the earliest delivery is
            // cleared before a later one is touched.
            $itemSlices = $slices[$itemId]->values();

            // Quantity is keyed in the unit this line names — the unit the
            // picker showed, or the unit of the slice a draft was saved in.
            $unitId = (int) $wanted['unit_id'];
            $unitCode = (string) (\App\Models\Unit::where('id', $unitId)->value('code') ?? '');
            $toBase = $this->factorToBase($item, $unitId);
            $wantedBase = $this->units->toBase((float) $wanted['quantity'], $unitId, (int) $item->base_unit_id);
            $budget = $onHand[$itemId] ?? 0.0;

            if ($wantedBase > $budget + PurchaseOrder::EPSILON) {
                throw new RuntimeException(
                    "Only ".$this->friendly($budget, $toBase, $unitCode)." of {$item->name} is on the shelf to return."
                );
            }

            foreach ($itemSlices as $slice) {
                if ($wantedBase <= PurchaseOrder::EPSILON) {
                    break;
                }

                $take = min($wantedBase, $slice->returnableBase());
                if ($take <= PurchaseOrder::EPSILON) {
                    continue;
                }

                $allocated[] = [
                    'line' => $slice,
                    'quantity_base' => $take,
                ];

                $wantedBase -= $take;
                $budget -= $take;
            }

            if ($wantedBase > PurchaseOrder::EPSILON) {
                $available = max(0.0, $this->availableFor($item, $itemSlices));
                throw new RuntimeException(
                    "Only ".$this->friendly($available, $toBase, $unitCode)." of {$item->name} can go back to {$supplier->name}."
                );
            }

            $onHand[$itemId] = $budget;
        }

        return $allocated;
    }

    /** on-hand of each requested item, read fresh and shared across the document. */
    protected function onHandMap(array $lines): array
    {
        $map = [];

        foreach ($lines as $wanted) {
            $id = (int) $wanted['inventory_item_id'];

            if (! array_key_exists($id, $map)) {
                $map[$id] = max(0.0, (float) InventoryItem::findOrFail($id)->on_hand_base);
            }
        }

        return $map;
    }

    /** The total still returnable from a set of slices, capped by on-hand. */
    protected function availableFor(InventoryItem $item, Collection $itemSlices): float
    {
        $candidate = (float) $itemSlices->sum(fn ($l) => $l->returnableBase());

        return min($candidate, max(0.0, (float) $item->fresh()->on_hand_base));
    }

    /** Persist the allocated slices as return lines with their exact values. */
    protected function writeSlices(PurchaseReturn $return, array $allocated): void
    {
        $subtotal = 0;
        $taxTotal = 0;

        foreach ($allocated as $slice) {
            /** @var GoodsReceiptLine $line */
            $line = $slice['line'];
            $quantityBase = (float) $slice['quantity_base'];
            $item = $line->inventoryItem;
            $toBase = $this->factorToBase($item, (int) $line->unit_id);

            // Back into the delivery's own purchase unit so the line reads the
            // way the goods were received.
            $quantity = $toBase > 0 ? $quantityBase / $toBase : 0.0;

            $net = (int) round($quantity * (int) $line->unit_price);
            $tax = (int) round($net * (float) $line->tax_rate / 100);

            $subtotal += $net;
            $taxTotal += $tax;

            PurchaseReturnLine::create([
                'purchase_return_id' => $return->id,
                'goods_receipt_line_id' => $line->id,
                'inventory_item_id' => $item->id,
                'unit_id' => (int) $line->unit_id,
                'quantity' => $quantity,
                'quantity_base' => $quantityBase,
                'unit_price' => (int) $line->unit_price,
                'line_total' => $net,
                'tax_rate' => (float) $line->tax_rate,
                'tax_amount' => $tax,
                'unit_cost_base' => (float) $line->unit_cost_base,
            ]);
        }

        $return->update([
            'subtotal' => $subtotal,
            'tax_total' => $taxTotal,
            'total' => $subtotal + $taxTotal,
        ]);
    }

    /** Re-fit a slice to a smaller base quantity at confirm time. */
    protected function reslice(PurchaseReturnLine $row, float $quantityBase): void
    {
        $toBase = $this->factorToBase($row->inventoryItem, (int) $row->unit_id);
        $quantity = $toBase > 0 ? $quantityBase / $toBase : 0.0;
        $net = (int) round($quantity * (int) $row->unit_price);
        $tax = (int) round($net * (float) $row->tax_rate / 100);

        $row->update([
            'quantity' => $quantity,
            'quantity_base' => $quantityBase,
            'line_total' => $net,
            'tax_amount' => $tax,
        ]);
    }

    /**
     * The goods have gone back, so the supplier is owed less.
     *
     * The statement row is written FIRST because the journal split depends on
     * the supplier's position before it — returning against a supplier who is
     * already square turns the credit into an advance we are holding, exactly
     * as an overpayment would.
     */
    protected function reduceDebt(PurchaseReturn $return, ?int $userId): void
    {
        if ((int) $return->total === 0) {
            return;
        }

        $row = $this->supplierLedger->debit($return->supplier, [
            'event' => SupplierTransaction::EVENT_RETURN,
            'amount' => (int) $return->total,
            'branch_id' => $return->branch_id,
            'reference' => $return->number,
            'transaction_date' => $return->returned_at?->toDateString() ?? BusinessDayService::today(),
            'note' => PurchaseReturn::reasons()[$return->reason] ?? $return->reason,
            'created_by' => $userId,
        ], $return);

        $this->supplierLedger->attachJournal(
            $row,
            $this->ledger->postPurchaseReturn($return, $row->balanceBefore(), $userId),
        );
    }

    /**
     * Take the returned value back out of the item's average cost.
     *
     * This is the inverse of the blend a receipt does: the value that leaves is
     * what the goods came in at, so the stock still on hand keeps the total
     * value it had minus exactly what went out the door.
     *
     *   new avg = (on_hand_before x old_avg - returned_qty x receipt_cost)
     *             / on_hand_after
     *
     * With nothing left on hand there is no average to hold, so the figure is
     * left alone rather than driven to zero or negative — the next delivery
     * sets it afresh.
     */
    protected function unwindAverageCost($item, float $returnedBase, float $receiptCostPerBase): void
    {
        $onHandAfter = (float) $item->fresh()->on_hand_base;
        $onHandBefore = $onHandAfter + $returnedBase;
        $oldAverage = (float) $item->cost_per_base_unit;

        if ($onHandAfter <= 0) {
            return;
        }

        $remainingValue = ($onHandBefore * $oldAverage) - ($returnedBase * $receiptCostPerBase);
        $newAverage = max(0, $remainingValue / $onHandAfter);

        // Query-builder update: skips the tenant scope and model events, and
        // never clobbers on_hand_base (owned by StockMovementService).
        DB::table('inventory_items')
            ->where('id', $item->id)
            ->update([
                'cost_per_base_unit' => round($newAverage, 4),
                'updated_at' => now(),
            ]);
    }

    /** base units held by one unit of `$unitId` for `$item`. */
    protected function factorToBase(InventoryItem $item, int $unitId): float
    {
        return $this->units->toBase(1.0, $unitId, (int) $item->base_unit_id);
    }

    /** Drop lines carrying no quantity, and refuse a document with none left. */
    protected function nonEmptyLines(array $lines): array
    {
        $lines = array_values(array_filter($lines, fn ($l) => (float) ($l['quantity'] ?? 0) > 0));

        if ($lines === []) {
            throw new RuntimeException('Enter a quantity against at least one item to return.');
        }

        return $lines;
    }

    /** A quantity for an error message: readable in its unit, never "1.0000 kg". */
    protected function friendly(float $baseQty, float $toBase, string $unit): string
    {
        $inUnit = $toBase > 0 ? $baseQty / $toBase : $baseQty;

        return trim(round($inUnit, 4).' '.$unit);
    }
}
