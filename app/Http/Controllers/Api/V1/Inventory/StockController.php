<?php

namespace App\Http\Controllers\Api\V1\Inventory;

use App\Http\Controllers\Concerns\PagedIndex;
use App\Http\Controllers\Controller;
use App\Models\InventoryItem;
use App\Models\Stock;
use App\Models\StockMovement;
use App\Services\StockMovementService;
use App\Services\StockPositionService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use RuntimeException;

/**
 * Live stock: on-hand quantities & valuation, a per-item ledger view, and a
 * manual adjustment that writes a signed `adjustment` movement through the
 * StockMovementService (the only writer of the ledger).
 */
class StockController extends Controller
{
    use PagedIndex;

    public function __construct(
        protected StockMovementService $stock,
        protected StockPositionService $position,
    ) {
    }

    /**
     * Stock levels: what is on the shelf, what it is worth, and what is
     * running out (value = on_hand × avg cost, paisa).
     *
     * The KPI counts are taken over EVERY item, not the filtered page — "3 out
     * of stock" has to mean three in the whole restaurant, or a search would
     * quietly reassure you that nothing is low.
     */
    public function onHand(Request $request): JsonResponse
    {
        $items = InventoryItem::with(['baseUnit', 'category'])->orderBy('name')->get();

        // The branch-scoped layers are the source of truth. InventoryItem's
        // cached on-hand and cost are tenant-wide aggregates.
        $batches = Stock::with('branch')
            ->whereIn('inventory_item_id', $items->pluck('id'))
            ->get()
            ->groupBy('inventory_item_id');
        $layeredItemIds = Stock::withoutGlobalScopes()
            ->where('tenant_id', $request->user()->tenant_id)
            ->whereIn('inventory_item_id', $items->pluck('id'))
            ->pluck('inventory_item_id')
            ->map(fn ($id) => (int) $id)
            ->flip();

        $rows = $items->map(function (InventoryItem $i) use ($batches, $layeredItemIds) {
            $layers = $batches->get($i->id, collect());
            $metrics = $this->position->metrics($i, $layers, $layeredItemIds->has((int) $i->id));
            $live = $layers->where('quantity_base', '>', 0);
            $nextExpiry = $live->whereNotNull('expiry_date')->sortBy('expiry_date')->first();

            return [
                'id' => $i->id,
                'name' => $i->name,
                'sku' => $i->sku,
                'category' => $i->category?->name,
                'base_unit' => $i->baseUnit?->code,
                'branch' => $metrics['branch'],
                'branches' => $metrics['branches'],
                'on_hand_base' => $metrics['on_hand_base'],
                'reorder_level_base' => (float) $i->reorder_level_base,
                'cost_per_base_unit' => $metrics['cost_per_base_unit'],
                'value' => $metrics['value'],
                'stock_status' => $metrics['stock_status'],
                // What the shelf is actually made of: how many batches, and
                // which one goes off first.
                'batches' => $live->count(),
                'next_expiry' => optional($nextExpiry?->expiry_date)->toDateString(),
                'days_to_expiry' => $nextExpiry?->daysToExpiry(),
                'is_active' => (bool) $i->is_active,
            ];
        });

        if ($status = $request->query('status')) {
            $visible = $rows->where('stock_status', $status)->values();
        } else {
            $visible = $rows;
        }

        if ($q = trim((string) $request->query('q'))) {
            $needle = mb_strtolower($q);
            $visible = $visible->filter(fn (array $r) => str_contains(mb_strtolower(
                $r['name'].' '.$r['sku'].' '.$r['category'],
            ), $needle))->values();
        }

        return response()->json([
            'data' => $visible,
            'meta' => [
                'total_value' => (int) $rows->sum('value'),
                'kpis' => [
                    'items' => $rows->count(),
                    'total_value' => (int) $rows->sum('value'),
                    'low_stock' => $rows->where('stock_status', 'low_stock')->count(),
                    'out_of_stock' => $rows->where('stock_status', 'out_of_stock')->count(),
                    // Batches with stock left that go off within the week, and
                    // anything already past its date.
                    'expiring_soon' => $rows->filter(
                        fn (array $r) => $r['days_to_expiry'] !== null && $r['days_to_expiry'] >= 0 && $r['days_to_expiry'] <= 7,
                    )->count(),
                    'expired' => $rows->filter(
                        fn (array $r) => $r['days_to_expiry'] !== null && $r['days_to_expiry'] < 0,
                    )->count(),
                ],
                'statuses' => [
                    'in_stock' => 'In stock',
                    'low_stock' => 'Low stock',
                    'out_of_stock' => 'Out of stock',
                ],
            ],
        ]);
    }

