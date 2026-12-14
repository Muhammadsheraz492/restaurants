<?php

namespace App\Http\Controllers\Api\V1\Purchasing;

use App\Services\BusinessDayService;
use App\Http\Controllers\Controller;
use App\Models\GoodsReceipt;
use App\Models\GoodsReceiptLine;
use App\Services\GoodsReceiptService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use RuntimeException;

/**
 * Deliveries received against a confirmed purchase order — the only purchasing
 * step that moves stock, and the moment the supplier is owed. Posting one
 * writes `purchase` ledger rows, rolls each item's weighted-average cost
 * forward and raises the payable. Receipts are immutable once posted.
 */
class GoodsReceiptController extends Controller
{
    public function __construct(protected GoodsReceiptService $receipts)
    {
    }

    public function index(Request $request): JsonResponse
    {
        $query = GoodsReceipt::with(['supplier', 'purchaseOrder', 'branch'])->withCount('lines')->latest('id');

        if ($supplier = $request->query('supplier_id')) {
            $query->where('supplier_id', $supplier);
        }
        if ($from = $request->query('from')) {
            $query->whereDate('received_at', '>=', $from);
        }
        if ($to = $request->query('to')) {
            $query->whereDate('received_at', '<=', $to);
        }
        if ($search = $request->query('q')) {
            $query->where(fn ($q) => $q->where('number', 'like', "%{$search}%")
                ->orWhere('reference', 'like', "%{$search}%")
                ->orWhereHas('supplier', fn ($s) => $s->where('name', 'like', "%{$search}%")));
        }
        if ($order = $request->query('purchase_order_id')) {
            $query->where('purchase_order_id', $order);
        }
        // Deliveries whose payment terms have run out — the ones a supplier
        // would be chasing.
        if ($request->boolean('overdue_only')) {
            $query->whereNotNull('due_date')->whereDate('due_date', '<', BusinessDayService::today());
        }

        $rows = $query->limit(300)->get();

        return response()->json([
            'data' => $rows->map(fn (GoodsReceipt $r) => $this->summary($r)),
            'meta' => [
                'kpis' => [
                    'receipts' => $rows->count(),
                    'received_value' => (int) $rows->sum('total'),
                    'tax_reclaimable' => (int) $rows->sum('tax_total'),
                    'overdue_value' => (int) $rows->filter(fn (GoodsReceipt $r) => $r->isOverdue())->sum('total'),
                ],
            ],
        ]);
    }

    public function show(GoodsReceipt $goodsReceipt): JsonResponse
    {
        return response()->json(['data' => $this->payload($goodsReceipt)]);
    }

    /**
     * Receive a delivery against a confirmed order.
     *
     * The ordered line, quantity and actual delivery cost are sent. Unit and
     * tax rate still come from the order; cost defaults to the ordered price
     * when older clients omit it.
     */
    public function store(Request $request): JsonResponse
    {
        $tenantId = $request->user()->tenant_id;

        $data = $request->validate([
            'purchase_order_id' => ['required', Rule::exists('purchase_orders', 'id')->where('tenant_id', $tenantId)],
            'received_at' => ['nullable', 'date'],
            'reference' => ['nullable', 'string', 'max:255'],
            'notes' => ['nullable', 'string', 'max:255'],
            'lines' => ['required', 'array', 'min:1'],
            'lines.*.purchase_order_line_id' => ['required', Rule::exists('purchase_order_lines', 'id')->where('tenant_id', $tenantId)],
            'lines.*.quantity' => ['required', 'numeric', 'min:0'],
            'lines.*.unit_price' => ['sometimes', 'integer', 'min:0', 'max:1000000000'],
            // The batch this delivery becomes: when it goes off, and what it
            // is sold at. Both default to whatever the order said.
            'lines.*.expiry_date' => ['nullable', 'date'],
            'lines.*.selling_price' => ['nullable', 'integer', 'min:0'],
        ]);

        try {
            $receipt = $this->receipts->receive([
                'purchase_order_id' => $data['purchase_order_id'],
                'received_at' => $data['received_at'] ?? null,
                'reference' => $data['reference'] ?? null,
                'notes' => $data['notes'] ?? null,
                'branch_id' => $request->attributes->get('branch_id'),
                'created_by' => $request->user()->id,
            ], $data['lines']);
        } catch (RuntimeException $e) {
            abort(422, $e->getMessage());
        }

        return response()->json(['data' => $this->payload($receipt)], 201);
    }

    protected function summary(GoodsReceipt $r): array
    {
        return [
            'id' => $r->id,
            'number' => $r->number,
            'supplier_id' => $r->supplier_id,
            'supplier' => $r->supplier?->name,
            'branch_id' => $r->branch_id,
            'branch' => $r->branch?->name,
            'purchase_order_id' => $r->purchase_order_id,
            'purchase_order' => $r->purchaseOrder?->number,
            'reference' => $r->reference,
            'received_at' => optional($r->received_at)->toDateString(),
            'due_date' => optional($r->due_date)->toDateString(),
            'days_overdue' => $r->daysOverdue(),
            'items' => (int) ($r->lines_count ?? 0),
            'subtotal' => (int) $r->subtotal,
            'tax_total' => (int) $r->tax_total,
            'total' => (int) $r->total,
            'notes' => $r->notes,
        ];
    }

    protected function payload(GoodsReceipt $r): array
    {
        $r->load(['supplier', 'branch', 'purchaseOrder', 'lines.inventoryItem.baseUnit', 'lines.unit']);

        return $this->summary($r) + [
            'lines' => $r->lines->map(fn (GoodsReceiptLine $l) => [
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
                'unit_cost_base' => (float) $l->unit_cost_base,
                // The batch this line created.
                'expiry_date' => optional($l->expiry_date)->toDateString(),
                'selling_price' => $l->selling_price === null ? null : (int) $l->selling_price,
                // What may still go back to the supplier — the cap the return
                // form shows and PurchaseReturnService enforces.
                'returned_quantity_base' => (float) $l->returned_quantity_base,
                'returnable' => $l->returnable(),
                'returnable_base' => $l->returnableBase(),
                'fully_returned' => $l->isFullyReturned(),
            ])->all(),
        ];
    }
}
