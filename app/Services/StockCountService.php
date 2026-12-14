<?php

namespace App\Services;

use App\Models\InventoryItem;
use App\Models\StockCount;
use App\Models\StockCountLine;
use App\Models\Stock;
use App\Models\StockMovement;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/**
 * Physical stock takes, in three moves:
 *
 *   open()   freezes the THEORETICAL on-hand (and cost) of every counted item
 *            onto the count's lines — the sheet the counter works against.
 *   save()   records counted quantities and recomputes each variance.
 *   post()   writes a `count_correction` movement for every non-zero variance,
 *            bringing on-hand into line with reality, then locks the count.
 *
 * A posted count is immutable: later corrections are new documents.
 */
class StockCountService
{
    public function __construct(
        protected StockMovementService $stock,
        protected DocumentNumberService $numbers,
        protected BusinessDayService $businessDays,
        protected LedgerService $ledger,
    ) {
    }

    /**
     * Open a count and freeze the theoretical figures. With no item ids given,
     * every active inventory item is counted.
     *
     * @param  array{business_date?:string|null, notes?:string|null, branch_id?:int|null, created_by?:int|null, tenant_id?:int|null}  $data
     * @param  list<int>|null  $inventoryItemIds
     */
    public function open(array $data, ?array $inventoryItemIds = null): StockCount
    {
        return $this->numbers->locked(StockCount::class, fn () => DB::transaction(function () use ($data, $inventoryItemIds) {
            $branchId = $data['branch_id'] ?? null;
            $businessDate = $data['business_date']
                ?? $this->businessDays->businessDateFor(
                    (int) ($data['tenant_id'] ?? 0),
                    $branchId
                )->toDateString();

            $count = StockCount::create([
                'branch_id' => $branchId,
                'number' => $this->numbers->next(StockCount::class, 'CNT-'),
                'status' => StockCount::STATUS_OPEN,
                'business_date' => $businessDate,
                'notes' => $data['notes'] ?? null,
                'created_by' => $data['created_by'] ?? null,
            ]);

            $items = InventoryItem::query()
                ->when($inventoryItemIds, fn ($q) => $q->whereIn('id', $inventoryItemIds))
                ->when(! $inventoryItemIds, fn ($q) => $q->where('is_active', true))
                ->orderBy('name')
                ->get();

            if ($items->isEmpty()) {
                throw new RuntimeException('There are no inventory items to count.');
            }

            foreach ($items as $item) {
                $position = $this->branchPosition($item, $branchId);

                StockCountLine::create([
                    'stock_count_id' => $count->id,
                    'inventory_item_id' => $item->id,
                    'theoretical_base' => $position['on_hand_base'],
                    'counted_base' => null,
                    'variance_base' => 0,
                    'unit_cost' => $position['unit_cost'],
                    'variance_value' => 0,
                ]);
            }

            return $count->fresh(['lines']);
        }));
    }

    /**
     * Save counted quantities against an open count. Lines not mentioned keep
     * whatever was entered before; a null count clears a line back to uncounted.
     *
     * @param  list<array{id:int, counted_base:float|int|null, note?:string|null}>  $lines
     */
    public function save(StockCount $count, array $lines): StockCount
    {
        $this->assertOpen($count);

        return DB::transaction(function () use ($count, $lines) {
            foreach ($lines as $input) {
                $line = StockCountLine::where('stock_count_id', $count->id)
                    ->findOrFail($input['id']);

                if (! array_key_exists('counted_base', $input)) {
                    throw new RuntimeException('Each counted line needs a counted quantity (or null to clear it).');
                }

                $counted = $input['counted_base'] === null || $input['counted_base'] === ''
                    ? null
                    : (float) $input['counted_base'];

                $variance = $counted === null ? 0.0 : $counted - (float) $line->theoretical_base;

                $line->update([
                    'counted_base' => $counted,
                    'variance_base' => $variance,
                    'variance_value' => $this->varianceValue(
                        $line->inventoryItem,
                        $count->branch_id !== null ? (int) $count->branch_id : null,
                        $variance,
                        (float) $line->unit_cost,
                    ),
                    'note' => $input['note'] ?? $line->note,
                ]);
            }

            return $count->fresh(['lines']);
        });
    }

