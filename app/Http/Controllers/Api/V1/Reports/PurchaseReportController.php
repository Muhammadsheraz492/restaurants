<?php

namespace App\Http\Controllers\Api\V1\Reports;

use App\Http\Controllers\Controller;
use App\Models\GoodsReceipt;
use App\Models\GoodsReceiptLine;
use App\Models\InventoryItem;
use App\Models\PurchaseReturn;
use App\Models\PurchaseReturnLine;
use App\Models\Supplier;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

/**
 * Purchases are recognised when goods are received, not when a PO is raised.
 * Confirmed returns are the matching reversal. Keeping both document types in
 * one report makes every net figure reconcile with stock and supplier ledgers.
 */
class PurchaseReportController extends Controller
{
    private const TABS = ['overview', 'purchases', 'returns', 'by_supplier', 'by_product'];

    public function index(Request $request): JsonResponse
    {
        $tab = in_array($request->query('tab', 'overview'), self::TABS, true)
            ? (string) $request->query('tab', 'overview')
            : 'overview';
        $from = $this->date($request->query('from'), now()->startOfMonth());
        $to = $this->date($request->query('to'), now());

        if ($from > $to) {
            [$from, $to] = [$to, $from];
        }

        $result = match ($tab) {
            'purchases' => $this->purchases($request, $from, $to),
            'returns' => $this->returns($request, $from, $to),
            'by_supplier' => $this->bySupplier($request, $from, $to),
            'by_product' => $this->byProduct($request, $from, $to),
            default => $this->overview($request, $from, $to),
        };

        return response()->json([
            'data' => $result['rows'],
            'meta' => [
                'tab' => $tab,
                'from' => $from,
                'to' => $to,
                'kpis' => $result['kpis'],
                'options' => $this->options(),
            ],
        ]);
    }

    protected function date(mixed $value, Carbon $fallback): string
    {
        if (! is_string($value) || trim($value) === '') {
            return $fallback->toDateString();
        }

        try {
            return Carbon::parse($value)->toDateString();
        } catch (\Throwable) {
            return $fallback->toDateString();
        }
    }

    /** @return array<string, mixed> */
    protected function options(): array
    {
        return [
            'suppliers' => Supplier::query()->orderBy('name')->get(['id', 'name', 'code'])
                ->map(fn (Supplier $supplier) => [
                    'value' => $supplier->id,
                    'label' => $supplier->name.($supplier->code ? " ({$supplier->code})" : ''),
                ])->values(),
            'items' => InventoryItem::query()->orderBy('name')->get(['id', 'name', 'sku'])
                ->map(fn (InventoryItem $item) => [
                    'value' => $item->id,
                    'label' => $item->name.($item->sku ? " ({$item->sku})" : ''),
                ])->values(),
            'types' => [
                ['value' => 'purchase', 'label' => 'Purchase'],
                ['value' => 'return', 'label' => 'Return'],
            ],
            'reasons' => collect(PurchaseReturn::reasons())
                ->map(fn (string $label, string $value) => compact('value', 'label'))
                ->values(),
        ];
    }

    /** @return Builder<GoodsReceipt> */
    protected function receiptQuery(Request $request, string $from, string $to): Builder
    {
        $query = GoodsReceipt::query()
            ->whereDate('received_at', '>=', $from)
            ->whereDate('received_at', '<=', $to);

        if ($supplierId = $request->query('supplier_id')) {
            $query->where('supplier_id', $supplierId);
        }
        if ($itemId = $request->query('inventory_item_id')) {
            $query->whereHas('lines', fn (Builder $line) => $line->where('inventory_item_id', $itemId));
        }
        if ($term = trim((string) $request->query('q'))) {
            $like = "%{$term}%";
            $query->where(fn (Builder $receipt) => $receipt
                ->where('number', 'like', $like)
                ->orWhere('reference', 'like', $like)
                ->orWhereHas('purchaseOrder', fn (Builder $order) => $order
                    ->where('number', 'like', $like)
                    ->orWhere('reference', 'like', $like))
                ->orWhereHas('supplier', fn (Builder $supplier) => $supplier
                    ->where('name', 'like', $like)
                    ->orWhere('code', 'like', $like))
                ->orWhereHas('lines.inventoryItem', fn (Builder $item) => $item
                    ->where('name', 'like', $like)
                    ->orWhere('sku', 'like', $like)));
        }

        return $query;
    }

