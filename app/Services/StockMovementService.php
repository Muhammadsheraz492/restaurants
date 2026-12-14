<?php

namespace App\Services;

use App\Models\InventoryItem;
use App\Models\Stock;
use App\Models\StockMovement;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/**
 * The single writer for the stock ledger. Every stock change goes through
 * record(): it appends an immutable stock_movements row, moves the batch rows
 * in `stocks`, and keeps the item's cached on_hand_base equal to their sum —
 * all in one transaction. Quantities are always in the item's BASE unit —
 * callers convert purchase/recipe units to base first (see UnitConverter and
 * recipe_lines.quantity_base).
 *
 * Stock arrives in BATCHES: a delivery creates its own layer carrying what it
 * cost and when it goes off, so a dearer delivery does not silently re-value
 * what is already on the shelf. Stock leaves FEFO — earliest expiry first,
 * then oldest arrival — which is how a kitchen works through a store, and the
 * movement is valued at what those layers actually cost.
 */
class StockMovementService
{
    protected const EPSILON = 0.000000005;
    public function __construct(
        protected BusinessDayService $businessDays,
        protected LedgerService $ledger,
    ) {
    }

    /**
     * Append one signed movement (+ increases stock, - decreases), move the
     * batch layers behind it, and update on-hand.
     *
     * The movement is valued at what it moved on the batch layers: stock going
     * in at the cost it arrives at (the caller's unit_cost, else the item's
     * average), stock going out at what the consumed layers cost. A caller's
     * unit_cost going OUT only prices a shortfall no layer can cover — it never
     * overrides what the layers actually lost, or the ledger would book a
     * different figure than the stock value drops by.
     *
     * Movements whose TYPE carries a cost — wastage, breakage, a staff meal, a
     * correction, opening stock — also post to the ledger, so food thrown away
     * shows up in the P&L instead of quietly vanishing off the shelf. Purchases,
     * sales and returns post nothing here: their own documents already did.
     * `post_to_ledger => false` opts a caller out, for a document that posts
     * one entry of its own covering every line (a stock count does this).
     *
     * @param  array{
     *   unit_cost?: float|int, branch_id?: int|null, source?: Model,
     *   reason_code?: string|null, reason?: string|null,
     *   business_date?: string, created_by?: int|null, post_to_ledger?: bool,
     *   batch_number?: string|null, expiry_date?: string|null,
     *   selling_price?: int|null, within_on_hand?: bool
     * }  $opts
     */
    public function record(InventoryItem $item, string $type, float $quantityBase, array $opts = []): StockMovement
    {
        $branchId = $opts['branch_id'] ?? null;
        $businessDate = $opts['business_date']
            ?? $this->businessDays->businessDateFor($item->tenant_id, $branchId)->toDateString();
        $source = $opts['source'] ?? null;

        return DB::transaction(function () use ($item, $type, $quantityBase, $branchId, $businessDate, $source, $opts) {
            $this->materializeLegacyStock($item, $branchId);

            if (($opts['within_on_hand'] ?? false) && $quantityBase < 0) {
                $this->assertOnHand($item, -$quantityBase, $branchId);
            }

            $layer = $quantityBase >= 0
                ? $this->addToBatch($item, $quantityBase, $branchId, $opts)
                : $this->consumeBatches($item, -$quantityBase, $branchId, $opts);

            // The movement is worth exactly what it changed on the layers, so
            // what the ledger books and the stock value never drift apart.
            $unitCost = $layer['unit_cost'];
            $value = $layer['value'] ?? (int) round($quantityBase * $unitCost);

            $movement = StockMovement::create([
                'tenant_id' => $item->tenant_id,
                'branch_id' => $branchId,
                'inventory_item_id' => $item->id,
                // Null when one event drew on several layers — the movement
                // then carries their blended cost rather than any one layer's.
                'stock_id' => $layer['stock_id'],
                'type' => $type,
                'quantity_base' => $quantityBase,
                'unit_cost' => $unitCost,
                'value' => $value,
                'source_type' => $source?->getMorphClass(),
                'source_id' => $source?->getKey(),
                'reason_code' => $opts['reason_code'] ?? null,
                'reason' => $opts['reason'] ?? null,
                'business_date' => $businessDate,
                'created_by' => $opts['created_by'] ?? null,
            ]);

            // Move the cached on-hand by the same signed amount. A query-builder
            // update skips the tenant global scope and model events, and is
            // atomic at the DB level. sprintf keeps the literal at the column's
            // 8dp precision and avoids any scientific-notation surprises from
            // casting a float.
            DB::table('inventory_items')
                ->where('id', $item->id)
                ->update([
                    'on_hand_base' => DB::raw('on_hand_base + '.sprintf('%.8f', $quantityBase)),
                    'updated_at' => now(),
                ]);

            if ($opts['post_to_ledger'] ?? true) {
                // setRelation, not a fresh query: the item is already in hand
                // and the posting only wants its name for the narration.
                $movement->setRelation('inventoryItem', $item);

                $reference = $this->ledger->postStockMovement($movement, $opts['created_by'] ?? null);

                if ($reference !== null) {
                    $movement->forceFill(['journal_reference' => $reference])->save();
                }
            }

            return $movement;
        });
    }

