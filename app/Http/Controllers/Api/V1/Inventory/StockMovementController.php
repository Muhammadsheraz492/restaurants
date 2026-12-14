<?php

namespace App\Http\Controllers\Api\V1\Inventory;

use App\Http\Controllers\Concerns\PagedIndex;
use App\Http\Controllers\Controller;
use App\Models\InventoryItem;
use App\Models\StockMovement;
use App\Services\BusinessDayService;
use App\Services\StockMovementService;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use RuntimeException;

/**
 * The stock ledger as a screen of its own: every movement of every item, and
 * the place a person records one by hand.
 *
 * Wastage, breakage, a staff meal, a correction, opening stock — all of them
 * are one movement with a type that says why, rather than a separate document
 * per reason. Stock leaving the building this way is a real cost, so recording
 * it also posts to the journal (see LedgerService::postStockMovement); the
 * types produced by a delivery, a return, a sale or a count are written by
 * those documents and cannot be recorded here.
 */
class StockMovementController extends Controller
{
    use PagedIndex;

    public function __construct(
        protected StockMovementService $stock,
        protected BusinessDayService $businessDays,
    ) {
    }

    public function index(Request $request): JsonResponse
    {
        [$rows, $pagination] = $this->pageOf($request, $this->filtered($request)
            ->with(['inventoryItem.baseUnit', 'creator', 'branch'])
            ->latest('business_date')
            ->latest('id'), 500, [
                'business_date' => 'business_date',
                'item' => '(SELECT name FROM inventory_items WHERE inventory_items.id = stock_movements.inventory_item_id)',
                'type' => 'type',
                'quantity_base' => 'quantity_base',
                'value' => 'ABS(value)',
            ]);

        // Counted over the FILTERED ledger, not the whole of history, so the
        // cards and the table always tell the same story.
        $totals = $this->filtered($request)
            ->selectRaw('SUM(CASE WHEN quantity_base > 0 THEN value ELSE 0 END) as in_value')
            ->selectRaw('SUM(CASE WHEN quantity_base < 0 THEN ABS(value) ELSE 0 END) as out_value')
            ->selectRaw('COUNT(*) as entries')
            ->toBase()
            ->first();

        return response()->json([
            'data' => $rows->map(fn (StockMovement $m) => $this->row($m)),
            'meta' => [
                'types' => StockMovement::TYPE_LABELS,
                'manual_types' => $this->manualTypeOptions($request),
                'pagination' => $pagination,
                'kpis' => [
                    'entries' => (int) ($totals->entries ?? 0),
                    'in_value' => (int) ($totals->in_value ?? 0),
                    'out_value' => (int) ($totals->out_value ?? 0),
                    // What the ledger did to the value of the shelf overall.
                    'net_value' => (int) ($totals->in_value ?? 0) - (int) ($totals->out_value ?? 0),
                ],
            ],
        ]);
    }

    public function show(StockMovement $stockMovement): JsonResponse
    {
        $stockMovement->load(['inventoryItem.baseUnit', 'inventoryItem.category', 'creator', 'branch']);

        return response()->json(['data' => $this->row($stockMovement) + [
            'source_type' => $stockMovement->source_type ? class_basename((string) $stockMovement->source_type) : null,
            'source_id' => $stockMovement->source_id,
            'category' => $stockMovement->inventoryItem?->category?->name,
            'created_at' => optional($stockMovement->created_at)->toIso8601String(),
            // On-hand as it stands now — the ledger is append-only, so this is
            // the item's position today, not a balance frozen at the movement.
            'on_hand_base' => (float) ($stockMovement->inventoryItem?->on_hand_base ?? 0),
        ]]);
    }

    /**
     * Record one movement by hand.
     *
     * The quantity is always POSITIVE on the wire and always in the item's base
     * unit — the type decides the sign, so nobody has to remember that wastage
     * is typed as a negative number, and a unit that could be changed would
     * only invite a kilo of flour to be written off as a gram.
     */
    public function store(Request $request): JsonResponse
    {
        $tenantId = $request->user()->tenant_id;
        $branchId = $request->attributes->get('branch_id');
        $localToday = CarbonImmutable::now($this->businessDays->timezoneFor($tenantId, $branchId))->toDateString();

        $data = $request->validate([
            'inventory_item_id' => ['required', Rule::exists('inventory_items', 'id')->where('tenant_id', $tenantId)],
            'type' => ['required', Rule::in(StockMovement::manualTypes())],
            'quantity' => ['required', 'numeric', 'gt:0'],
            // Only meaningful for a type that can go either way.
            'direction' => ['nullable', Rule::in(['in', 'out'])],
            'business_date' => ['nullable', 'date', 'before_or_equal:'.$localToday],
            'reason' => ['nullable', 'string', 'max:255'],
        ], [
            'business_date.before_or_equal' => 'A stock movement cannot be dated in the future.',
        ]);

        if ($data['type'] !== StockMovement::TYPE_WASTAGE
            && ! $request->user()->can('inventory.stock.adjust')) {
            abort(403, 'You may record wastage, but not general stock adjustments.');
        }

        $direction = $this->directionFor($data['type'], $data['direction'] ?? null);
        $quantity = (float) $data['quantity'] * ($direction === 'out' ? -1 : 1);

        $item = InventoryItem::findOrFail($data['inventory_item_id']);
        if ($data['type'] === StockMovement::TYPE_OPENING
            && StockMovement::where('inventory_item_id', $item->id)->exists()) {
            throw ValidationException::withMessages([
                'type' => "{$item->name} already has stock history, so it cannot take opening stock. Record a delivery, or correct it with a stock count or an adjustment.",
            ]);
        }

        try {
        $movement = $this->stock->record($item, $data['type'], $quantity, [
            'branch_id' => $branchId,
            'business_date' => $data['business_date'] ?? null,
            'reason' => isset($data['reason']) && trim($data['reason']) !== '' ? trim($data['reason']) : null,
            'created_by' => $request->user()->id,
            'within_on_hand' => true,
        ]);
        } catch (RuntimeException $e) {
            throw ValidationException::withMessages(['quantity' => $e->getMessage()]);
        }

        $movement->load(['inventoryItem.baseUnit', 'creator', 'branch']);

        return response()->json(['data' => $this->row($movement)], 201);
    }