    /** @return Builder<PurchaseReturn> */
    protected function returnQuery(Request $request, string $from, string $to): Builder
    {
        $query = PurchaseReturn::query()
            ->where('status', PurchaseReturn::STATUS_CONFIRMED)
            ->whereDate('returned_at', '>=', $from)
            ->whereDate('returned_at', '<=', $to);

        if ($supplierId = $request->query('supplier_id')) {
            $query->where('supplier_id', $supplierId);
        }
        if ($itemId = $request->query('inventory_item_id')) {
            $query->whereHas('lines', fn (Builder $line) => $line->where('inventory_item_id', $itemId));
        }
        if ($reason = trim((string) $request->query('reason'))) {
            if (array_key_exists($reason, PurchaseReturn::reasons())) {
                $query->where('reason', $reason);
            }
        }
        if ($term = trim((string) $request->query('q'))) {
            $like = "%{$term}%";
            $query->where(fn (Builder $return) => $return
                ->where('number', 'like', $like)
                ->orWhere('notes', 'like', $like)
                ->orWhereHas('supplier', fn (Builder $supplier) => $supplier
                    ->where('name', 'like', $like)
                    ->orWhere('code', 'like', $like))
                ->orWhereHas('lines.inventoryItem', fn (Builder $item) => $item
                    ->where('name', 'like', $like)
                    ->orWhere('sku', 'like', $like)));
        }

        return $query;
    }

    /** @return array{rows: Collection, kpis: array<string, mixed>} */
    protected function overview(Request $request, string $from, string $to): array
    {
        $type = trim((string) $request->query('type'));
        $receipts = $type === 'return'
            ? collect()
            : $this->receiptQuery($request, $from, $to)
                ->with(['supplier:id,name,code', 'purchaseOrder:id,number', 'lines:id,goods_receipt_id'])
                ->get();
        $returns = $type === 'purchase'
            ? collect()
            : $this->returnQuery($request, $from, $to)
                ->with(['supplier:id,name,code', 'lines:id,purchase_return_id'])
                ->get();

        $purchaseRows = $receipts->map(fn (GoodsReceipt $receipt) => [
            'id' => 'purchase-'.$receipt->id,
            'record_id' => $receipt->id,
            'type' => 'purchase',
            'type_label' => 'Purchase',
            'document' => $receipt->number,
            'related_document' => $receipt->purchaseOrder?->number,
            'date' => optional($receipt->received_at)->toDateString(),
            'supplier_id' => $receipt->supplier_id,
            'supplier_name' => $receipt->supplier?->name ?: 'Unknown supplier',
            'supplier_code' => $receipt->supplier?->code,
            'reference' => $receipt->reference,
            'detail' => null,
            'items' => $receipt->lines->count(),
            'subtotal' => (int) $receipt->subtotal,
            'tax_total' => (int) $receipt->tax_total,
            'amount' => (int) $receipt->total,
            'net_amount' => (int) $receipt->total,
        ]);
        $returnRows = $returns->map(fn (PurchaseReturn $return) => [
            'id' => 'return-'.$return->id,
            'record_id' => $return->id,
            'type' => 'return',
            'type_label' => 'Return',
            'document' => $return->number,
            'related_document' => null,
            'date' => optional($return->returned_at)->toDateString(),
            'supplier_id' => $return->supplier_id,
            'supplier_name' => $return->supplier?->name ?: 'Unknown supplier',
            'supplier_code' => $return->supplier?->code,
            'reference' => null,
            'detail' => PurchaseReturn::reasons()[$return->reason] ?? ucfirst(str_replace('_', ' ', $return->reason)),
            'items' => $return->lines->count(),
            'subtotal' => (int) $return->subtotal,
            'tax_total' => (int) $return->tax_total,
            'amount' => (int) $return->total,
            'net_amount' => -(int) $return->total,
        ]);
        $rows = $purchaseRows->concat($returnRows)
            ->sortByDesc(fn (array $row) => $row['date'].'-'.str_pad((string) $row['record_id'], 12, '0', STR_PAD_LEFT))
            ->values();
        $purchases = (int) $receipts->sum('total');
        $returned = (int) $returns->sum('total');

        return [
            'rows' => $rows,
            'kpis' => [
                'purchase_documents' => $receipts->count(),
                'purchases' => $purchases,
                'return_documents' => $returns->count(),
                'returns' => $returned,
                'net_purchases' => $purchases - $returned,
            ],
        ];
    }

