<?php

namespace App\Http\Controllers\Api\V1\Inventory;

use App\Http\Controllers\Controller;
use App\Models\StockCount;
use App\Models\StockCountLine;
use App\Services\StockCountService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use RuntimeException;

/**
 * Stock counts (req Phase 6): freeze theoretical, enter counted, post the
 * variances as count_correction movements. A posted count is read-only.
 */
class StockCountController extends Controller
{
    public function __construct(protected StockCountService $counts)
    {
    }

    public function index(Request $request): JsonResponse
    {
        $query = StockCount::with(['creator', 'poster', 'branch'])->latest('id');

        if ($status = $request->query('status')) {
            $query->where('status', $status);
        }
        if ($from = $request->query('from')) {
            $query->whereDate('business_date', '>=', $from);
        }
        if ($to = $request->query('to')) {
            $query->whereDate('business_date', '<=', $to);
        }

        $rows = $query->limit(100)->get();

        // The variance a posted count actually booked — the figure that says
        // whether counting is finding anything worth the walk round the store.
        $postedIds = $rows->where('status', StockCount::STATUS_POSTED)->pluck('id');
        $variance = $postedIds->isEmpty()
            ? 0
            : (int) StockCountLine::whereIn('stock_count_id', $postedIds)->sum('variance_value');

        return response()->json([
            'data' => $rows->map(fn (StockCount $c) => $this->summary($c)),
            'meta' => [
                'statuses' => [
                    StockCount::STATUS_OPEN => 'Open',
                    StockCount::STATUS_POSTED => 'Posted',
                    StockCount::STATUS_CANCELLED => 'Cancelled',
                ],
                'kpis' => [
                    'total' => $rows->count(),
                    'open' => $rows->where('status', StockCount::STATUS_OPEN)->count(),
                    'posted' => $rows->where('status', StockCount::STATUS_POSTED)->count(),
                    // Negative when counts are finding less than the books say.
                    'variance_value' => $variance,
                ],
            ],
        ]);
    }

    public function show(StockCount $stockCount): JsonResponse
    {
        return response()->json(['data' => $this->payload($stockCount)]);
    }

    /** Open a count sheet — this is what freezes the theoretical quantities. */
    public function store(Request $request): JsonResponse
    {
        $tenantId = $request->user()->tenant_id;

        $data = $request->validate([
            'business_date' => ['nullable', 'date'],
            'notes' => ['nullable', 'string', 'max:255'],
            'inventory_item_ids' => ['nullable', 'array'],
            'inventory_item_ids.*' => [Rule::exists('inventory_items', 'id')->where('tenant_id', $tenantId)],
        ]);

        try {
            $count = $this->counts->open([
                'business_date' => $data['business_date'] ?? null,
                'notes' => $data['notes'] ?? null,
                'branch_id' => $request->attributes->get('branch_id'),
                'created_by' => $request->user()->id,
                'tenant_id' => $tenantId,
            ], $data['inventory_item_ids'] ?? null);
        } catch (RuntimeException $e) {
            abort(422, $e->getMessage());
        }

        return response()->json(['data' => $this->payload($count)], 201);
    }

    /** Save counted quantities against an open sheet. */
    public function update(Request $request, StockCount $stockCount): JsonResponse
    {
        $data = $request->validate([
            'lines' => ['required', 'array', 'min:1'],
            'lines.*.id' => ['required', 'integer'],
            'lines.*.counted_base' => ['present', 'nullable', 'numeric', 'min:0'],
            'lines.*.note' => ['nullable', 'string', 'max:255'],
        ]);

        try {
            $count = $this->counts->save($stockCount, $data['lines']);
        } catch (RuntimeException $e) {
            abort(422, $e->getMessage());
        }

        return response()->json(['data' => $this->payload($count)]);
    }

    public function post(Request $request, StockCount $stockCount): JsonResponse
    {
        try {
            $count = $this->counts->post($stockCount, $request->user()->id);
        } catch (RuntimeException $e) {
            abort(422, $e->getMessage());
        }

        return response()->json(['data' => $this->payload($count)]);
    }

    public function cancel(StockCount $stockCount): JsonResponse
    {
        try {
            $this->counts->cancel($stockCount);
        } catch (RuntimeException $e) {
            abort(422, $e->getMessage());
        }

        return response()->json(['data' => $this->payload($stockCount->fresh())]);
    }

    protected function summary(StockCount $c): array
    {
        return [
            'id' => $c->id,
            'number' => $c->number,
            'branch_id' => $c->branch_id,
            'branch' => $c->branch?->name,
            'status' => $c->status,
            'business_date' => optional($c->business_date)->toDateString(),
            'notes' => $c->notes,
            'posted_at' => optional($c->posted_at)->toIso8601String(),
            'posted_by' => $c->poster?->name,
            'created_by' => $c->creator?->name,
            // The one journal entry a posted count wrote for all its variances.
            'journal_reference' => $c->journal_reference,
        ];
    }

    protected function payload(StockCount $c): array
    {
        $c->load(['creator', 'poster', 'branch', 'lines.inventoryItem.baseUnit']);

        $open = $c->isOpen();
        $branchId = $c->branch_id !== null ? (int) $c->branch_id : null;
        $lines = $c->lines->map(fn (StockCountLine $l) => [
            'id' => $l->id,
            'inventory_item_id' => $l->inventory_item_id,
            'item' => $l->inventoryItem?->name,
            'sku' => $l->inventoryItem?->sku,
            'base_unit' => $l->inventoryItem?->baseUnit?->code,
            'theoretical_base' => (float) $l->theoretical_base,
            'on_hand_base' => $open && $l->inventoryItem
                ? $this->counts->onHandNow($l->inventoryItem, $c->branch_id !== null ? (int) $c->branch_id : null)
                : (float) $l->theoretical_base,
            'counted_base' => $l->counted_base === null ? null : (float) $l->counted_base,
            'variance_base' => (float) $l->variance_base,
            'unit_cost' => (float) $l->unit_cost,
            'variance_value' => (int) $l->variance_value,
            // While open, the batches a shortfall would eat, so the sheet can
            // price it live at batch cost exactly as posting will.
            'costing' => $open && $l->inventoryItem
                ? $this->counts->costLayers($l->inventoryItem, $branchId, (float) $l->unit_cost)
                : null,
            'note' => $l->note,
        ]);

        return $this->summary($c) + [
            'is_open' => $c->isOpen(),
            'lines' => $lines->all(),
            'totals' => [
                'lines' => $lines->count(),
                'counted_lines' => $lines->whereNotNull('counted_base')->count(),
                'variance_value' => (int) $lines->sum('variance_value'),
                // Shortfalls and surpluses are different stories, so the sheet
                // shows both rather than a net that hides them.
                'shortfall_value' => (int) $lines->where('variance_value', '<', 0)->sum('variance_value'),
                'surplus_value' => (int) $lines->where('variance_value', '>', 0)->sum('variance_value'),
                'variance_lines' => $lines->filter(fn ($l) => (int) $l['variance_value'] !== 0)->count(),
            ],
        ];
    }
}