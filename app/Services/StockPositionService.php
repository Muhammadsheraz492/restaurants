<?php

namespace App\Services;

use App\Models\InventoryItem;
use App\Models\Stock;
use App\Models\StockMovement;
use Illuminate\Support\Collection;

/**
 * One item's whole stock position: the batches on the shelf and the ledger
 * that got them there.
 *
 * Two screens ask for exactly this — the stock item page and the catalogue
 * item page — and they must never answer differently, so the assembly lives
 * here rather than in each controller.
 */
class StockPositionService
{
    /** @return array<string, mixed> */
    public function for(InventoryItem $item, int $movementLimit = 200): array
    {
        $item->loadMissing(['baseUnit', 'category']);

        $batches = Stock::where('inventory_item_id', $item->id)->with('branch')->fefo()->get();

        $movements = StockMovement::where('inventory_item_id', $item->id)
            ->with(['creator', 'branch'])
            ->latest('business_date')
            ->latest('id')
            ->limit($movementLimit)
            ->get();

        $metrics = $this->metrics($item, $batches);
        $onHand = $metrics['on_hand_base'];
        $cost = $metrics['cost_per_base_unit'];
        $live = $batches->where('quantity_base', '>', 0);
        // The soonest a batch with stock left on it goes off.
        $nextExpiry = $live->whereNotNull('expiry_date')->sortBy('expiry_date')->first();

        return [
            'id' => $item->id,
            'name' => $item->name,
            'sku' => $item->sku,
            'category' => $item->category?->name,
            'category_id' => $item->category_id,
            'base_unit' => $item->baseUnit?->code,
            'base_unit_id' => $item->base_unit_id,
            'track_expiry' => (bool) $item->track_expiry,
            'allow_negative' => (bool) $item->allow_negative,
            'is_active' => (bool) $item->is_active,
            'branch' => $metrics['branch'],
            'branches' => $metrics['branches'],
            'on_hand_base' => $onHand,
            'reorder_level_base' => (float) $item->reorder_level_base,
            'cost_per_base_unit' => $cost,
            'selling_price' => $this->sellingPrice($batches),
            'value' => $metrics['value'],
            'stock_status' => $metrics['stock_status'],
            'batches' => $batches->map(fn (Stock $s) => [
                'id' => $s->id,
                'batch_number' => $s->batch_number,
                'branch' => $s->branch?->name,
                'expiry_date' => optional($s->expiry_date)->toDateString(),
                'days_to_expiry' => $s->daysToExpiry(),
                'is_expired' => $s->isExpired(),
                'quantity_base' => (float) $s->quantity_base,
                'unit_cost' => (float) $s->unit_cost,
                'selling_price' => $s->selling_price === null ? null : (int) $s->selling_price,
                'value' => $s->value(),
                'received_at' => optional($s->received_at)->toDateString(),
            ])->values(),
            'movements' => $movements->map(fn (StockMovement $m) => [
                'id' => $m->id,
                'business_date' => optional($m->business_date)->toDateString(),
                'type' => $m->type,
                'type_label' => StockMovement::label($m->type),
                'direction' => $m->direction(),
                'quantity_base' => (float) $m->quantity_base,
                'unit_cost' => (float) $m->unit_cost,
                'value' => (int) $m->value,
                'reason' => $m->reason,
                'branch' => $m->branch?->name,
                'journal_reference' => $m->journal_reference,
                'created_by' => $m->creator?->name,
            ])->values(),
            'kpis' => [
                'on_hand_base' => $onHand,
                'value' => $metrics['value'],
                'batches' => $live->count(),
                'expired_value' => (int) $live->filter(fn (Stock $s) => $s->isExpired())->sum(fn (Stock $s) => $s->value()),
                'next_expiry' => optional($nextExpiry?->expiry_date)->toDateString(),
                'days_to_expiry' => $nextExpiry?->daysToExpiry(),
                // If the layers and the cached total ever drift, say so rather
                // than quietly showing two different numbers on one screen.
                'batch_quantity' => round((float) $batches->sum(fn (Stock $s) => (float) $s->quantity_base), 4),
            ],
        ];
    }

