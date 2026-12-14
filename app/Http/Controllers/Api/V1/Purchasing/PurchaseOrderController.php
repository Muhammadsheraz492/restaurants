<?php

namespace App\Http\Controllers\Api\V1\Purchasing;

use App\Services\BusinessDayService;
use App\Http\Controllers\Controller;
use App\Models\PurchaseOrder;
use App\Models\PurchaseOrderLine;
use App\Services\PurchaseOrderService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use RuntimeException;

/**
 * Purchase orders — the whole buying flow, from draft to fully received.
 * Lines are posted in purchase units; the service converts them to base units
 * on write and works the tax out per line.
 */
class PurchaseOrderController extends Controller
{
    public function __construct(protected PurchaseOrderService $orders)
    {
    }

    public function index(Request $request): JsonResponse
    {
        $query = PurchaseOrder::with(['supplier', 'lines.latestGoodsReceiptLine', 'branch'])->latest('id');

        if ($status = $request->query('status')) {
            $query->where('status', $status);
        }
        if ($supplier = $request->query('supplier_id')) {
            $query->where('supplier_id', $supplier);
        }
        if ($request->boolean('open_only')) {
            $query->awaitingDelivery();
        }
        if ($from = $request->query('from')) {
            $query->whereDate('expected_at', '>=', $from);
        }
        if ($to = $request->query('to')) {
            $query->whereDate('expected_at', '<=', $to);
        }
        if ($search = $request->query('q')) {
            $query->where(fn ($q) => $q->where('number', 'like', "%{$search}%")
                ->orWhere('reference', 'like', "%{$search}%")
                ->orWhereHas('supplier', fn ($s) => $s->where('name', 'like', "%{$search}%")));
        }

        $rows = $query->limit(300)->get();

        return response()->json([
            'data' => $rows->map(fn (PurchaseOrder $po) => $this->summary($po)),
            'meta' => [
                'statuses' => PurchaseOrder::statuses(),
                // Counts for the status tabs, over the WHOLE book rather than
                // the filtered slice — a tab that only counted what is already
                // on screen would always read the same as the table.
                'counts' => $this->statusCounts(),
                'kpis' => [
                    'orders' => $rows->count(),
                    'value' => (int) $rows->sum(fn (PurchaseOrder $po) => $this->currentTotals($po)['total']),
                    'open' => $rows->filter(fn (PurchaseOrder $po) => $po->isOpen())->count(),
                    'awaiting' => (int) $rows
                        ->whereIn('status', [PurchaseOrder::STATUS_CONFIRMED, PurchaseOrder::STATUS_PARTIALLY_RECEIVED])
                        ->sum('total'),
                ],
            ],
        ]);
    }

    /** @return array<string, int> status => count, plus an `all` total. */
    protected function statusCounts(): array
    {
        $counts = PurchaseOrder::query()
            ->selectRaw('status, COUNT(*) AS total')
            ->groupBy('status')
            ->pluck('total', 'status');

        $out = ['all' => (int) $counts->sum()];

        foreach (array_keys(PurchaseOrder::statuses()) as $status) {
            $out[$status] = (int) ($counts[$status] ?? 0);
        }

        return $out;
    }

    public function show(PurchaseOrder $purchaseOrder): JsonResponse
    {
        return response()->json(['data' => $this->payload($purchaseOrder)]);
    }

    public function store(Request $request): JsonResponse
    {
        $data = $this->validated($request);

        try {
            $po = $this->orders->create([
                'supplier_id' => $data['supplier_id'],
                'reference' => $data['reference'] ?? null,
                'expected_at' => $data['expected_at'] ?? null,
                'notes' => $data['notes'] ?? null,
                'branch_id' => $request->attributes->get('branch_id'),
                'created_by' => $request->user()->id,
            ], $data['lines']);
        } catch (RuntimeException $e) {
            abort(422, $e->getMessage());
        }

        return response()->json(['data' => $this->payload($po)], 201);
    }

