<?php

namespace App\Http\Controllers\Api\V1\Purchasing;

use App\Http\Controllers\Controller;
use App\Models\PurchaseReturn;
use App\Models\PurchaseReturnLine;
use App\Services\PurchaseReturnService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use RuntimeException;

/**
 * Goods going back to a supplier — the mirror of a delivery.
 *
 * A return belongs to the SUPPLIER: pick the supplier, choose what is still on
 * the shelf, and the service draws the quantities out of the real deliveries
 * (oldest first) at the price and tax rate each delivery arrived at. Drafts
 * hold intent only; confirming is what moves stock and the ledger, and
 * confirmed returns are immutable.
 */
class PurchaseReturnController extends Controller
{
    public function __construct(protected PurchaseReturnService $returns)
    {
    }

    public function index(Request $request): JsonResponse
    {
        $query = PurchaseReturn::with(['supplier', 'branch'])->withCount('lines')->latest('id');

        if ($supplier = $request->query('supplier_id')) {
            $query->where('supplier_id', $supplier);
        }
        if ($reason = $request->query('reason')) {
            $query->where('reason', $reason);
        }
        if ($status = $request->query('status')) {
            $query->where('status', $status);
        }
        if ($from = $request->query('from')) {
            $query->whereDate('returned_at', '>=', $from);
        }
        if ($to = $request->query('to')) {
            $query->whereDate('returned_at', '<=', $to);
        }
        if ($search = $request->query('q')) {
            $query->where(fn ($q) => $q->where('number', 'like', "%{$search}%")
                ->orWhereHas('supplier', fn ($s) => $s->where('name', 'like', "%{$search}%")));
        }

        $rows = $query->limit(300)->get();

        return response()->json([
            'data' => $rows->map(fn (PurchaseReturn $r) => $this->summary($r)),
            'meta' => [
                'reasons' => PurchaseReturn::reasons(),
                'statuses' => ['draft' => 'Draft', 'confirmed' => 'Confirmed'],
                'kpis' => [
                    'returns' => $rows->count(),
                    'drafts' => $rows->where('status', PurchaseReturn::STATUS_DRAFT)->count(),
                    'draft_value' => (int) $rows->where('status', PurchaseReturn::STATUS_DRAFT)->sum('total'),
                    'confirmed' => $rows->where('status', PurchaseReturn::STATUS_CONFIRMED)->count(),
                    // Money that came back off supplier balances.
                    'returned_value' => (int) $rows->where('status', PurchaseReturn::STATUS_CONFIRMED)->sum('total'),
                    'tax_reversed' => (int) $rows->where('status', PurchaseReturn::STATUS_CONFIRMED)->sum('tax_total'),
                ],
            ],
        ]);
    }

    public function show(PurchaseReturn $purchaseReturn): JsonResponse
    {
        return response()->json(['data' => $this->payload($purchaseReturn)]);
    }

    /**
     * What the return screen may offer for one supplier: every item that is
     * still returnable, with the quantity that can physically leave the shelf.
     */
    public function returnableItems(Request $request): JsonResponse
    {
        $tenantId = $request->user()->tenant_id;

        $data = $request->validate([
            'supplier_id' => ['required', Rule::exists('suppliers', 'id')->where('tenant_id', $tenantId)],
            'q' => ['nullable', 'string', 'max:100'],
        ]);

        return response()->json([
            'data' => $this->returns->returnableItems(
                (int) $data['supplier_id'],
                $request->attributes->get('branch_id'),
                $data['q'] ?? null,
            ),
        ]);
    }

    /**
     * Save a draft. Only the supplier and a quantity per item are keyed —
     * prices, tax rates and costs all come from the supplier's own deliveries,
     * so a return can never credit the business at a price the supplier never
     * charged.
     */
    public function store(Request $request): JsonResponse
    {
        $data = $this->validated($request);

        try {
            $return = $this->returns->createDraft($data + [
                'branch_id' => $request->attributes->get('branch_id'),
                'created_by' => $request->user()->id,
            ], $data['lines']);
        } catch (RuntimeException $e) {
            abort(422, $e->getMessage());
        }

        return response()->json(['data' => $this->payload($return)], 201);
    }

