<?php

namespace App\Http\Controllers\Api\V1\Reports;

use App\Http\Controllers\Controller;
use App\Models\GoodsReceipt;
use App\Models\GoodsReceiptLine;
use App\Models\PurchaseOrder;
use App\Models\Supplier;
use App\Models\SupplierPayment;
use App\Models\SupplierTransaction;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

/**
 * Supplier account reports backed by the purchasing subledger.
 *
 * Money is returned as integer paisa. Supplier transactions are the source of
 * truth: credits increase what we owe, while debits are payments, returns or
 * other reductions. Goods receipts, rather than purchase orders, are used as
 * purchases because this system only recognises the payable when stock lands.
 */
class SupplierReportController extends Controller
{
    private const TABS = [
        'ledger', 'balance', 'aging', 'advance', 'payments', 'top_suppliers',
        'supplier_products', 'purchase_orders',
    ];

    public function index(Request $request): JsonResponse
    {
        $tab = in_array($request->query('tab', 'ledger'), self::TABS, true)
            ? (string) $request->query('tab', 'ledger')
            : 'ledger';
        $from = $this->date($request->query('from'), now()->startOfMonth());
        $to = $this->date($request->query('to'), now());

        if ($from > $to) {
            [$from, $to] = [$to, $from];
        }

        if ($tab === 'ledger' && ! $request->filled('supplier_id')) {
            // A running ledger needs one supplier, but its summary cards are
            // still useful before the selector is chosen. Aggregate the
            // filtered book and keep the ambiguous rows hidden.
            $result = $this->ledgerReport($request, $from, $to);
            $result['rows'] = collect();
            $result['requires_supplier'] = true;
        } else {
            $result = match ($tab) {
                'ledger' => $this->ledgerReport($request, $from, $to),
                'balance' => $this->balanceReport($request),
                'aging' => $this->agingReport($request),
                'advance' => $this->advanceReport($request),
                'payments' => $this->paymentReport($request, $from, $to),
                'top_suppliers' => $this->topSuppliersReport($request, $from, $to),
                'supplier_products' => $this->supplierProductsReport($request, $from, $to),
                'purchase_orders' => $this->purchaseOrdersReport($request, $from, $to),
            };
        }

        return response()->json([
            'data' => $result['rows'],
            'meta' => [
                'tab' => $tab,
                'from' => $from,
                'to' => $to,
                'kpis' => $result['kpis'],
                'options' => $this->options(),
                'requires_supplier' => $result['requires_supplier'] ?? false,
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

    /** @return Builder<Supplier> */
    protected function supplierQuery(Request $request): Builder
    {
        $query = Supplier::query();

        if ($supplierId = $request->query('supplier_id')) {
            $query->whereKey($supplierId);
        }

        if ($term = trim((string) $request->query('q'))) {
            $query->search($term);
        }

        return $query;
    }

    /** @return array<string, mixed> */
    protected function options(): array
    {
        return [
            'suppliers' => Supplier::query()
                ->orderBy('name')
                ->get(['id', 'name', 'code', 'phone'])
                ->map(fn (Supplier $supplier) => [
                    'value' => $supplier->id,
                    'label' => trim(($supplier->code ? $supplier->code.' · ' : '').$supplier->name),
                    'hint' => $supplier->phone,
                ])->values(),
            'methods' => collect(SupplierPayment::METHODS)->map(fn (string $method) => [
                'value' => $method,
                'label' => $this->methodLabel($method),
            ])->values(),
            'statuses' => collect(PurchaseOrder::statuses())->map(fn (string $label, string $value) => [
                'value' => $value,
                'label' => $label,
            ])->values(),
        ];
    }

    /** @return array{rows: Collection, kpis: array<string, mixed>} */
    protected function ledgerReport(Request $request, string $from, string $to): array
    {
        $base = SupplierTransaction::query()
            ->with([
                'supplier:id,name,code,phone',
                'purchaseOrder:id,number',
            ])
            ->whereDate('transaction_date', '<=', $to);

        if ($supplierId = $request->query('supplier_id')) {
            $base->where('supplier_id', $supplierId);
        }

        if ($term = trim((string) $request->query('q'))) {
            $like = "%{$term}%";
            $base->where(function (Builder $query) use ($like) {
                $query->where('reference', 'like', $like)
                    ->orWhere('journal_reference', 'like', $like)
                    ->orWhere('note', 'like', $like)
                    ->orWhereHas('supplier', fn (Builder $supplier) => $supplier
                        ->where('name', 'like', $like)
                        ->orWhere('code', 'like', $like)
                        ->orWhere('phone', 'like', $like));
            });
        }

        $openingBySupplier = (clone $base)
            ->whereDate('transaction_date', '<', $from)
            ->selectRaw("supplier_id, COALESCE(SUM(CASE WHEN type = 'credit' THEN amount ELSE -amount END), 0) AS opening")
            ->groupBy('supplier_id')
            ->pluck('opening', 'supplier_id');

        $transactions = (clone $base)
            ->whereDate('transaction_date', '>=', $from)
            ->statementOrder()
            ->get();

        $running = $openingBySupplier->map(fn ($amount) => (int) $amount)->all();
        $rows = $transactions->map(function (SupplierTransaction $transaction) use (&$running): array {
            $supplierId = $transaction->supplier_id;
            $running[$supplierId] = (int) ($running[$supplierId] ?? 0) + $transaction->signedAmount();
            $isCredit = $transaction->type === SupplierTransaction::TYPE_CREDIT;
            $isReturn = $transaction->event === SupplierTransaction::EVENT_RETURN;
            $particulars = SupplierTransaction::events()[$transaction->event]
                ?? ucfirst(str_replace('_', ' ', (string) $transaction->event));

            if ($transaction->purchaseOrder?->number) {
                $particulars .= ' · PO '.$transaction->purchaseOrder->number;
            }

            return [
                'id' => $transaction->id,
                'supplier_id' => $supplierId,
                'vch' => $transaction->reference ?: 'ST-'.$transaction->id,
                'date' => optional($transaction->transaction_date)->toDateString(),
                'supplier_name' => $transaction->supplier?->name ?: 'Unknown supplier',
                'supplier_code' => $transaction->supplier?->code,
                'particulars' => $particulars,
                'note' => $transaction->note,
                // Every credit raises the payable. The event label distinguishes
                // a receipt, opening balance and a genuine adjustment.
                'purchase' => $isCredit ? (int) $transaction->amount : 0,
                'return' => ! $isCredit && $isReturn ? (int) $transaction->amount : 0,
                'payment' => ! $isCredit && ! $isReturn ? (int) $transaction->amount : 0,
                'balance' => $running[$supplierId],
                'dc' => $running[$supplierId] >= 0 ? 'Cr' : 'Dr',
            ];
        })->reverse()->values();

        return [
            'rows' => $rows,
            'kpis' => [
                'purchases' => (int) $rows->sum('purchase'),
                'returns' => (int) $rows->sum('return'),
                'payments' => (int) $rows->sum('payment'),
                'opening' => (int) $openingBySupplier->sum(),
                'closing' => (int) array_sum($running),
            ],
        ];
    }

    /** @return array{rows: Collection, kpis: array<string, mixed>} */
    protected function balanceReport(Request $request): array
    {
        $suppliers = $this->supplierQuery($request)->orderBy('name')->get();
        $balances = $this->balances($suppliers);
        $rows = $suppliers->map(function (Supplier $supplier) use ($balances): array {
            $balance = (int) ($balances[$supplier->id] ?? $supplier->current_balance);
            $limit = (int) $supplier->credit_limit > 0 ? (int) $supplier->credit_limit : null;

            return [
                'id' => $supplier->id,
                'supplier_id' => $supplier->id,
                'code' => $supplier->code,
                'name' => $supplier->name,
                'phone' => $supplier->phone ?: $supplier->mobile,
                'credit_limit' => $limit,
                'current_balance' => $balance,
                'available_credit' => $limit === null ? null : max(0, $limit - $balance),
                'status' => $balance > 0 ? 'owing' : ($balance < 0 ? 'advance' : 'clear'),
                'over_limit' => $limit !== null && $balance > $limit,
            ];
        })->sortByDesc('current_balance')->values();

        return [
            'rows' => $rows,
            'kpis' => [
                'suppliers' => $rows->count(),
                'payable' => (int) $rows->sum(fn (array $row) => max(0, (int) $row['current_balance'])),
                'advance' => (int) $rows->sum(fn (array $row) => max(0, -(int) $row['current_balance'])),
                'over_limit' => $rows->where('over_limit', true)->count(),
                'with_balance' => $rows->filter(fn (array $row) => (int) $row['current_balance'] !== 0)->count(),
            ],
        ];
    }

    /** @return array{rows: Collection, kpis: array<string, mixed>} */
    protected function agingReport(Request $request): array
    {
        $suppliers = $this->supplierQuery($request)->orderBy('name')->get();
        $balances = $this->balances($suppliers);
        $deliveries = GoodsReceipt::query()
            ->whereIn('supplier_id', $suppliers->pluck('id'))
            ->orderByDesc('received_at')
            ->orderByDesc('id')
            ->get(['id', 'supplier_id', 'total', 'due_date', 'received_at'])
            ->groupBy('supplier_id');
        $today = Carbon::today();

        $rows = $suppliers->map(function (Supplier $supplier) use ($balances, $deliveries, $today): array {
            $outstanding = max(0, (int) ($balances[$supplier->id] ?? $supplier->current_balance));
            $buckets = ['current' => 0, 'd1_30' => 0, 'd31_60' => 0, 'd61_90' => 0, 'd90_plus' => 0];
            $remaining = $outstanding;

            foreach ($deliveries->get($supplier->id, collect()) as $delivery) {
                if ($remaining <= 0) {
                    break;
                }

                $slice = min($remaining, (int) $delivery->total);
                $due = $delivery->due_date ?: $delivery->received_at;
                $days = $due && $due->isPast() ? (int) $due->diffInDays($today) : 0;
                $bucket = match (true) {
                    $days <= 0 => 'current',
                    $days <= 30 => 'd1_30',
                    $days <= 60 => 'd31_60',
                    $days <= 90 => 'd61_90',
                    default => 'd90_plus',
                };
                $buckets[$bucket] += $slice;
                $remaining -= $slice;
            }

            if ($remaining > 0) {
                $buckets['d90_plus'] += $remaining;
            }

            return [
                'id' => $supplier->id,
                'supplier_id' => $supplier->id,
                'code' => $supplier->code,
                'name' => $supplier->name,
                'phone' => $supplier->phone ?: $supplier->mobile,
                'bucket_current' => $buckets['current'],
                'bucket_1_30' => $buckets['d1_30'],
                'bucket_31_60' => $buckets['d31_60'],
                'bucket_61_90' => $buckets['d61_90'],
                'bucket_90_plus' => $buckets['d90_plus'],
                'total_outstanding' => $outstanding,
            ];
        })->filter(fn (array $row) => $row['total_outstanding'] > 0)
            ->sortByDesc('total_outstanding')
            ->values();

        return [
            'rows' => $rows,
            'kpis' => [
                'suppliers' => $rows->count(),
                'current' => (int) $rows->sum('bucket_current'),
                'd1_30' => (int) $rows->sum('bucket_1_30'),
                'd31_90' => (int) $rows->sum(fn (array $row) => $row['bucket_31_60'] + $row['bucket_61_90']),
                'd90_plus' => (int) $rows->sum('bucket_90_plus'),
            ],
        ];
    }

    /** @return array{rows: Collection, kpis: array<string, mixed>} */
    protected function advanceReport(Request $request): array
    {
        $suppliers = $this->supplierQuery($request)->orderBy('name')->get();
        $balances = $this->balances($suppliers);
        $rows = $suppliers->map(function (Supplier $supplier) use ($balances): array {
            $balance = (int) ($balances[$supplier->id] ?? $supplier->current_balance);

            return [
                'id' => $supplier->id,
                'supplier_id' => $supplier->id,
                'code' => $supplier->code,
                'name' => $supplier->name,
                'phone' => $supplier->phone ?: $supplier->mobile,
                'advance_amount' => max(0, -$balance),
                'notes' => $supplier->notes,
            ];
        })->filter(fn (array $row) => $row['advance_amount'] > 0)
            ->sortByDesc('advance_amount')
            ->values();

        return [
            'rows' => $rows,
            'kpis' => [
                'suppliers' => $rows->count(),
                'advance' => (int) $rows->sum('advance_amount'),
                'largest' => (int) ($rows->max('advance_amount') ?: 0),
                'with_notes' => $rows->filter(fn (array $row) => filled($row['notes']))->count(),
                'average' => $rows->count() ? (int) round($rows->sum('advance_amount') / $rows->count()) : 0,
            ],
        ];
    }

    /** @return array{rows: Collection, kpis: array<string, mixed>} */
    protected function paymentReport(Request $request, string $from, string $to): array
    {
        $query = SupplierPayment::query()
            ->with('supplier:id,name,code,phone,mobile')
            ->whereDate('paid_at', '>=', $from)
            ->whereDate('paid_at', '<=', $to)
            ->orderByDesc('paid_at')
            ->orderByDesc('id');

        if ($supplierId = $request->query('supplier_id')) {
            $query->where('supplier_id', $supplierId);
        }
        if ($method = trim((string) $request->query('method'))) {
            if (in_array($method, SupplierPayment::METHODS, true)) {
                $query->where('method', $method);
            }
        }
        if ($term = trim((string) $request->query('q'))) {
            $like = "%{$term}%";
            $query->where(function (Builder $payment) use ($like) {
                $payment->where('number', 'like', $like)
                    ->orWhere('reference', 'like', $like)
                    ->orWhere('cheque_number', 'like', $like)
                    ->orWhere('bank_name', 'like', $like)
                    ->orWhere('notes', 'like', $like)
                    ->orWhereHas('supplier', fn (Builder $supplier) => $supplier
                        ->where('name', 'like', $like)
                        ->orWhere('code', 'like', $like)
                        ->orWhere('phone', 'like', $like)
                        ->orWhere('mobile', 'like', $like));
            });
        }

        $payments = $query->get();
        $rows = $payments->map(fn (SupplierPayment $payment): array => [
            'id' => $payment->id,
            'supplier_id' => $payment->supplier_id,
            'date' => optional($payment->paid_at)->toDateString(),
            'supplier_name' => $payment->supplier?->name ?: 'Unknown supplier',
            'supplier_code' => $payment->supplier?->code,
            'method' => $payment->method,
            'method_label' => $this->methodLabel($payment->method),
            'number' => $payment->number,
            'reference' => $payment->reference ?: $payment->cheque_number,
            'note' => $payment->notes,
            'amount' => (int) $payment->amount,
        ])->values();

        return [
            'rows' => $rows,
            'kpis' => [
                'payments' => $rows->count(),
                'paid' => (int) $rows->sum('amount'),
                'cash' => (int) $payments->where('method', SupplierPayment::METHOD_CASH)->sum('amount'),
                'bank_cheque' => (int) $payments->whereIn('method', [SupplierPayment::METHOD_BANK, SupplierPayment::METHOD_CHEQUE])->sum('amount'),
                'other' => (int) $payments->where('method', SupplierPayment::METHOD_OTHER)->sum('amount'),
            ],
        ];
    }

    /** @return array{rows: Collection, kpis: array<string, mixed>} */
    protected function topSuppliersReport(Request $request, string $from, string $to): array
    {
        $suppliers = $this->supplierQuery($request)->get();
        $ids = $suppliers->pluck('id');
        $balances = $this->balances($suppliers);
        $receipts = GoodsReceipt::query()
            ->whereIn('supplier_id', $ids)
            ->whereDate('received_at', '>=', $from)
            ->whereDate('received_at', '<=', $to)
            ->get(['id', 'supplier_id', 'purchase_order_id', 'total'])
            ->groupBy('supplier_id');
        $paid = SupplierPayment::query()
            ->whereIn('supplier_id', $ids)
            ->whereDate('paid_at', '>=', $from)
            ->whereDate('paid_at', '<=', $to)
            ->selectRaw('supplier_id, COALESCE(SUM(amount), 0) AS paid')
            ->groupBy('supplier_id')
            ->pluck('paid', 'supplier_id');

        $rows = $suppliers->map(function (Supplier $supplier) use ($balances, $receipts, $paid): ?array {
            $supplierReceipts = $receipts->get($supplier->id, collect());

            if ($supplierReceipts->isEmpty()) {
                return null;
            }

            return [
                'id' => $supplier->id,
                'supplier_id' => $supplier->id,
                'code' => $supplier->code,
                'name' => $supplier->name,
                'phone' => $supplier->phone ?: $supplier->mobile,
                'order_count' => $supplierReceipts->pluck('purchase_order_id')->filter()->unique()->count(),
                'delivery_count' => $supplierReceipts->count(),
                'total_purchases' => (int) $supplierReceipts->sum('total'),
                'total_paid' => (int) ($paid[$supplier->id] ?? 0),
                'outstanding' => max(0, (int) ($balances[$supplier->id] ?? $supplier->current_balance)),
            ];
        })->filter()->sortByDesc('total_purchases')->values();

        $rows = $rows->map(function (array $row, int $index): array {
            $row['rank'] = $index + 1;

            return $row;
        });

        return [
            'rows' => $rows,
            'kpis' => [
                'suppliers' => $rows->count(),
                'orders' => (int) $rows->sum('order_count'),
                'purchases' => (int) $rows->sum('total_purchases'),
                'paid' => (int) $rows->sum('total_paid'),
                'outstanding' => (int) $rows->sum('outstanding'),
            ],
        ];
    }

    /**
     * Products actually supplied in the period, aggregated from goods receipt
     * lines. A PO line is only an intention; a receipt line proves the product
     * arrived and carries the cost that entered stock.
     *
     * @return array{rows: Collection, kpis: array<string, mixed>}
     */
    protected function supplierProductsReport(Request $request, string $from, string $to): array
    {
        $query = GoodsReceiptLine::query()
            ->with([
                'goodsReceipt:id,supplier_id,number,reference,received_at',
                'goodsReceipt.supplier:id,name,code,phone,mobile',
                'inventoryItem:id,name,sku,base_unit_id',
                'inventoryItem.baseUnit:id,name,code',
            ])
            ->whereHas('goodsReceipt', function (Builder $receipt) use ($request, $from, $to) {
                $receipt->whereDate('received_at', '>=', $from)
                    ->whereDate('received_at', '<=', $to);

                if ($supplierId = $request->query('supplier_id')) {
                    $receipt->where('supplier_id', $supplierId);
                }
            });

        if ($term = trim((string) $request->query('q'))) {
            $like = "%{$term}%";
            $query->where(function (Builder $line) use ($like) {
                $line->whereHas('inventoryItem', fn (Builder $item) => $item
                    ->where('name', 'like', $like)
                    ->orWhere('sku', 'like', $like))
                    ->orWhereHas('goodsReceipt', fn (Builder $receipt) => $receipt
                        ->where('number', 'like', $like)
                        ->orWhere('reference', 'like', $like)
                        ->orWhereHas('supplier', fn (Builder $supplier) => $supplier
                            ->where('name', 'like', $like)
                            ->orWhere('code', 'like', $like)));
            });
        }

        $lines = $query->get();
        $rows = $lines
            ->groupBy(fn (GoodsReceiptLine $line) => $line->goodsReceipt?->supplier_id.'-'.$line->inventory_item_id)
            ->map(function (Collection $productLines, string $key): array {
                /** @var GoodsReceiptLine $first */
                $first = $productLines->first();
                /** @var GoodsReceiptLine $latest */
                $latest = $productLines->sortByDesc(fn (GoodsReceiptLine $line) =>
                    (optional($line->goodsReceipt?->received_at)->format('Ymd') ?: '00000000')
                    .str_pad((string) $line->id, 12, '0', STR_PAD_LEFT)
                )->first();
                $supplier = $first->goodsReceipt?->supplier;
                $item = $first->inventoryItem;
                $quantityReceived = (float) $productLines->sum('quantity_base');
                $quantityReturned = (float) $productLines->sum('returned_quantity_base');
                $costValue = (float) $productLines->sum(fn (GoodsReceiptLine $line) =>
                    (float) $line->unit_cost_base * (float) $line->quantity_base
                );

                return [
                    'id' => $key,
                    'supplier_id' => $supplier?->id,
                    'supplier_code' => $supplier?->code,
                    'supplier_name' => $supplier?->name ?: 'Unknown supplier',
                    'supplier_phone' => $supplier?->phone ?: $supplier?->mobile,
                    'inventory_item_id' => $item?->id,
                    'item_name' => $item?->name ?: 'Unknown product',
                    'sku' => $item?->sku,
                    'base_unit' => $item?->baseUnit?->code ?: $item?->baseUnit?->name,
                    'receipt_count' => $productLines->pluck('goods_receipt_id')->unique()->count(),
                    'quantity_received' => round($quantityReceived, 4),
                    'quantity_returned' => round($quantityReturned, 4),
                    'net_quantity' => round(max(0, $quantityReceived - $quantityReturned), 4),
                    'average_unit_cost' => $quantityReceived > 0 ? round($costValue / $quantityReceived, 2) : 0,
                    'latest_unit_cost' => round((float) $latest->unit_cost_base, 2),
                    'purchase_value' => (int) $productLines->sum(fn (GoodsReceiptLine $line) =>
                        (int) $line->line_total + (int) $line->tax_amount
                    ),
                    'last_received_at' => optional($latest->goodsReceipt?->received_at)->toDateString(),
                ];
            })
            ->sortByDesc('purchase_value')
            ->values();

        return [
            'rows' => $rows,
            'kpis' => [
                'supplier_products' => $rows->count(),
                'suppliers' => $rows->pluck('supplier_id')->filter()->unique()->count(),
                'products' => $rows->pluck('inventory_item_id')->filter()->unique()->count(),
                'quantity' => round((float) $rows->sum('net_quantity'), 4),
                'purchase_value' => (int) $rows->sum('purchase_value'),
            ],
        ];
    }

    /** @return array{rows: Collection, kpis: array<string, mixed>} */
    protected function purchaseOrdersReport(Request $request, string $from, string $to): array
    {
        $query = PurchaseOrder::query()
            ->with([
                'supplier:id,name,code,phone,mobile',
                'lines:id,purchase_order_id,quantity_base,received_quantity_base',
            ])
            ->whereDate('created_at', '>=', $from)
            ->whereDate('created_at', '<=', $to)
            ->orderByDesc('created_at')
            ->orderByDesc('id');

        if ($supplierId = $request->query('supplier_id')) {
            $query->where('supplier_id', $supplierId);
        }
        if ($status = trim((string) $request->query('status'))) {
            if (array_key_exists($status, PurchaseOrder::statuses())) {
                $query->where('status', $status);
            }
        }
        if ($term = trim((string) $request->query('q'))) {
            $like = "%{$term}%";
            $query->where(function (Builder $order) use ($like) {
                $order->where('number', 'like', $like)
                    ->orWhere('reference', 'like', $like)
                    ->orWhere('notes', 'like', $like)
                    ->orWhereHas('supplier', fn (Builder $supplier) => $supplier
                        ->where('name', 'like', $like)
                        ->orWhere('code', 'like', $like)
                        ->orWhere('phone', 'like', $like)
                        ->orWhere('mobile', 'like', $like));
            });
        }

        $orders = $query->get();
        $rows = $orders->map(fn (PurchaseOrder $order): array => [
            'id' => $order->id,
            'supplier_id' => $order->supplier_id,
            'number' => $order->number,
            'reference' => $order->reference,
            'supplier_name' => $order->supplier?->name ?: 'Unknown supplier',
            'supplier_code' => $order->supplier?->code,
            'created_at' => optional($order->created_at)->toDateString(),
            'expected_at' => optional($order->expected_at)->toDateString(),
            'status' => $order->status,
            'status_label' => PurchaseOrder::statuses()[$order->status] ?? ucfirst(str_replace('_', ' ', $order->status)),
            'items' => $order->lines->count(),
            'received_percent' => $order->receivedPercent(),
            'subtotal' => (int) $order->subtotal,
            'tax_total' => (int) $order->tax_total,
            'total' => (int) $order->total,
            'notes' => $order->notes,
        ])->values();
        $liveOrders = $orders->where('status', '!=', PurchaseOrder::STATUS_CANCELLED);

        return [
            'rows' => $rows,
            'kpis' => [
                'orders' => $rows->count(),
                'value' => (int) $liveOrders->sum('total'),
                'draft' => $orders->where('status', PurchaseOrder::STATUS_DRAFT)->count(),
                'awaiting' => $orders->whereIn('status', [
                    PurchaseOrder::STATUS_CONFIRMED,
                    PurchaseOrder::STATUS_PARTIALLY_RECEIVED,
                ])->count(),
                'received' => $orders->where('status', PurchaseOrder::STATUS_RECEIVED)->count(),
            ],
        ];
    }

    /** @param Collection<int, Supplier> $suppliers @return array<int, int> */
    protected function balances(Collection $suppliers): array
    {
        if ($suppliers->isEmpty()) {
            return [];
        }

        $ids = $suppliers->pluck('id');
        $balances = SupplierTransaction::query()
            ->whereIn('supplier_id', $ids)
            ->selectRaw("supplier_id, COALESCE(SUM(CASE WHEN type = 'credit' THEN amount ELSE -amount END), 0) AS balance")
            ->groupBy('supplier_id')
            ->pluck('balance', 'supplier_id')
            ->map(fn ($balance) => (int) $balance)
            ->all();
        $withHistory = SupplierTransaction::withoutGlobalScopes()
            ->whereIn('supplier_id', $ids)
            ->pluck('supplier_id')->unique();
        foreach ($suppliers as $supplier) {
            if (! array_key_exists($supplier->id, $balances)) {
                $balances[$supplier->id] = $withHistory->contains($supplier->id)
                    ? 0
                    : (int) $supplier->current_balance;
            }
        }

        return $balances;
    }

    protected function methodLabel(?string $method): string
    {
        return match ($method) {
            SupplierPayment::METHOD_CASH => 'Cash',
            SupplierPayment::METHOD_BANK => 'Bank transfer',
            SupplierPayment::METHOD_CHEQUE => 'Cheque',
            SupplierPayment::METHOD_OTHER => 'Other',
            default => $method ? ucfirst(str_replace('_', ' ', $method)) : 'Unknown',
        };
    }
}