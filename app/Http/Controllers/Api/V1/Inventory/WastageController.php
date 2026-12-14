<?php

namespace App\Http\Controllers\Api\V1\Inventory;

use App\Http\Controllers\Concerns\PagedIndex;
use App\Http\Controllers\Controller;
use App\Models\Wastage;
use App\Models\WastageLine;
use App\Services\BusinessDayService;
use App\Services\WastageService;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use RuntimeException;

/**
 * Wastage documents (req Phase 6). Posting one is immediate and final: it
 * writes negative `wastage` movements at current average cost. Corrections are
 * new documents or stock adjustments, never edits.
 */
class WastageController extends Controller
{
    use PagedIndex;

    public function __construct(
        protected WastageService $wastage,
        protected BusinessDayService $businessDays,
    ) {
    }

    public function index(Request $request): JsonResponse
    {
        $query = Wastage::with('creator')->latest('id');

        if ($from = $request->query('from')) {
            $query->whereDate('business_date', '>=', $from);
        }
        if ($to = $request->query('to')) {
            $query->whereDate('business_date', '<=', $to);
        }

        return response()->json([
            'data' => ($page = $this->pageOf($request, $query, 200))[0]->map(fn (Wastage $w) => $this->summary($w)),
            'meta' => ['reason_codes' => Wastage::reasonCodes(), 'pagination' => $page[1]],
        ]);
    }

    public function show(Wastage $wastage): JsonResponse
    {
        return response()->json(['data' => $this->payload($wastage)]);
    }

    public function store(Request $request): JsonResponse
    {
        $tenantId = $request->user()->tenant_id;
        $localToday = CarbonImmutable::now(
            $this->businessDays->timezoneFor($tenantId, $request->attributes->get('branch_id'))
        )->toDateString();

        $data = $request->validate([
            'business_date' => ['nullable', 'date', 'before_or_equal:'.$localToday],
            'notes' => ['nullable', 'string', 'max:255'],
            'lines' => ['required', 'array', 'min:1'],
            'lines.*.inventory_item_id' => ['required', Rule::exists('inventory_items', 'id')->where('tenant_id', $tenantId)],
            'lines.*.unit_id' => ['required', Rule::exists('units', 'id')->where('tenant_id', $tenantId)],
            'lines.*.quantity' => ['required', 'numeric', 'gt:0'],
            'lines.*.reason_code' => ['required', Rule::in(Wastage::reasonCodes())],
            'lines.*.reason' => ['nullable', 'string', 'max:255'],
        ]);

        try {
            $wastage = $this->wastage->post([
                'business_date' => $data['business_date'] ?? null,
                'notes' => $data['notes'] ?? null,
                'branch_id' => $request->attributes->get('branch_id'),
                'created_by' => $request->user()->id,
                'tenant_id' => $tenantId,
            ], $data['lines']);
        } catch (RuntimeException $e) {
            abort(422, $e->getMessage());
        }

        return response()->json(['data' => $this->payload($wastage)], 201);
    }

    protected function summary(Wastage $w): array
    {
        return [
            'id' => $w->id,
            'number' => $w->number,
            'business_date' => optional($w->business_date)->toDateString(),
            'notes' => $w->notes,
            'total_value' => (int) $w->total_value,
            'created_by' => $w->creator?->name,
            'created_at' => optional($w->created_at)->toIso8601String(),
        ];
    }

    protected function payload(Wastage $w): array
    {
        $w->load(['creator', 'lines.inventoryItem.baseUnit', 'lines.unit']);

        return $this->summary($w) + [
            'lines' => $w->lines->map(fn (WastageLine $l) => [
                'id' => $l->id,
                'inventory_item_id' => $l->inventory_item_id,
                'item' => $l->inventoryItem?->name,
                'unit_id' => $l->unit_id,
                'unit' => $l->unit?->code,
                'base_unit' => $l->inventoryItem?->baseUnit?->code,
                'quantity' => (float) $l->quantity,
                'quantity_base' => (float) $l->quantity_base,
                'reason_code' => $l->reason_code,
                'reason' => $l->reason,
                'unit_cost' => (float) $l->unit_cost,
                'value' => (int) $l->value,
            ])->all(),
        ];
    }
}