    /**
     * Replace a draft's lines (and supplier, when changed). Only drafts can be
     * edited — a confirmed return is history.
     */
    public function update(Request $request, PurchaseReturn $purchaseReturn): JsonResponse
    {
        $data = $this->validated($request, true);

        try {
            $return = $this->returns->updateDraft($purchaseReturn, $data, $data['lines']);
        } catch (RuntimeException $e) {
            abort(422, $e->getMessage());
        }

        return response()->json(['data' => $this->payload($return)]);
    }

    public function destroy(PurchaseReturn $purchaseReturn): JsonResponse
    {
        try {
            $this->returns->deleteDraft($purchaseReturn);
        } catch (RuntimeException $e) {
            abort(422, $e->getMessage());
        }

        return response()->json(null, 204);
    }

    /**
     * Post a draft: stock leaves at each delivery's own cost, the supplier's
     * balance comes down and the journal entry is written. Re-checks the live
     * shelf first and clamps anything that sold since the draft was saved.
     */
    public function confirm(Request $request, PurchaseReturn $purchaseReturn): JsonResponse
    {
        try {
            $result = $this->returns->confirm($purchaseReturn, $request->user()->id);
        } catch (RuntimeException $e) {
            abort(422, $e->getMessage());
        }

        return response()->json([
            'data' => $this->payload($result['return_']),
            'capped' => $result['capped'],
        ]);
    }

    /* ---- Validation & shapes --------------------------------------------- */

    protected function validated(Request $request, bool $forUpdate = false): array
    {
        $tenantId = $request->user()->tenant_id;

        $rules = [
            'supplier_id' => [$forUpdate ? 'nullable' : 'required', Rule::exists('suppliers', 'id')->where('tenant_id', $tenantId)],
            'returned_at' => ['nullable', 'date'],
            'reason' => ['nullable', Rule::in(array_keys(PurchaseReturn::reasons()))],
            'notes' => ['nullable', 'string', 'max:255'],
            'lines' => ['required', 'array', 'min:1'],
            'lines.*.inventory_item_id' => ['required', Rule::exists('inventory_items', 'id')->where('tenant_id', $tenantId)],
            'lines.*.unit_id' => ['required', Rule::exists('units', 'id')->where('tenant_id', $tenantId)],
            'lines.*.quantity' => ['required', 'numeric', 'min:0'],
        ];

        $data = $request->validate($rules);

        // Defaults, so the service never sees nulls for values it stores.
        $data += [
            'returned_at' => null,
            'reason' => PurchaseReturn::REASON_OTHER,
            'notes' => null,
        ];

        return $data;
    }

    protected function summary(PurchaseReturn $r): array
    {
        return [
            'id' => $r->id,
            'number' => $r->number,
            'supplier_id' => $r->supplier_id,
            'supplier' => $r->supplier?->name,
            'branch_id' => $r->branch_id,
            'branch' => $r->branch?->name,
            'returned_at' => optional($r->returned_at)->toDateString(),
            'items' => (int) ($r->lines_count ?? 0),
            'status' => $r->status,
            'reason' => $r->reason,
            'reason_label' => PurchaseReturn::reasons()[$r->reason] ?? $r->reason,
            'subtotal' => (int) $r->subtotal,
            'tax_total' => (int) $r->tax_total,
            'total' => (int) $r->total,
            'notes' => $r->notes,
        ];
    }

    protected function payload(PurchaseReturn $r): array
    {
        $r->load([
            'supplier',
            'branch',
            'lines.inventoryItem.baseUnit',
            'lines.unit',
            'lines.goodsReceiptLine.goodsReceipt:id,number',
        ]);

        return $this->summary($r) + [
            'lines' => $r->lines->map(fn (PurchaseReturnLine $l) => [
                'id' => $l->id,
                'inventory_item_id' => $l->inventory_item_id,
                'item' => $l->inventoryItem?->name,
                'unit_id' => $l->unit_id,
                'unit' => $l->unit?->code,
                'base_unit' => $l->inventoryItem?->baseUnit?->code,
                'quantity' => (float) $l->quantity,
                'quantity_base' => (float) $l->quantity_base,
                'unit_price' => (int) $l->unit_price,
                'line_total' => (int) $l->line_total,
                'tax_rate' => (float) $l->tax_rate,
                'tax_amount' => (int) $l->tax_amount,
                'gross_total' => $l->grossTotal(),
                'unit_cost_base' => (float) $l->unit_cost_base,
                // Which delivery this slice came from — a return can reach
                // across several of the supplier's deliveries.
                'delivery' => $l->goodsReceiptLine?->goodsReceipt?->number,
            ])->all(),
        ];
    }
}