    protected function assertOnHand(InventoryItem $item, float $quantityBase, ?int $branchId): void
    {
        // Lock the item to serialize concurrent movements, then calculate the
        // available quantity from layers in this branch. The item cache is a
        // tenant-wide aggregate and cannot answer this question.
        InventoryItem::whereKey($item->getKey())->lockForUpdate()->firstOrFail();

        $onHand = (float) Stock::where('inventory_item_id', $item->id)
            ->where(fn ($q) => $branchId === null
                ? $q->whereNull('branch_id')
                : $q->where('branch_id', $branchId)->orWhereNull('branch_id'))
            ->lockForUpdate()
            ->get()
            ->sum(fn (Stock $stock) => (float) $stock->quantity_base);

        if ($quantityBase > $onHand + 0.00005) {
            $shown = rtrim(rtrim(number_format(max(0.0, $onHand), 4, '.', ''), '0'), '.');

            throw new RuntimeException(
                "Only {$shown} of {$item->name} is on hand — record what actually left the shelf, or count the item first."
            );
        }
    }

    /**
     * Older inventory rows may have a cached quantity but no stock layer. On
     * the first movement, preserve that quantity in the active branch instead
     * of letting the new branch-aware ledger start from zero.
     */
    protected function materializeLegacyStock(InventoryItem $item, ?int $branchId): void
    {
        $hasLayers = Stock::withoutGlobalScopes()
            ->where('tenant_id', $item->tenant_id)
            ->where('inventory_item_id', $item->id)
            ->exists();

        if ($hasLayers || (float) $item->on_hand_base == 0.0) {
            return;
        }

        $quantity = (float) $item->on_hand_base;
        $unitCost = (float) $item->cost_per_base_unit;

        Stock::create([
            'tenant_id' => $item->tenant_id,
            'branch_id' => $branchId,
            'inventory_item_id' => $item->id,
            'quantity_base' => $quantity,
            'unit_cost' => round($unitCost, 4),
            'total_cost' => (int) round($quantity * $unitCost),
            'received_at' => now(),
        ]);
    }

    /**
     * Stock arriving: it joins its own batch, or an existing one when the same
     * delivery number and expiry come round again.
     *
     * A layer that already holds stock takes the blended cost of what it held
     * and what has just landed — within one batch that IS the cost, and it
     * keeps the layer's value equal to what was paid for it.
     *
     * @return array{stock_id:int|null, unit_cost:float, value:int}  value: paisa the layer gained
     */
    protected function addToBatch(InventoryItem $item, float $quantityBase, ?int $branchId, array $opts): array
    {
        $unitCost = (float) ($opts['unit_cost'] ?? $item->cost_per_base_unit);
        $batchNumber = $opts['batch_number'] ?? null;
        $expiryDate = $opts['expiry_date'] ?? null;
        $source = $opts['source'] ?? null;

        $layer = Stock::where('inventory_item_id', $item->id)
            // whereNull, not `= null`: a null branch would match nothing at all.
            ->where(fn ($q) => $branchId === null ? $q->whereNull('branch_id') : $q->where('branch_id', $branchId))
            ->where(fn ($q) => $batchNumber === null ? $q->whereNull('batch_number') : $q->where('batch_number', $batchNumber))
            ->where(fn ($q) => $expiryDate === null ? $q->whereNull('expiry_date') : $q->whereDate('expiry_date', $expiryDate))
            ->lockForUpdate()
            ->first();

        if ($layer) {
            $held = (float) $layer->quantity_base;
            $heldValue = (int) $layer->total_cost;
            $total = $held + $quantityBase;

            // Values are kept in whole paisa. A layer still holding stock grows
            // by exactly what arrives, so its value and the movement (and the
            // journal) move by the same paisa — rebuilding it from a rounded
            // blended unit cost lost or gained a paisa (INV-005). A layer that
            // had run down to zero (or below) is refilled at the new cost
            // outright, or a stale figure would haunt the fresh delivery.
            $newValue = ($held > 0 && $total > 0)
                ? $heldValue + (int) round($quantityBase * $unitCost)
                : (int) round($total * $unitCost);
            $blended = ($held > 0 && $total > 0) ? $newValue / $total : $unitCost;

            $layer->forceFill([
                'quantity_base' => $total,
                'unit_cost' => round($blended, 4),
                'total_cost' => $newValue,
                'selling_price' => $opts['selling_price'] ?? $layer->selling_price,
                'received_at' => $layer->received_at ?? now(),
            ])->save();

            // The movement is worth what the layer's value actually went up by.
            // Normally that is just the incoming cost; on an oversold layer the
            // hole is refilled at the new cost, so the gain is smaller (or
            // larger) than qty x cost and the ledger must book that, not more.
            $gained = $newValue - $heldValue;

            return [
                'stock_id' => $layer->id,
                'unit_cost' => $quantityBase > 0 ? round($gained / $quantityBase, 4) : round($unitCost, 4),
                'value' => $gained,
            ];
        }

        $layer = Stock::create([
            'branch_id' => $branchId,
            'inventory_item_id' => $item->id,
            'batch_number' => $batchNumber,
            'expiry_date' => $expiryDate,
            'quantity_base' => $quantityBase,
            'unit_cost' => round($unitCost, 4),
            'selling_price' => $opts['selling_price'] ?? null,
            'total_cost' => (int) round($quantityBase * $unitCost),
            'received_at' => now(),
            'source_type' => $source?->getMorphClass(),
            'source_id' => $source?->getKey(),
        ]);

        return ['stock_id' => $layer->id, 'unit_cost' => round($unitCost, 4), 'value' => (int) $layer->total_cost];
    }