    /**
     * Calculate a position from the stock layers already narrowed by the
     * branch scope. InventoryItem's cached totals are tenant-wide and must not
     * be used for a branch screen.
     *
     * @param  Collection<int, Stock>  $batches
     * @return array{on_hand_base:float,cost_per_base_unit:float,value:int,stock_status:string,branch:string,branches:list<array{id:int|null,name:string}>}
     */
    public function metrics(InventoryItem $item, Collection $batches, ?bool $hasAnyLayers = null): array
    {
        $onHand = round((float) $batches->sum(fn (Stock $stock) => (float) $stock->quantity_base), 4);
        $value = (int) round($batches->sum(fn (Stock $stock) => (float) $stock->quantity_base * (float) $stock->unit_cost));
        $cost = $onHand > 0
            ? round($value / $onHand, 4)
            : (float) $item->cost_per_base_unit;

        // Before batch tracking existed, some items only had the cached
        // tenant total. Keep those items readable until their first stock
        // mutation materialises a layer, but never use this fallback when
        // layers exist in another branch.
        if ($hasAnyLayers === null) {
            $hasAnyLayers = Stock::withoutGlobalScopes()
                ->where('tenant_id', $item->tenant_id)
                ->where('inventory_item_id', $item->id)
                ->exists();
        }

        if (! $hasAnyLayers) {
            $onHand = (float) $item->on_hand_base;
            $cost = (float) $item->cost_per_base_unit;
            $value = (int) round($onHand * $cost);
        }

        $branchRows = $batches
            ->map(fn (Stock $stock) => [
                'id' => $stock->branch_id === null ? null : (int) $stock->branch_id,
                'name' => $stock->branch?->name ?? 'Shared',
            ])
            ->unique(fn (array $branch) => ($branch['id'] ?? 'shared').':'.$branch['name'])
            ->values();

        $branches = $branchRows->all();

        return [
            'on_hand_base' => $onHand,
            'cost_per_base_unit' => $cost,
            'value' => $value,
            'stock_status' => $this->stockStatus($onHand, (float) $item->reorder_level_base),
            'branch' => $branchRows->isNotEmpty() ? $branchRows->pluck('name')->implode(', ') : $this->contextBranchLabel(),
            'branches' => $branches,
        ];
    }

    protected function stockStatus(float $onHand, float $reorderLevel): string
    {
        if ($onHand <= 0) {
            return 'out_of_stock';
        }

        return $reorderLevel > 0 && $onHand <= $reorderLevel ? 'low_stock' : 'in_stock';
    }

    protected function contextBranchLabel(): string
    {
        $user = auth()->user();

        if (! $user) {
            return 'All branches';
        }

        if ($user->current_branch_id !== null) {
            return $user->currentBranch?->name ?? 'Current branch';
        }

        return $user->canViewAllBranches() ? 'All branches' : 'All assigned branches';
    }

    /**
     * What this item currently sells for.
     *
     * The price lives on the batch, and the batch that will be sold next is
     * the one FEFO reaches first — so that is the price the screens quote.
     * A batch with no price falls back to the most recent one that had any,
     * rather than reading as free.
     *
     * @param  \Illuminate\Support\Collection<int, Stock>  $batches
     */
    public function sellingPrice($batches): ?int
    {
        $next = $batches->first(fn (Stock $s) => (float) $s->quantity_base > 0 && $s->selling_price !== null);

        if ($next) {
            return (int) $next->selling_price;
        }

        $lastPriced = $batches->whereNotNull('selling_price')->sortByDesc('received_at')->first();

        return $lastPriced ? (int) $lastPriced->selling_price : null;
    }
}