    /**
     * Everything about one item's stock: the batches actually on the shelf,
     * what they cost, when they go off, and the ledger that got them there.
     *
     * The batches ARE the stock — the item's on_hand_base is a cached total of
     * them — so the two are reported side by side: a gap between them means
     * something wrote to one without the other.
     */
    public function show(InventoryItem $inventoryItem): JsonResponse
    {
        return response()->json(['data' => $this->position->for($inventoryItem)]);
    }

    /** Recent ledger rows for one item (newest first). */
    public function movements(Request $request, InventoryItem $inventoryItem): JsonResponse
    {
        [$movements, $pagination] = $this->pageOf($request, StockMovement::where('inventory_item_id', $inventoryItem->id)
            ->with('creator')
            ->latest('id'), 200);

        $movements = $movements->map(fn (StockMovement $m) => [
                'id' => $m->id,
                'type' => $m->type,
                'type_label' => StockMovement::label($m->type),
                'journal_reference' => $m->journal_reference,
                'quantity_base' => (float) $m->quantity_base,
                'unit_cost' => (float) $m->unit_cost,
                'value' => (int) $m->value,
                'reason_code' => $m->reason_code,
                'reason' => $m->reason,
                'business_date' => optional($m->business_date)->toDateString(),
                'created_by' => $m->creator?->name,
                'created_at' => optional($m->created_at)->toIso8601String(),
            ]);

        return response()->json(['data' => $movements, 'meta' => ['pagination' => $pagination]]);
    }

    /**
     * Manually adjust an item's on-hand. Provide either a signed `delta` (base
     * units to add/remove) or an absolute `to` target (the delta is computed
     * from current on-hand). A reason is required — this is an audited correction,
     * distinct from a full stock count (Phase 6c).
     */
    public function adjust(Request $request): JsonResponse
    {
        $data = $request->validate([
            'inventory_item_id' => ['required', Rule::exists('inventory_items', 'id')->where('tenant_id', $request->user()->tenant_id)],
            'delta' => ['required_without:to', 'numeric'],
            'to' => ['required_without:delta', 'numeric', 'min:0'],
            'reason' => ['required', 'string', 'max:255'],
        ]);

        $item = InventoryItem::findOrFail($data['inventory_item_id']);

        $currentOnHand = (float) $this->position->for($item, 0)['on_hand_base'];

        $delta = array_key_exists('to', $data)
            ? (float) $data['to'] - $currentOnHand
            : (float) $data['delta'];

        if ($delta == 0.0) {
            return response()->json(['message' => 'No change — on-hand is already at that quantity.'], 422);
        }

        try {
            $movement = $this->stock->record($item, StockMovement::TYPE_ADJUSTMENT, $delta, [
                'branch_id' => $request->attributes->get('branch_id'),
                'reason_code' => 'manual_adjustment',
                'reason' => $data['reason'],
                'created_by' => $request->user()->id,
                // A correction down cannot take away more than is there.
                'within_on_hand' => true,
            ]);
        } catch (RuntimeException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }

        return response()->json([
            'data' => [
                'movement_id' => $movement->id,
                'inventory_item_id' => $item->id,
                'delta' => $delta,
                'on_hand_base' => (float) $this->position->for($item->fresh(), 0)['on_hand_base'],
            ],
        ], 201);
    }
}