    /**
     * Post the count: every counted line with a non-zero variance produces a
     * signed `count_correction` movement. Uncounted lines are left alone — not
     * counting an item is not the same as counting zero.
     */
    public function post(StockCount $count, ?int $userId = null): StockCount
    {
        $this->assertOpen($count);

        return DB::transaction(function () use ($count, $userId) {
            $count->load('lines');

            $counted = $count->lines->whereNotNull('counted_base');

            if ($counted->isEmpty()) {
                throw new RuntimeException('Enter at least one counted quantity before posting.');
            }

            foreach ($counted as $line) {
                $item = InventoryItem::lockForUpdate()->findOrFail($line->inventory_item_id);
                $theoretical = $this->branchPosition($item, (int) $count->branch_id)['on_hand_base'];
                $variance = (float) $line->counted_base - $theoretical;

                $line->update([
                    'theoretical_base' => $theoretical,
                    'variance_base' => $variance,
                    'variance_value' => (int) round($variance * (float) $line->unit_cost),
                ]);

                if (abs($variance) < 0.0001) {
                    continue;
                }

                $movement = $this->stock->record($item, StockMovement::TYPE_COUNT_CORRECTION, $variance, [
                    'branch_id' => $count->branch_id,
                    'unit_cost' => (float) $line->unit_cost,
                    'source' => $count,
                    'reason_code' => 'stock_count',
                    'reason' => $line->note ?: $count->number,
                    'business_date' => optional($count->business_date)->toDateString(),
                    'created_by' => $userId,
                    // The count posts one entry of its own, below, covering
                    // every line — a journal entry per corrected item would
                    // bury the ledger for no extra truth.
                    'post_to_ledger' => false,
                ]);
                $line->update([
                    'unit_cost' => (float) $movement->unit_cost,
                    'variance_value' => (int) $movement->value,
                ]);
            }

            $count->update([
                'status' => StockCount::STATUS_POSTED,
                'posted_at' => now(),
                'posted_by' => $userId,
            ]);

            // What a count found missing is a loss and what it found extra is a
            // windfall — both belong in the P&L, not just on the shelf.
            $reference = $this->ledger->postStockCount($count->fresh(['lines']), $userId);

            if ($reference !== null) {
                $count->forceFill(['journal_reference' => $reference])->save();
            }

            return $count->fresh(['lines']);
        });
    }

    public function cancel(StockCount $count): StockCount
    {
        $this->assertOpen($count);

        $count->update(['status' => StockCount::STATUS_CANCELLED]);

        return $count;
    }

    protected function assertOpen(StockCount $count): void
    {
        if (! $count->isOpen()) {
            throw new RuntimeException('This stock count is closed and can no longer be changed.');
        }
    }

    /**
     * What a variance will book when posted. A surplus comes in at the sheet's
     * cost; a shortfall leaves FEFO at what the batches it eats cost — the same
     * walk StockMovementService::consumeBatches() makes, without moving stock.
     */
    public function varianceValue(?InventoryItem $item, ?int $branchId, float $variance, float $sheetCost): int
    {
        if ($item === null) {
            return (int) round($variance * $sheetCost);
        }

        $costing = $this->costLayers($item, $branchId, $sheetCost);

        if ($variance >= 0) {
            return (int) round($this->surplusValue($costing, $variance, $sheetCost));
        }
        $remaining = -$variance;
        $value = 0.0;

        foreach ($costing['layers'] as $layer) {
            if ($remaining <= 0) {
                break;
            }

            $take = min($remaining, $layer['quantity_base']);
            $value += $take * $layer['unit_cost'];
            $remaining -= $take;
        }

        $value += max(0.0, $remaining) * $costing['shortfall_cost'];

        return (int) round(-$value);
    }