    /**
     * Stock leaving: drawn FEFO off the layers that hold it.
     *
     * Whatever the layers cannot cover goes onto the loose layer, which is
     * allowed to run negative exactly as on-hand is — the two must agree even
     * when the shelf has been oversold, or the shortfall would hide.
     *
     * @return array{stock_id:int|null, unit_cost:float}
     */
    protected function consumeBatches(InventoryItem $item, float $quantityBase, ?int $branchId, array $opts): array
    {
        // Consume only this branch's layers, plus legacy shared layers. A
        // branch must never consume stock belonging to another branch.
        $batchNumber = $opts['batch_number'] ?? null;

        $layers = Stock::where('inventory_item_id', $item->id)
            ->where(fn ($q) => $branchId === null
                ? $q->whereNull('branch_id')
                : $q->where('branch_id', $branchId)->orWhereNull('branch_id'))
            ->available()
            ->when($batchNumber !== null, fn ($q) => $q->orderByRaw('CASE WHEN batch_number = ? THEN 0 ELSE 1 END', [$batchNumber]))
            ->fefo()
            ->lockForUpdate()
            ->get();

        $remaining = $quantityBase;
        $consumedValue = 0.0;
        $consumedQuantity = 0.0;
        $touched = [];

        foreach ($layers as $layer) {
            if ($remaining <= self::EPSILON) {
                break;
            }

            $take = min($remaining, (float) $layer->quantity_base);
            $left = (float) $layer->quantity_base - $take;

            $layer->forceFill([
                'quantity_base' => $left,
                'total_cost' => (int) round($left * (float) $layer->unit_cost),
            ])->save();

            $consumedValue += $take * (float) $layer->unit_cost;
            $consumedQuantity += $take;
            $remaining -= $take;
            $touched[] = $layer->id;
        }

        if ($remaining > self::EPSILON) {
            // Nothing left to draw on. The shortfall lands on the loose layer
            // at the item's average cost, so the books still balance against a
            // shelf that has been oversold.
            $shortfallCost = (float) ($opts['unit_cost'] ?? $item->cost_per_base_unit);
            $loose = $this->looseLayer($item, $branchId, $shortfallCost);

            $left = (float) $loose->quantity_base - $remaining;
            $loose->forceFill([
                'quantity_base' => $left,
                'total_cost' => (int) round($left * (float) $loose->unit_cost),
            ])->save();

            $consumedValue += $remaining * (float) $loose->unit_cost;
            $consumedQuantity += $remaining;
            $touched[] = $loose->id;
        }

        $unitCost = $consumedQuantity > 0
            ? $consumedValue / $consumedQuantity
            : (float) ($opts['unit_cost'] ?? $item->cost_per_base_unit);

        return [
            // One layer means the movement can name it; several means the cost
            // above is a blend and no single layer would be the truth.
            'stock_id' => count($touched) === 1 ? $touched[0] : null,
            'unit_cost' => round($unitCost, 4),
        ];
    }

    /** The batch-less layer an item falls back on, created if it has none. */
    protected function looseLayer(InventoryItem $item, ?int $branchId, float $unitCost): Stock
    {
        return Stock::where('inventory_item_id', $item->id)
            ->where(fn ($q) => $branchId === null ? $q->whereNull('branch_id') : $q->where('branch_id', $branchId))
            ->whereNull('batch_number')
            ->whereNull('expiry_date')
            ->lockForUpdate()
            ->first()
            ?? Stock::create([
                'branch_id' => $branchId,
                'inventory_item_id' => $item->id,
                'quantity_base' => 0,
                'unit_cost' => round($unitCost, 4),
                'total_cost' => 0,
                'received_at' => now(),
            ]);
    }
}