    public function update(Request $request, PurchaseOrder $purchaseOrder): JsonResponse
    {
        $data = $this->validated($request);

        try {
            $po = $this->orders->update($purchaseOrder, [
                'supplier_id' => $data['supplier_id'],
                'reference' => $data['reference'] ?? null,
                'expected_at' => $data['expected_at'] ?? null,
                'notes' => $data['notes'] ?? null,
            ], $data['lines']);
        } catch (RuntimeException $e) {
            abort(422, $e->getMessage());
        }

        return response()->json(['data' => $this->payload($po)]);
    }

    /** Commit the order — from here it can be received against. */
    public function confirm(Request $request, PurchaseOrder $purchaseOrder): JsonResponse
    {
        try {
            $this->orders->confirm($purchaseOrder, $request->user()->id);
        } catch (RuntimeException $e) {
            abort(422, $e->getMessage());
        }

        return response()->json(['data' => $this->payload($purchaseOrder->fresh())]);
    }

    /** Back to draft, so a confirmed order can be corrected before it ships. */
    public function revert(PurchaseOrder $purchaseOrder): JsonResponse
    {
        try {
            $this->orders->revertToDraft($purchaseOrder);
        } catch (RuntimeException $e) {
            abort(422, $e->getMessage());
        }

        return response()->json(['data' => $this->payload($purchaseOrder->fresh())]);
    }

    public function cancel(Request $request, PurchaseOrder $purchaseOrder): JsonResponse
    {
        $data = $request->validate(['reason' => ['nullable', 'string', 'max:255']]);

        try {
            $this->orders->cancel($purchaseOrder, $request->user()->id, $data['reason'] ?? null);
        } catch (RuntimeException $e) {
            abort(422, $e->getMessage());
        }

        return response()->json(['data' => $this->payload($purchaseOrder->fresh())]);
    }

    public function destroy(PurchaseOrder $purchaseOrder): JsonResponse
    {
        abort_unless($purchaseOrder->canDelete(), 422, 'Only a draft purchase order can be deleted.');

        $purchaseOrder->delete();

        return response()->json(['message' => 'Purchase order deleted.']);
    }

    protected function validated(Request $request): array
    {
        $tenantId = $request->user()->tenant_id;

        return $request->validate([
            'supplier_id' => ['required', Rule::exists('suppliers', 'id')->where('tenant_id', $tenantId)],
            'reference' => ['nullable', 'string', 'max:255'],
            'expected_at' => ['nullable', 'date'],
            'notes' => ['nullable', 'string', 'max:255'],
            'lines' => ['required', 'array', 'min:1'],
            'lines.*.inventory_item_id' => ['required', Rule::exists('inventory_items', 'id')->where('tenant_id', $tenantId)],
            'lines.*.unit_id' => ['required', Rule::exists('units', 'id')->where('tenant_id', $tenantId)],
            'lines.*.quantity' => ['required', 'numeric', 'gt:0', 'max:1000000'],
            'lines.*.expiry_date' => ['nullable', 'date'],
            'lines.*.unit_price' => ['required', 'integer', 'min:0', 'max:1000000000'],
            'lines.*.tax_rate' => ['nullable', 'numeric', 'min:0', 'max:100'],
        ], [
            'lines.*.quantity.max' => 'A line cannot order more than 1,000,000.',
            'lines.*.quantity.gt' => 'Enter a quantity above 0.',
            'lines.*.unit_price.max' => 'The cost cannot be more than Rs 10,000,000.',
            'lines.*.unit_price.min' => 'The cost must be 0 or more.',
        ]);
    }

