<?php

namespace App\Services;

use App\Models\InventoryItem;
use App\Models\StockMovement;
use App\Models\Wastage;
use App\Models\WastageLine;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/**
 * Write-offs. Posting a wastage document writes one NEGATIVE `wastage` movement
 * per line at the item's current weighted-average cost, carrying the line's
 * reason code onto the ledger row so wastage-by-reason reports need no join
 * back to this table.
 */
class WastageService
{
    public function __construct(
        protected UnitConverter $units,
        protected StockMovementService $stock,
        protected DocumentNumberService $numbers,
        protected BusinessDayService $businessDays,
    ) {
    }

    /**
     * @param  array{business_date?:string|null, notes?:string|null, branch_id?:int|null, created_by?:int|null, tenant_id?:int|null}  $data
     * @param  list<array{inventory_item_id:int, unit_id:int, quantity:float|int, reason_code:string, reason?:string|null}>  $lines
     */
    public function post(array $data, array $lines): Wastage
    {
        if ($lines === []) {
            throw new RuntimeException('A wastage document needs at least one line.');
        }

        return $this->numbers->locked(Wastage::class, fn () => DB::transaction(function () use ($data, $lines) {
            $branchId = $data['branch_id'] ?? null;
            $businessDate = $data['business_date']
                ?? $this->businessDays->businessDateFor(
                    (int) ($data['tenant_id'] ?? 0),
                    $branchId
                )->toDateString();

            $wastage = Wastage::create([
                'branch_id' => $branchId,
                'number' => $this->numbers->next(Wastage::class, 'WST-'),
                'business_date' => $businessDate,
                'notes' => $data['notes'] ?? null,
                'total_value' => 0,
                'created_by' => $data['created_by'] ?? null,
            ]);

            $totalValue = 0;

            foreach ($lines as $line) {
                $item = InventoryItem::findOrFail($line['inventory_item_id']);
                $quantity = (float) $line['quantity'];

                if ($quantity <= 0) {
                    throw new RuntimeException("Wasted quantity for {$item->name} must be greater than zero.");
                }

                if (! in_array($line['reason_code'], Wastage::reasonCodes(), true)) {
                    throw new RuntimeException("Unknown wastage reason: {$line['reason_code']}.");
                }

                $quantityBase = $this->units->toBase($quantity, (int) $line['unit_id'], (int) $item->base_unit_id);
                $unitCost = (float) $item->cost_per_base_unit;
                $value = (int) round($quantityBase * $unitCost);

                $wastageLine = WastageLine::create([
                    'wastage_id' => $wastage->id,
                    'inventory_item_id' => $item->id,
                    'unit_id' => (int) $line['unit_id'],
                    'quantity' => $quantity,
                    'quantity_base' => $quantityBase,
                    'reason_code' => $line['reason_code'],
                    'reason' => $line['reason'] ?? null,
                    'unit_cost' => $unitCost,
                    'value' => $value,
                ]);

                // Negative: waste leaves the building.
                $movement = $this->stock->record($item, StockMovement::TYPE_WASTAGE, -$quantityBase, [
                    'branch_id' => $branchId,
                    'unit_cost' => $unitCost,
                    'source' => $wastage,
                    'reason_code' => $line['reason_code'],
                    'reason' => $line['reason'] ?? $wastage->number,
                    'business_date' => $businessDate,
                    'created_by' => $data['created_by'] ?? null,
                    'within_on_hand' => true,
                ]);
                $value = abs((int) $movement->value);
                $wastageLine->update(['unit_cost' => (float) $movement->unit_cost, 'value' => $value]);

                $totalValue += $value;
            }

            $wastage->update(['total_value' => $totalValue]);

            return $wastage->fresh(['lines']);
        }));
    }
}