    /** @return array{rows: Collection, kpis: array<string, mixed>} */
    protected function purchases(Request $request, string $from, string $to): array
    {
        $receipts = $this->receiptQuery($request, $from, $to)
            ->with([
                'supplier:id,name,code',
                'purchaseOrder:id,number',
                'lines:id,goods_receipt_id,quantity_base',
            ])
            ->orderByDesc('received_at')->orderByDesc('id')->get();
        $rows = $receipts->map(fn (GoodsReceipt $receipt) => [
            'id' => $receipt->id,
            'number' => $receipt->number,
            'purchase_order' => $receipt->purchaseOrder?->number,
            'supplier_id' => $receipt->supplier_id,
            'supplier_name' => $receipt->supplier?->name ?: 'Unknown supplier',
            'supplier_code' => $receipt->supplier?->code,
            'received_at' => optional($receipt->received_at)->toDateString(),
            'reference' => $receipt->reference,
            'items' => $receipt->lines->count(),
            'quantity' => round((float) $receipt->lines->sum('quantity_base'), 4),
            'subtotal' => (int) $receipt->subtotal,
            'tax_total' => (int) $receipt->tax_total,
            'total' => (int) $receipt->total,
            'due_date' => optional($receipt->due_date)->toDateString(),
            'notes' => $receipt->notes,
        ])->values();

        return [
            'rows' => $rows,
            'kpis' => [
                'receipts' => $rows->count(),
                'suppliers' => $receipts->pluck('supplier_id')->unique()->count(),
                'quantity' => round((float) $rows->sum('quantity'), 4),
                'tax' => (int) $rows->sum('tax_total'),
                'purchases' => (int) $rows->sum('total'),
            ],
        ];
    }

    /** @return array{rows: Collection, kpis: array<string, mixed>} */
    protected function returns(Request $request, string $from, string $to): array
    {
        $returns = $this->returnQuery($request, $from, $to)
            ->with(['supplier:id,name,code', 'lines:id,purchase_return_id,quantity_base'])
            ->orderByDesc('returned_at')->orderByDesc('id')->get();
        $rows = $returns->map(fn (PurchaseReturn $return) => [
            'id' => $return->id,
            'number' => $return->number,
            'supplier_id' => $return->supplier_id,
            'supplier_name' => $return->supplier?->name ?: 'Unknown supplier',
            'supplier_code' => $return->supplier?->code,
            'returned_at' => optional($return->returned_at)->toDateString(),
            'reason' => $return->reason,
            'reason_label' => PurchaseReturn::reasons()[$return->reason] ?? ucfirst(str_replace('_', ' ', $return->reason)),
            'items' => $return->lines->count(),
            'quantity' => round((float) $return->lines->sum('quantity_base'), 4),
            'subtotal' => (int) $return->subtotal,
            'tax_total' => (int) $return->tax_total,
            'total' => (int) $return->total,
            'notes' => $return->notes,
        ])->values();

        return [
            'rows' => $rows,
            'kpis' => [
                'returns' => $rows->count(),
                'suppliers' => $returns->pluck('supplier_id')->unique()->count(),
                'quantity' => round((float) $rows->sum('quantity'), 4),
                'tax' => (int) $rows->sum('tax_total'),
                'returned_value' => (int) $rows->sum('total'),
            ],
        ];
    }

    /** @return array{rows: Collection, kpis: array<string, mixed>} */
    protected function bySupplier(Request $request, string $from, string $to): array
    {
        $receipts = $this->receiptQuery($request, $from, $to)->with('supplier:id,name,code,phone,mobile')->get();
        $returns = $this->returnQuery($request, $from, $to)->with('supplier:id,name,code,phone,mobile')->get();
        $supplierIds = $receipts->pluck('supplier_id')->concat($returns->pluck('supplier_id'))->unique();
        $rows = $supplierIds->map(function ($supplierId) use ($receipts, $returns): array {
            $purchases = $receipts->where('supplier_id', $supplierId);
            $returned = $returns->where('supplier_id', $supplierId);
            $supplier = $purchases->first()?->supplier ?? $returned->first()?->supplier;
            $purchaseTotal = (int) $purchases->sum('total');
            $returnTotal = (int) $returned->sum('total');

            return [
                'id' => $supplierId,
                'supplier_id' => $supplierId,
                'code' => $supplier?->code,
                'name' => $supplier?->name ?: 'Unknown supplier',
                'phone' => $supplier?->phone ?: $supplier?->mobile,
                'purchase_documents' => $purchases->count(),
                'purchase_total' => $purchaseTotal,
                'return_documents' => $returned->count(),
                'return_total' => $returnTotal,
                'tax' => (int) $purchases->sum('tax_total') - (int) $returned->sum('tax_total'),
                'net_total' => $purchaseTotal - $returnTotal,
            ];
        })->sortByDesc('net_total')->values();

        return [
            'rows' => $rows,
            'kpis' => [
                'suppliers' => $rows->count(),
                'receipts' => (int) $rows->sum('purchase_documents'),
                'purchases' => (int) $rows->sum('purchase_total'),
                'returns' => (int) $rows->sum('return_total'),
                'net_purchases' => (int) $rows->sum('net_total'),
            ],
        ];
    }