    protected function summary(PurchaseOrder $po): array
    {
        $current = $this->currentTotals($po);

        return [
            'id' => $po->id,
            'number' => $po->number,
            'reference' => $po->reference,
            'status' => $po->status,
            'status_label' => PurchaseOrder::statuses()[$po->status] ?? $po->status,
            'supplier_id' => $po->supplier_id,
            'supplier' => $po->supplier?->name,
            'branch_id' => $po->branch_id,
            'branch' => $po->branch?->name,
            'expected_at' => optional($po->expected_at)->toDateString(),
            'items' => $po->relationLoaded('lines') ? $po->lines->count() : 0,
            'subtotal' => (int) $po->subtotal,
            'tax_total' => (int) $po->tax_total,
            'total' => (int) $po->total,
            // Once stock has arrived, show the latest actual delivery cost in
            // the purchase-order screens without rewriting the ordered value.
            'current_subtotal' => $current['subtotal'],
            'current_tax_total' => $current['tax_total'],
            'current_total' => $current['total'],
            'received_percent' => $po->relationLoaded('lines') ? $po->receivedPercent() : 0,
            'can_confirm' => $po->canConfirm(),
            'can_receive' => $po->canReceive(),
            'can_cancel' => $po->canCancel(),
            'can_delete' => $po->canDelete(),
            'is_editable' => $po->isEditable(),
            'notes' => $po->notes,
            'created_at' => optional($po->created_at)->toIso8601String(),
        ];
    }

    protected function payload(PurchaseOrder $po): array
    {
        $po->load(['supplier', 'branch', 'lines.inventoryItem.baseUnit', 'lines.unit', 'lines.latestGoodsReceiptLine']);

        return $this->summary($po) + [
            'confirmed_at' => BusinessDayService::localTime($po->confirmed_at),
            'cancel_reason' => $po->cancel_reason,
            'lines' => $po->lines->map(fn (PurchaseOrderLine $l) => [
                'id' => $l->id,
                'inventory_item_id' => $l->inventory_item_id,
                'item' => $l->inventoryItem?->name,
                'sku' => $l->inventoryItem?->sku,
                'unit_id' => $l->unit_id,
                'unit' => $l->unit?->code,
                'base_unit' => $l->inventoryItem?->baseUnit?->code,
                'quantity' => (float) $l->quantity,
                'quantity_base' => (float) $l->quantity_base,
                // The date this line is expected to be short-dated to; the
                // delivery screen offers it as the batch's default.
                'expiry_date' => optional($l->expiry_date)->toDateString(),
                'received_quantity_base' => (float) $l->received_quantity_base,
                // What may still be received — the cap the UI shows and the
                // service enforces.
                'remaining_base' => $l->remainingBase(),
                'remaining' => $l->remaining(),
                'fully_received' => $l->isFullyReceived(),
                // `unit_price` is the latest actual delivery cost for display;
                // the ordered values remain available for audit and reporting.
                'unit_price' => $l->currentUnitPrice(),
                'ordered_unit_price' => (int) $l->unit_price,
                'line_total' => $l->currentLineTotal(),
                'ordered_line_total' => (int) $l->line_total,
                'tax_rate' => (float) $l->tax_rate,
                'tax_amount' => $l->currentTaxAmount(),
                'gross_total' => $l->currentGrossTotal(),
            ])->all(),
        ];
    }

    /** Totals using the latest actual cost for received lines. */
    protected function currentTotals(PurchaseOrder $po): array
    {
        if (! $po->relationLoaded('lines')) {
            return [
                'subtotal' => (int) $po->subtotal,
                'tax_total' => (int) $po->tax_total,
                'total' => (int) $po->total,
            ];
        }

        $subtotal = (int) $po->lines->sum(fn (PurchaseOrderLine $line) => $line->currentLineTotal());
        $taxTotal = (int) $po->lines->sum(fn (PurchaseOrderLine $line) => $line->currentTaxAmount());

        return [
            'subtotal' => $subtotal,
            'tax_total' => $taxTotal,
            'total' => $subtotal + $taxTotal,
        ];
    }
}