    /**
     * The quantity below which an item counts as running low. It is what makes
     * the Low stock card mean anything, so it is set from the same screen that
     * reads it rather than buried in the catalogue.
     */
    public function setReorderLevel(Request $request, InventoryItem $inventoryItem): JsonResponse
    {
        $data = $request->validate([
            'reorder_level_base' => ['required', 'numeric', 'min:0'],
        ]);

        $inventoryItem->update(['reorder_level_base' => (float) $data['reorder_level_base']]);

        return response()->json(['data' => [
            'id' => $inventoryItem->id,
            'reorder_level_base' => (float) $inventoryItem->reorder_level_base,
            'stock_status' => $inventoryItem->stockStatus(),
        ]]);
    }

    /** Which way a movement goes: the type decides unless it allows both. */
    protected function directionFor(string $type, ?string $asked): string
    {
        $fixed = StockMovement::directionFor($type);

        if ($fixed !== 'either') {
            return $fixed;
        }

        return $asked ?: 'out';
    }

    /** The ledger narrowed by whatever the screen asked for. */
    protected function filtered(Request $request)
    {
        $query = StockMovement::query();

        if ($from = $request->query('from')) {
            $query->whereDate('business_date', '>=', $from);
        }
        if ($to = $request->query('to')) {
            $query->whereDate('business_date', '<=', $to);
        }
        if ($type = $request->query('type')) {
            $query->where('type', $type);
        }
        if ($itemId = $request->query('inventory_item_id')) {
            $query->where('inventory_item_id', $itemId);
        }
        if ($direction = $request->query('direction')) {
            $direction === 'in'
                ? $query->where('quantity_base', '>', 0)
                : $query->where('quantity_base', '<', 0);
        }
        if ($q = trim((string) $request->query('q'))) {
            $query->where(fn ($w) => $w->where('reason', 'like', "%{$q}%")
                ->orWhere('reason_code', 'like', "%{$q}%")
                ->orWhere('journal_reference', 'like', "%{$q}%")
                ->orWhereHas('inventoryItem', fn ($i) => $i->where('name', 'like', "%{$q}%")
                    ->orWhere('sku', 'like', "%{$q}%")));
        }

        return $query;
    }

    /** Types a person may record, each with how it moves stock and what it costs. */
    protected function manualTypeOptions(Request $request): array
    {
        $types = collect(StockMovement::manualTypes());
        if (! $request->user()->can('inventory.stock.adjust')) {
            $types = $types->filter(fn (string $type) => $type === StockMovement::TYPE_WASTAGE);
        }

        return $types
            ->map(fn (string $type) => [
                'value' => $type,
                'label' => StockMovement::label($type),
                'direction' => StockMovement::directionFor($type),
                // Null means the movement changes the shelf but not the books.
                'account_code' => StockMovement::ACCOUNT_CODES[$type] ?? null,
            ])
            ->values()
            ->all();
    }

    protected function row(StockMovement $m): array
    {
        $quantity = (float) $m->quantity_base;

        return [
            'id' => $m->id,
            'business_date' => optional($m->business_date)->toDateString(),
            'type' => $m->type,
            'type_label' => StockMovement::label($m->type),
            'direction' => $m->direction(),
            'inventory_item_id' => $m->inventory_item_id,
            'item' => $m->inventoryItem?->name,
            'sku' => $m->inventoryItem?->sku,
            'base_unit' => $m->inventoryItem?->baseUnit?->code,
            'quantity_base' => $quantity,
            'unit_cost' => (float) $m->unit_cost,
            'value' => (int) $m->value,
            'reason_code' => $m->reason_code,
            'reason' => $m->reason,
            'branch' => $m->branch?->name,
            // The posting this movement produced, when its type carries a cost.
            'journal_reference' => $m->journal_reference,
            'created_by' => $m->creator?->name,
        ];
    }
}