    /** @return array{rows: Collection, kpis: array<string, mixed>} */
    protected function byProduct(Request $request, string $from, string $to): array
    {
        $receiptLines = GoodsReceiptLine::query()
            ->with(['goodsReceipt:id,supplier_id,received_at,number', 'inventoryItem:id,name,sku,base_unit_id', 'inventoryItem.baseUnit:id,name,code'])
            ->whereHas('goodsReceipt', function (Builder $receipt) use ($request, $from, $to) {
                $receipt->whereDate('received_at', '>=', $from)->whereDate('received_at', '<=', $to);
                if ($supplierId = $request->query('supplier_id')) {
                    $receipt->where('supplier_id', $supplierId);
                }
            });
        $returnLines = PurchaseReturnLine::query()
            ->with(['purchaseReturn:id,supplier_id,returned_at,number,status', 'inventoryItem:id,name,sku,base_unit_id', 'inventoryItem.baseUnit:id,name,code'])
            ->whereHas('purchaseReturn', function (Builder $return) use ($request, $from, $to) {
                $return->where('status', PurchaseReturn::STATUS_CONFIRMED)
                    ->whereDate('returned_at', '>=', $from)->whereDate('returned_at', '<=', $to);
                if ($supplierId = $request->query('supplier_id')) {
                    $return->where('supplier_id', $supplierId);
                }
            });

        if ($itemId = $request->query('inventory_item_id')) {
            $receiptLines->where('inventory_item_id', $itemId);
            $returnLines->where('inventory_item_id', $itemId);
        }
        if ($term = trim((string) $request->query('q'))) {
            $like = "%{$term}%";
            $itemSearch = fn (Builder $query) => $query
                ->where('name', 'like', $like)->orWhere('sku', 'like', $like);
            $receiptLines->whereHas('inventoryItem', $itemSearch);
            $returnLines->whereHas('inventoryItem', $itemSearch);
        }

        $purchased = $receiptLines->get();
        $returned = $returnLines->get();
        $itemIds = $purchased->pluck('inventory_item_id')->concat($returned->pluck('inventory_item_id'))->unique();
        $rows = $itemIds->map(function ($itemId) use ($purchased, $returned): array {
            $purchaseLines = $purchased->where('inventory_item_id', $itemId);
            $returnLines = $returned->where('inventory_item_id', $itemId);
            $first = $purchaseLines->first() ?? $returnLines->first();
            $item = $first?->inventoryItem;
            $purchasedQty = (float) $purchaseLines->sum('quantity_base');
            $returnedQty = (float) $returnLines->sum('quantity_base');
            $purchaseValue = (int) $purchaseLines->sum(fn (GoodsReceiptLine $line) =>
                (int) $line->line_total + (int) $line->tax_amount
            );
            $returnValue = (int) $returnLines->sum(fn (PurchaseReturnLine $line) => $line->grossTotal());
            $costValue = (float) $purchaseLines->sum(fn (GoodsReceiptLine $line) => (float) $line->unit_cost_base * (float) $line->quantity_base);

            return [
                'id' => $itemId,
                'inventory_item_id' => $itemId,
                'name' => $item?->name ?: 'Unknown product',
                'sku' => $item?->sku,
                'unit' => $item?->baseUnit?->code ?: $item?->baseUnit?->name,
                'suppliers' => $purchaseLines->pluck('goodsReceipt.supplier_id')
                    ->concat($returnLines->pluck('purchaseReturn.supplier_id'))->filter()->unique()->count(),
                'receipts' => $purchaseLines->pluck('goods_receipt_id')->unique()->count(),
                'returns' => $returnLines->pluck('purchase_return_id')->unique()->count(),
                'purchased_quantity' => round($purchasedQty, 4),
                'returned_quantity' => round($returnedQty, 4),
                'net_quantity' => round($purchasedQty - $returnedQty, 4),
                'average_cost' => $purchasedQty > 0 ? round($costValue / $purchasedQty, 2) : 0,
                'purchase_value' => $purchaseValue,
                'return_value' => $returnValue,
                'net_value' => $purchaseValue - $returnValue,
            ];
        })->sortByDesc('net_value')->values();

        return [
            'rows' => $rows,
            'kpis' => [
                'products' => $rows->count(),
                'suppliers' => $purchased->pluck('goodsReceipt.supplier_id')
                    ->concat($returned->pluck('purchaseReturn.supplier_id'))->filter()->unique()->count(),
                'purchased_quantity' => round((float) $rows->sum('purchased_quantity'), 4),
                'returned_quantity' => round((float) $rows->sum('returned_quantity'), 4),
                'net_value' => (int) $rows->sum('net_value'),
            ],
        ];
    }
}