    /**
     * The layers a shortfall would draw on, in FEFO order, and the cost of
     * whatever they cannot cover (the loose layer's, else the sheet's) — so
     * the count sheet can price a variance live exactly as posting will.
     *
     * @return array{layers:list<array{quantity_base:float,unit_cost:float}>,shortfall_cost:float,loose_quantity:float|null,loose_value:int|null}
     */
    public function costLayers(InventoryItem $item, ?int $branchId, float $sheetCost): array
    {
        $inBranch = fn ($q) => $branchId === null
            ? $q->whereNull('branch_id')
            : $q->where('branch_id', $branchId)->orWhereNull('branch_id');

        $layers = Stock::where('inventory_item_id', $item->id)
            ->where($inBranch)
            ->available()
            ->fefo()
            ->get(['quantity_base', 'unit_cost'])
            ->map(fn (Stock $s) => [
                'quantity_base' => (float) $s->quantity_base,
                'unit_cost' => (float) $s->unit_cost,
            ])
            ->values()
            ->all();

        $loose = Stock::where('inventory_item_id', $item->id)
            ->where(fn ($q) => $branchId === null ? $q->whereNull('branch_id') : $q->where('branch_id', $branchId))
            ->whereNull('batch_number')
            ->whereNull('expiry_date')
            ->first(['unit_cost', 'quantity_base', 'total_cost']);

        return [
            'layers' => $layers,
            'shortfall_cost' => $loose ? (float) $loose->unit_cost : $sheetCost,
            // A surplus lands on the loose layer; if that is oversold, refilling
            // the hole at the sheet's cost changes what the gain is worth.
            'loose_quantity' => $loose ? (float) $loose->quantity_base : null,
            'loose_value' => $loose ? (int) $loose->total_cost : null,
        ];
    }

    /**
     * What a surplus adds to the loose layer's value — the same sum
     * StockMovementService::addToBatch() books.
     *
     * @param  array{shortfall_cost:float,loose_quantity:float|null,loose_value:int|null}  $costing
     */
    protected function surplusValue(array $costing, float $quantity, float $cost): float
    {
        $held = $costing['loose_quantity'];

        if ($held === null) {
            return $quantity * $cost;
        }

        $total = $held + $quantity;
        if ($held > 0 && $total > 0) {
            return (float) round($quantity * $cost);
        }

        return (float) (round($total * $cost) - $costing['loose_value']);
    }

    public function onHandNow(InventoryItem $item, ?int $branchId): float
    {
        return $this->branchPosition($item, $branchId)['on_hand_base'];
    }

    /** @return array{on_hand_base:float,unit_cost:float} */
    protected function branchPosition(InventoryItem $item, ?int $branchId): array
    {
        $layers = Stock::where('inventory_item_id', $item->id)
            ->where(fn ($q) => $branchId === null
                ? $q->whereNull('branch_id')
                : $q->where('branch_id', $branchId)->orWhereNull('branch_id'))
            ->get(['quantity_base', 'unit_cost']);

        $onHand = (float) $layers->sum(fn (Stock $stock) => (float) $stock->quantity_base);
        $value = (float) $layers->sum(fn (Stock $stock) => (float) $stock->quantity_base * (float) $stock->unit_cost);

        if (! Stock::withoutGlobalScopes()
            ->where('tenant_id', $item->tenant_id)
            ->where('inventory_item_id', $item->id)
            ->exists()) {
            $onHand = (float) $item->on_hand_base;
            $value = $onHand * (float) $item->cost_per_base_unit;
        }

        return [
            'on_hand_base' => round($onHand, 4),
            'unit_cost' => $onHand > 0 ? round($value / $onHand, 4) : (float) $item->cost_per_base_unit,
        ];
    }
}