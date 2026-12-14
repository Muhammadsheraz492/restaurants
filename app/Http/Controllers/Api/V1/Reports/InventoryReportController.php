<?php

namespace App\Http\Controllers\Api\V1\Reports;

use App\Services\BusinessDayService;
use App\Http\Controllers\Controller;
use App\Models\Category;
use App\Models\GoodsReceiptLine;
use App\Models\InventoryItem;
use App\Models\Order;
use App\Models\StockCount;
use App\Models\StockCountLine;
use App\Models\Stock;
use App\Models\StockMovement;
use App\Models\Supplier;
use App\Models\User;
use App\Models\Wastage;
use App\Services\SupplierLedgerService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;

/**
 * Phase 6 inventory reports: theoretical-vs-actual variance, wastage by reason,
 * food cost %, supplier price drift and payables ageing. Every query runs
 * through tenant-scoped models. Money is whole paisa on the wire.
 */
class InventoryReportController extends Controller
{
    public function __construct(protected SupplierLedgerService $supplierLedger)
    {
    }

    /** @return array{0:string,1:string} inclusive [from, to] dates */
    protected function range(Request $request): array
    {
        return [
            $request->query('from', now()->startOfMonth()->toDateString()),
            $request->query('to', BusinessDayService::today()),
        ];
    }

    /**
     * Theoretical vs actual, straight off posted stock counts in the range.
     * Theoretical is what the ledger believed at count time; actual is what was
     * physically counted; the difference is unexplained shrink (or gain).
     */
    public function theoreticalVsActual(Request $request): JsonResponse
    {
        [$from, $to] = $this->range($request);

        $countIds = StockCount::where('status', StockCount::STATUS_POSTED)
            ->whereBetween('business_date', [$from, $to])
            ->pluck('id');

        $lines = StockCountLine::whereIn('stock_count_id', $countIds)
            ->whereNotNull('counted_base')
            ->with('inventoryItem.baseUnit')
            ->get();

        $rows = $lines->groupBy('inventory_item_id')->map(function ($group) {
            $first = $group->first();

            return [
                'inventory_item_id' => $first->inventory_item_id,
                'item' => $first->inventoryItem?->name,
                'base_unit' => $first->inventoryItem?->baseUnit?->code,
                'counts' => $group->count(),
                'theoretical_base' => round((float) $group->sum(fn ($l) => (float) $l->theoretical_base), 4),
                'counted_base' => round((float) $group->sum(fn ($l) => (float) $l->counted_base), 4),
                'variance_base' => round((float) $group->sum(fn ($l) => (float) $l->variance_base), 4),
                'variance_value' => (int) $group->sum(fn ($l) => (int) $l->variance_value),
            ];
        })->values()->sortBy('variance_value')->values();

        return response()->json([
            'data' => $rows,
            'meta' => [
                'from' => $from,
                'to' => $to,
                'posted_counts' => $countIds->count(),
                'total_variance_value' => (int) $rows->sum('variance_value'),
            ],
        ]);
    }

    /**
     * Everything written off, grouped by WHY.
     *
     * Since wastage became a movement type rather than a document of its own,
     * the reason is the type — wastage, damage, expired, a staff meal, a
     * comp. Rows written by the old wastage screen carry the reason in
     * reason_code instead, so those are reported under the reason they were
     * given rather than lumped together as plain "wastage".
     */
    public function wastageByReason(Request $request): JsonResponse
    {
        [$from, $to] = $this->range($request);

        $writeOffTypes = [
            StockMovement::TYPE_WASTAGE,
            StockMovement::TYPE_DAMAGE,
            StockMovement::TYPE_EXPIRED,
            StockMovement::TYPE_STAFF_MEAL,
            StockMovement::TYPE_COMPLIMENTARY,
        ];

        $rows = StockMovement::whereIn('type', $writeOffTypes)
            ->whereBetween('business_date', [$from, $to])
            ->selectRaw('type, reason_code, COUNT(*) as entries, SUM(ABS(quantity_base)) as quantity_base, SUM(ABS(value)) as value')
            ->groupBy('type', 'reason_code')
            ->get()
            // A legacy row's reason_code is more specific than its type.
            ->groupBy(fn ($r) => $r->reason_code ?: $r->type)
            ->map(fn ($group, $reason) => [
                'reason_code' => $reason,
                'label' => Wastage::REASON_LABELS[$reason] ?? StockMovement::label($reason),
                'entries' => (int) $group->sum('entries'),
                'quantity_base' => round((float) $group->sum('quantity_base'), 4),
                'value' => (int) $group->sum('value'),
            ])
            ->values()
            ->sortByDesc('value')
            ->values();

        return response()->json([
            'data' => $rows,
            'meta' => [
                'from' => $from,
                'to' => $to,
                'total_value' => (int) $rows->sum('value'),
                'entries' => (int) $rows->sum('entries'),
                'reason_codes' => Wastage::reasonCodes(),
            ],
        ]);
    }

    /**
     * Food cost % per business day.
     *
     * COGS comes from the ledger (`sale` movements, valued at the cost in force
     * when the sale happened); net sales are completed-order subtotals less
     * discounts, i.e. revenue excluding tax. Wastage is reported alongside but
     * NOT folded into food cost — it is a separate loss line.
     */
    public function foodCostPercent(Request $request): JsonResponse
    {
        [$from, $to] = $this->range($request);

        $cogs = StockMovement::where('type', StockMovement::TYPE_SALE)
            ->whereBetween('business_date', [$from, $to])
            ->selectRaw('business_date as day, SUM(ABS(value)) as cogs')
            ->groupBy('day')
            ->pluck('cogs', 'day');

        $waste = StockMovement::where('type', StockMovement::TYPE_WASTAGE)
            ->whereBetween('business_date', [$from, $to])
            ->selectRaw('business_date as day, SUM(ABS(value)) as waste')
            ->groupBy('day')
            ->pluck('waste', 'day');

        $sales = Order::where('status', Order::STATUS_COMPLETED)
            ->whereBetween('completed_at', [$from.' 00:00:00', $to.' 23:59:59'])
            ->selectRaw('DATE(completed_at) as day, SUM(subtotal - discount_total) as net_sales, COUNT(*) as orders')
            ->groupBy('day')
            ->get()
            ->keyBy(fn ($r) => (string) $r->day);

        $days = collect(array_unique(array_merge(
            array_map('strval', array_keys($cogs->all())),
            array_map('strval', array_keys($waste->all())),
            $sales->keys()->all(),
        )))->sort()->values();

        $rows = $days->map(function (string $day) use ($cogs, $waste, $sales) {
            $net = (int) ($sales[$day]->net_sales ?? 0);
            $cost = (int) ($cogs[$day] ?? 0);

            return [
                'day' => $day,
                'orders' => (int) ($sales[$day]->orders ?? 0),
                'net_sales' => $net,
                'cogs' => $cost,
                'wastage' => (int) ($waste[$day] ?? 0),
                'food_cost_pct' => $net > 0 ? round($cost / $net * 100, 2) : null,
            ];
        });

        $netTotal = (int) $rows->sum('net_sales');
        $cogsTotal = (int) $rows->sum('cogs');

        return response()->json([
            'data' => $rows,
            'meta' => [
                'from' => $from,
                'to' => $to,
                'net_sales' => $netTotal,
                'cogs' => $cogsTotal,
                'wastage' => (int) $rows->sum('wastage'),
                'food_cost_pct' => $netTotal > 0 ? round($cogsTotal / $netTotal * 100, 2) : null,
            ],
        ]);
    }

    /**
     * Supplier price drift: for each item/supplier pair, the first and latest
     * landed cost per base unit seen on a goods receipt in the range, and the
     * move between them. This is what catches a supplier quietly raising prices.
     */
    public function supplierPriceDrift(Request $request): JsonResponse
    {
        [$from, $to] = $this->range($request);

        $lines = GoodsReceiptLine::with(['goodsReceipt', 'inventoryItem.baseUnit'])
            ->whereHas('goodsReceipt', fn ($q) => $q->whereBetween('received_at', [$from, $to]))
            ->get()
            ->sortBy(fn ($l) => optional($l->goodsReceipt->received_at)->toDateString().str_pad((string) $l->id, 10, '0', STR_PAD_LEFT));

        $supplierNames = Supplier::pluck('name', 'id');

        $rows = $lines
            ->groupBy(fn ($l) => $l->inventory_item_id.'-'.$l->goodsReceipt->supplier_id)
            ->map(function ($group) use ($supplierNames) {
                $first = $group->first();
                $last = $group->last();
                $firstCost = (float) $first->unit_cost_base;
                $lastCost = (float) $last->unit_cost_base;

                return [
                    'inventory_item_id' => $first->inventory_item_id,
                    'item' => $first->inventoryItem?->name,
                    'base_unit' => $first->inventoryItem?->baseUnit?->code,
                    'supplier_id' => $first->goodsReceipt->supplier_id,
                    'supplier' => $supplierNames[$first->goodsReceipt->supplier_id] ?? 'Unknown',
                    'receipts' => $group->count(),
                    'first_received_at' => optional($first->goodsReceipt->received_at)->toDateString(),
                    'last_received_at' => optional($last->goodsReceipt->received_at)->toDateString(),
                    'first_unit_cost' => round($firstCost, 4),
                    'last_unit_cost' => round($lastCost, 4),
                    'change' => round($lastCost - $firstCost, 4),
                    'change_pct' => $firstCost > 0 ? round(($lastCost - $firstCost) / $firstCost * 100, 2) : null,
                ];
            })
            ->values()
            ->sortByDesc(fn ($r) => $r['change_pct'] ?? -INF)
            ->values();

        return response()->json([
            'data' => $rows,
            'meta' => ['from' => $from, 'to' => $to],
        ]);
    }

    /**
     * Payables ageing: what each supplier is owed, bucketed by how long the
     * debt has been sitting there.
     *
     * Payments settle a supplier's running balance rather than a named invoice,
     * so ageing runs per supplier — SupplierLedgerService walks their
     * deliveries newest first and consumes the balance as it goes, leaving the
     * remainder in the oldest bucket. A supplier we have paid ahead ages to
     * nothing.
     */
    public function payablesAgeing(Request $request): JsonResponse
    {
        $asOf = $request->query('as_of', BusinessDayService::today());

        $buckets = ['current' => 0, '1_30' => 0, '31_60' => 0, '61_90' => 0, 'over_90' => 0];

        // Only suppliers actually owed money have anything to age.
        $rows = Supplier::query()
            ->orderBy('name')
            ->get()
            ->map(function (Supplier $supplier) use (&$buckets) {
                $outstanding = $this->supplierLedger->balance($supplier);
                if ($outstanding <= 0) {
                    return null;
                }

                $aged = $this->supplierLedger->ageing($supplier);

                // The service's bucket keys, mapped onto this report's.
                foreach ([
                    'current' => 'current',
                    'd1_30' => '1_30',
                    'd31_60' => '31_60',
                    'd61_90' => '61_90',
                    'd90_plus' => 'over_90',
                ] as $from => $to) {
                    $buckets[$to] += $aged[$from];
                }

                $oldest = $supplier->goodsReceipts()
                    ->whereNotNull('due_date')
                    ->orderBy('due_date')
                    ->value('due_date');

                return [
                    'supplier_id' => $supplier->id,
                    'supplier' => $supplier->name,
                    'code' => $supplier->code,
                    'payment_terms_days' => (int) $supplier->payment_terms_days,
                    'outstanding' => $outstanding,
                    'current' => $aged['current'],
                    'd1_30' => $aged['d1_30'],
                    'd31_60' => $aged['d31_60'],
                    'd61_90' => $aged['d61_90'],
                    'd90_plus' => $aged['d90_plus'],
                    'oldest_due' => $oldest ? substr((string) $oldest, 0, 10) : null,
                ];
            })
            ->filter()
            ->values();

        return response()->json([
            'data' => $rows,
            'meta' => [
                'as_of' => $asOf,
                'buckets' => $buckets,
                'total_outstanding' => (int) $rows->sum('outstanding'),
            ],
        ]);
    }

    /**
     * The inventory report suite. One tab is returned per request so the
     * ledger is not shipped when the user is looking at current stock.
     */
    public function inventoryReport(Request $request): JsonResponse
    {
        $tabs = ['current', 'ledger', 'valuation', 'low_stock', 'movement', 'usage', 'losses', 'batches'];
        $tab = (string) $request->query('tab', 'current');

        if (! in_array($tab, $tabs, true)) {
            return response()->json(['message' => 'Unknown inventory report tab.'], 422);
        }

        [$from, $to] = $this->range($request);
        $allItems = InventoryItem::with(['baseUnit', 'category'])->orderBy('name')->get();
        $items = $this->reportItems($request, $allItems);
        $options = $this->reportOptions($allItems);

        $result = match ($tab) {
            'current' => $this->currentStockReport($items),
            'ledger' => $this->ledgerReport($request, $items, $from, $to),
            'valuation' => $this->valuationReport($items),
            'low_stock' => $this->lowStockReport($request, $items),
            'movement' => $this->movementReport($items, $from, $to),
            'usage' => $this->usageReport($items, $from, $to),
            'losses' => $this->lossReport($request, $items, $from, $to),
            'batches' => $this->batchReport($request, $items),
        };

        return response()->json([
            'data' => $result['rows'],
            'meta' => [
                'tab' => $tab,
                'from' => $from,
                'to' => $to,
                'kpis' => $result['kpis'],
                'options' => $options,
                'details' => $result['details'] ?? [],
            ],
        ]);
    }

    /** @param Collection<int, InventoryItem> $allItems */
    protected function reportItems(Request $request, Collection $allItems): Collection
    {
        $q = mb_strtolower(trim((string) $request->query('q')));
        $categoryId = $request->query('category_id');
        $itemId = $request->query('inventory_item_id');

        return $allItems->filter(function (InventoryItem $item) use ($q, $categoryId, $itemId) {
            if ($categoryId !== null && $categoryId !== '' && (int) $item->category_id !== (int) $categoryId) {
                return false;
            }
            if ($itemId !== null && $itemId !== '' && (int) $item->id !== (int) $itemId) {
                return false;
            }
            if ($q === '') {
                return true;
            }

            return str_contains(mb_strtolower(implode(' ', array_filter([
                $item->name,
                $item->sku,
                $item->category?->name,
            ]))), $q);
        })->values();
    }

    /** @param Collection<int, InventoryItem> $items */
    protected function reportOptions(Collection $items): array
    {
        $itemIds = $items->pluck('id');
        $batches = Stock::with('inventoryItem')
            ->whereIn('inventory_item_id', $itemIds)
            ->whereNotNull('batch_number')
            ->orderBy('batch_number')
            ->get()
            ->map(fn (Stock $stock) => [
                'value' => $stock->batch_number,
                'label' => $stock->batch_number.' · '.($stock->inventoryItem?->name ?? 'Item'),
            ])
            ->unique('value')
            ->values()
            ->all();

        $referenceTypes = StockMovement::whereIn('inventory_item_id', $itemIds)
            ->whereNotNull('source_type')
            ->pluck('source_type')
            ->map(fn ($type) => class_basename((string) $type))
            ->unique()->sort()->values()
            ->map(fn ($type) => ['value' => $type, 'label' => $type])
            ->all();

        $branchIds = auth()->user()?->branchIdsForCurrentContext();
        $users = User::query()->where('is_active', true)
            ->when($branchIds !== null, function ($query) use ($branchIds) {
                $query->where(function ($visible) use ($branchIds) {
                    $visible->whereIn('branch_id', $branchIds->all())
                        ->orWhereHas('branches', fn ($branches) => $branches->whereIn('branches.id', $branchIds->all()));
                });
            })
            ->orderBy('name')->get(['id', 'name'])
            ->map(fn (User $user) => ['value' => $user->id, 'label' => $user->name])->values()->all();

        return [
            'items' => $items->map(fn (InventoryItem $item) => [
                'value' => $item->id,
                'label' => $item->name.($item->sku ? ' · '.$item->sku : ''),
            ])->values()->all(),
            'categories' => Category::orderBy('name')->get(['id', 'name'])
                ->map(fn (Category $category) => ['value' => $category->id, 'label' => $category->name])->values()->all(),
            'batches' => $batches,
            'movement_types' => collect(StockMovement::TYPE_LABELS)
                ->map(fn ($label, $value) => ['value' => $value, 'label' => $label])->values()->all(),
            'loss_types' => collect(StockMovement::TYPE_LABELS)
                ->only([
                    StockMovement::TYPE_WASTAGE,
                    StockMovement::TYPE_DAMAGE,
                    StockMovement::TYPE_EXPIRED,
                    StockMovement::TYPE_ADJUSTMENT,
                    StockMovement::TYPE_STAFF_MEAL,
                    StockMovement::TYPE_COMPLIMENTARY,
                ])
                ->map(fn ($label, $value) => ['value' => $value, 'label' => $label])->values()->all(),
            'reference_types' => $referenceTypes,
            'users' => $users,
            'statuses' => [
                ['value' => 'in_stock', 'label' => 'In stock'],
                ['value' => 'low_stock', 'label' => 'Low stock'],
                ['value' => 'out_of_stock', 'label' => 'Out of stock'],
            ],
            'expiry_periods' => [
                ['value' => 'expired', 'label' => 'Expired'],
                ['value' => '7', 'label' => 'Next 7 days'],
                ['value' => '30', 'label' => 'Next 30 days'],
                ['value' => 'no_expiry', 'label' => 'No expiry date'],
            ],
        ];
    }

    /** @param Collection<int, InventoryItem> $items */
    protected function currentStockReport(Collection $items): array
    {
        $batches = Stock::whereIn('inventory_item_id', $items->pluck('id'))
            ->get()->groupBy('inventory_item_id');
        $tenantStockItemIds = Stock::withoutGlobalScopes()
            ->where('tenant_id', auth()->user()->tenant_id)
            ->whereIn('inventory_item_id', $items->pluck('id'))
            ->pluck('inventory_item_id')->unique()->flip();
        $rows = $items->map(function (InventoryItem $item) use ($batches, $tenantStockItemIds) {
            $allLayers = $batches->get($item->id, collect());
            $live = $allLayers->where('quantity_base', '>', 0);
            $next = $live->whereNotNull('expiry_date')->sortBy('expiry_date')->first();
            $onHand = (float) $allLayers->sum(fn (Stock $stock) => (float) $stock->quantity_base);
            if (! $tenantStockItemIds->has($item->id)) {
                $onHand = (float) $item->on_hand_base;
            }
            $value = (int) $allLayers->sum(fn (Stock $stock) => $stock->value());
            if (! $tenantStockItemIds->has($item->id)) {
                $value = (int) round($onHand * (float) $item->cost_per_base_unit);
            }
            $cost = $onHand != 0.0 ? $value / $onHand : (float) $item->cost_per_base_unit;
            $status = $onHand <= 0
                ? 'out_of_stock'
                : ((float) $item->reorder_level_base > 0 && $onHand <= (float) $item->reorder_level_base
                    ? 'low_stock'
                    : 'in_stock');

            return [
                'id' => $item->id,
                'inventory_item_id' => $item->id,
                'name' => $item->name,
                'sku' => $item->sku,
                'category' => $item->category?->name,
                'category_id' => $item->category_id,
                'base_unit' => $item->baseUnit?->code,
                'available' => round($onHand, 4),
                'on_hand_base' => round($onHand, 4),
                'avg_cost' => round($cost, 4),
                'cost_per_base_unit' => $cost,
                'stock_value' => $value,
                'value' => $value,
                'reorder_level' => (float) $item->reorder_level_base,
                'reorder_level_base' => (float) $item->reorder_level_base,
                'status' => $status,
                'stock_status' => $status,
                'batch_count' => $live->count(),
                'batches' => $live->count(),
                'next_expiry' => optional($next?->expiry_date)->toDateString(),
                'days_to_expiry' => $next?->daysToExpiry(),
                'expired_batches' => $live->filter(fn (Stock $stock) => $stock->isExpired())->count(),
            ];
        })->values();

        return [
            'rows' => $rows,
            'kpis' => [
                'items' => $rows->count(),
                'total_qty' => round((float) $rows->sum('available'), 4),
                'total_value' => (int) $rows->sum('stock_value'),
                'low_stock' => $rows->where('status', 'low_stock')->count(),
                'out_of_stock' => $rows->where('status', 'out_of_stock')->count(),
                'expiring_soon' => $rows->filter(fn (array $row) => $row['days_to_expiry'] !== null && $row['days_to_expiry'] >= 0 && $row['days_to_expiry'] <= 7)->count(),
            ],
            'details' => [],
        ];
    }

    /** @param Collection<int, InventoryItem> $items */
    protected function ledgerReport(Request $request, Collection $items, string $from, string $to): array
    {
        $itemIds = $items->pluck('id');
        $batch = trim((string) $request->query('batch'));
        $all = StockMovement::with(['inventoryItem.baseUnit', 'inventoryItem.category', 'stock', 'creator'])
            ->whereIn('inventory_item_id', $itemIds)
            ->whereDate('business_date', '<=', $to)
            ->when($batch !== '', fn ($query) => $query->whereHas('stock', fn ($stock) => $stock->where('batch_number', $batch)))
            ->orderBy('business_date')->orderBy('id')->get();

        $balances = [];
        $opening = [];
        $rows = [];
        $inValue = 0;
        $outValue = 0;
        $inQty = 0.0;
        $outQty = 0.0;
        $type = trim((string) $request->query('type'));
        $referenceType = trim((string) $request->query('reference_type'));
        $userId = trim((string) $request->query('created_by'));
        $search = mb_strtolower(trim((string) $request->query('ledger_q', $request->query('q'))));

        foreach ($all as $movement) {
            $itemId = (int) $movement->inventory_item_id;
            $quantity = (float) $movement->quantity_base;
            $balances[$itemId] = ($balances[$itemId] ?? 0.0) + $quantity;
            $date = optional($movement->business_date)->toDateString();

            if ($date < $from) {
                $opening[$itemId] = ($opening[$itemId] ?? 0.0) + $quantity;
                continue;
            }
            if ($date > $to || ($type !== '' && $movement->type !== $type) || ($userId !== '' && (int) $movement->created_by !== (int) $userId)) {
                continue;
            }

            $sourceType = $movement->source_type ? class_basename((string) $movement->source_type) : 'Manual';
            $searchText = mb_strtolower(implode(' ', array_filter([
                $movement->inventoryItem?->name,
                $movement->inventoryItem?->sku,
                $movement->reason,
                $movement->reason_code,
                $movement->journal_reference,
                $sourceType,
            ])));
            if ($referenceType !== '' && $sourceType !== $referenceType) continue;
            if ($search !== '' && ! str_contains($searchText, $search)) continue;

            $in = max(0, $quantity);
            $out = max(0, -$quantity);
            $inQty += $in;
            $outQty += $out;
            $inValue += $quantity > 0 ? abs((int) $movement->value) : 0;
            $outValue += $quantity < 0 ? abs((int) $movement->value) : 0;
            $rows[] = [
                'id' => $movement->id,
                'business_date' => $date,
                'inventory_item_id' => $itemId,
                'product' => $movement->inventoryItem?->name,
                'sku' => $movement->inventoryItem?->sku,
                'category' => $movement->inventoryItem?->category?->name,
                'batch' => $movement->stock?->batch_number ?: ($movement->stock_id ? 'Batch #'.$movement->stock_id : null),
                'movement_type' => $movement->type,
                'movement' => StockMovement::label($movement->type),
                'reference_type' => $sourceType,
                'reference' => $movement->journal_reference ?: ($movement->source_id ? $sourceType.' #'.$movement->source_id : ($movement->reason ?: 'Manual')),
                'qty_in' => round($in, 4),
                'qty_out' => round($out, 4),
                'balance' => round($balances[$itemId], 4),
                'unit' => $movement->inventoryItem?->baseUnit?->code,
                'unit_cost' => (float) $movement->unit_cost,
                'value' => (int) $movement->value,
                'user' => $movement->creator?->name,
                'reason' => $movement->reason,
            ];
        }

        return [
            'rows' => collect(array_reverse($rows))->values(),
            'kpis' => [
                'entries' => count($rows),
                'opening_qty' => round((float) collect($opening)->sum(), 4),
                'in_qty' => round($inQty, 4),
                'out_qty' => round($outQty, 4),
                'in_value' => $inValue,
                'out_value' => $outValue,
                'net_value' => $inValue - $outValue,
            ],
            'details' => [],
        ];
    }

    /** @param Collection<int, InventoryItem> $items */
    protected function valuationReport(Collection $items): array
    {
        $stocks = Stock::with('inventoryItem')
            ->whereIn('inventory_item_id', $items->pluck('id'))
            ->where('quantity_base', '>', 0)->orderBy('expiry_date')->orderBy('received_at')->get()
            ->groupBy('inventory_item_id');
        $tenantStockItemIds = Stock::withoutGlobalScopes()
            ->where('tenant_id', auth()->user()->tenant_id)
            ->whereIn('inventory_item_id', $items->pluck('id'))
            ->pluck('inventory_item_id')->unique()->flip();
        $rows = $items->map(function (InventoryItem $item) use ($stocks, $tenantStockItemIds) {
            $live = $stocks->get($item->id, collect());
            $quantity = (float) $live->sum(fn (Stock $stock) => (float) $stock->quantity_base);
            $value = (int) $live->sum(fn (Stock $stock) => $stock->value());
            if ($live->isEmpty() && ! $tenantStockItemIds->has($item->id) && (float) $item->on_hand_base !== 0.0) {
                $quantity = (float) $item->on_hand_base;
                $value = (int) round($quantity * (float) $item->cost_per_base_unit);
            }

            return [
                'id' => $item->id,
                'inventory_item_id' => $item->id,
                'product' => $item->name,
                'category' => $item->category?->name,
                'qty' => round($quantity, 4),
                'unit' => $item->baseUnit?->code,
                'cost_per_unit' => $quantity ? round($value / $quantity, 4) : (float) $item->cost_per_base_unit,
                'stock_value' => $value,
                'share_percent' => 0,
                'batch_count' => $live->count(),
            ];
        })->values();
        $total = (int) $rows->sum('stock_value');
        $rows = $rows->map(function (array $row) use ($total) {
            $row['share_percent'] = $total !== 0 ? round($row['stock_value'] / $total * 100, 2) : 0;
            return $row;
        });
        $batchDetails = $stocks->flatten()->map(fn (Stock $stock) => [
            'id' => $stock->id,
            'inventory_item_id' => $stock->inventory_item_id,
            'product' => $stock->inventoryItem?->name,
            'batch' => $stock->batch_number ?: 'Loose stock',
            'qty' => round((float) $stock->quantity_base, 4),
            'unit' => $items->firstWhere('id', $stock->inventory_item_id)?->baseUnit?->code,
            'cost_per_unit' => (float) $stock->unit_cost,
            'stock_value' => $stock->value(),
            'expiry' => optional($stock->expiry_date)->toDateString(),
        ])->values();

        return [
            'rows' => $rows,
            'kpis' => [
                'total_value' => $total,
                'items' => $rows->filter(fn (array $row) => $row['qty'] != 0)->count(),
                'batches' => $batchDetails->count(),
                'largest_value' => (int) ($rows->sortByDesc('stock_value')->first()['stock_value'] ?? 0),
                'average_cost' => $rows->count() ? round($total / max(1, (float) $rows->sum('qty')), 4) : 0,
            ],
            'details' => ['batches' => $batchDetails],
        ];
    }

    /** @param Collection<int, InventoryItem> $items */
    protected function lowStockReport(Request $request, Collection $items): array
    {
        $status = trim((string) $request->query('status'));
        $allRows = collect($this->currentStockReport($items)['rows']);
        $rows = $allRows->filter(fn (array $row) => in_array($row['status'], ['low_stock', 'out_of_stock'], true)
            && ($status === '' || $row['status'] === $status))
            ->map(function (array $row) {
                $shortage = max(0, (float) $row['reorder_level'] - (float) $row['available']);
                $critical = $row['status'] === 'out_of_stock'
                    || ((float) $row['reorder_level'] > 0 && (float) $row['available'] <= (float) $row['reorder_level'] / 2);
                return $row + ['current' => $row['available'], 'minimum' => null, 'shortage' => round($shortage, 4), 'critical' => $critical];
            })->values();

        return [
            'rows' => $rows,
            'kpis' => [
                'low' => $allRows->where('status', 'low_stock')->count(),
                'out' => $allRows->where('status', 'out_of_stock')->count(),
                'below_reorder' => $allRows->whereIn('status', ['low_stock', 'out_of_stock'])->count(),
                'critical' => $allRows->filter(fn (array $row) => $row['status'] === 'out_of_stock' || ((float) $row['reorder_level'] > 0 && (float) $row['available'] <= (float) $row['reorder_level'] / 2))->count(),
                'shortage' => round((float) $rows->sum('shortage'), 4),
            ],
            'details' => [],
        ];
    }

    /** @param Collection<int, InventoryItem> $items */
    protected function movementReport(Collection $items, string $from, string $to): array
    {
        $movements = StockMovement::whereIn('inventory_item_id', $items->pluck('id'))
            ->whereDate('business_date', '<=', $to)->orderBy('business_date')->orderBy('id')->get();
        $summary = [];
        $breakdown = [];
        foreach ($items as $item) {
            $summary[$item->id] = [
                'id' => $item->id, 'inventory_item_id' => $item->id, 'product' => $item->name,
                'category' => $item->category?->name, 'unit' => $item->baseUnit?->code,
                'opening' => 0.0, 'total_in' => 0.0, 'total_out' => 0.0, 'closing' => 0.0,
                'movement' => 0.0, 'movement_class' => 'no_movement',
            ];
            $breakdown[$item->id] = [];
        }

        foreach ($movements as $movement) {
            $itemId = (int) $movement->inventory_item_id;
            if (! isset($summary[$itemId])) continue;
            $quantity = (float) $movement->quantity_base;
            $date = optional($movement->business_date)->toDateString();
            if ($date < $from) {
                $summary[$itemId]['opening'] += $quantity;
                continue;
            }
            if ($date > $to) continue;
            $in = max(0, $quantity);
            $out = max(0, -$quantity);
            $summary[$itemId]['total_in'] += $in;
            $summary[$itemId]['total_out'] += $out;
            $summary[$itemId]['movement'] += $in + $out;
            $key = $movement->type;
            $breakdown[$itemId][$key] ??= [
                'id' => $itemId.'-'.$key, 'movement_type' => $key,
                'movement' => StockMovement::label($key), 'qty_in' => 0.0,
                'qty_out' => 0.0, 'value' => 0,
            ];
            $breakdown[$itemId][$key]['qty_in'] += $in;
            $breakdown[$itemId][$key]['qty_out'] += $out;
            $breakdown[$itemId][$key]['value'] += abs((int) $movement->value);
        }

        $rows = collect($summary)->map(function (array $row) {
            $row['closing'] = $row['opening'] + $row['total_in'] - $row['total_out'];
            return $row;
        });
        $averageOut = $rows->filter(fn (array $row) => $row['total_out'] > 0)->avg('total_out') ?: 0;
        $rows = $rows->map(function (array $row) use ($averageOut) {
            $row['movement_class'] = $row['total_out'] <= 0 ? 'no_movement' : ($row['total_out'] > $averageOut ? 'fast' : 'slow');
            foreach (['opening', 'total_in', 'total_out', 'closing', 'movement'] as $key) $row[$key] = round($row[$key], 4);
            return $row;
        })->values();
        $detailRows = collect($breakdown)->mapWithKeys(fn (array $types, $itemId) => [
            $itemId => collect($types)->map(function (array $row) {
                $row['qty_in'] = round($row['qty_in'], 4);
                $row['qty_out'] = round($row['qty_out'], 4);
                return $row;
            })->values(),
        ]);

        return [
            'rows' => $rows,
            'kpis' => [
                'items' => $rows->count(), 'total_in' => round((float) $rows->sum('total_in'), 4),
                'total_out' => round((float) $rows->sum('total_out'), 4), 'movement' => round((float) $rows->sum('movement'), 4),
                'fast' => $rows->where('movement_class', 'fast')->count(), 'slow' => $rows->where('movement_class', 'slow')->count(),
                'no_movement' => $rows->where('movement_class', 'no_movement')->count(),
            ],
            'details' => ['movement_breakdown' => $detailRows],
        ];
    }

    /** @param Collection<int, InventoryItem> $items */
    protected function usageReport(Collection $items, string $from, string $to): array
    {
        $movements = StockMovement::whereIn('inventory_item_id', $items->pluck('id'))
            ->where('quantity_base', '<', 0)->whereBetween('business_date', [$from, $to])->get();
        $groups = [];
        foreach ($movements as $movement) {
            $id = (int) $movement->inventory_item_id;
            $item = $items->firstWhere('id', $id);
            $row = $groups[$id] ?? [
                'id' => $id, 'inventory_item_id' => $id, 'product' => $item?->name,
                'category' => $item?->category?->name, 'unit' => $item?->baseUnit?->code,
                'recipe_usage' => 0.0, 'staff_meal' => 0.0, 'complimentary' => 0.0,
                'other_usage' => 0.0, 'total_usage' => 0.0, 'cost' => 0,
            ];
            $quantity = abs((float) $movement->quantity_base);
            if ($movement->type === StockMovement::TYPE_SALE) $row['recipe_usage'] += $quantity;
            elseif ($movement->type === StockMovement::TYPE_STAFF_MEAL) $row['staff_meal'] += $quantity;
            elseif ($movement->type === StockMovement::TYPE_COMPLIMENTARY) $row['complimentary'] += $quantity;
            else $row['other_usage'] += $quantity;
            $row['total_usage'] += $quantity;
            $row['cost'] += abs((int) $movement->value);
            $groups[$id] = $row;
        }
        $rows = collect($groups)->map(function (array $row) {
            foreach (['recipe_usage', 'staff_meal', 'complimentary', 'other_usage', 'total_usage'] as $key) $row[$key] = round($row[$key], 4);
            return $row;
        })->sortByDesc('cost')->values();

        return [
            'rows' => $rows,
            'kpis' => [
                'items' => $rows->count(), 'recipe_usage' => round((float) $rows->sum('recipe_usage'), 4),
                'staff_meal' => round((float) $rows->sum('staff_meal'), 4), 'complimentary' => round((float) $rows->sum('complimentary'), 4),
                'other_usage' => round((float) $rows->sum('other_usage'), 4), 'total_usage' => round((float) $rows->sum('total_usage'), 4),
                'cost' => (int) $rows->sum('cost'),
            ],
            'details' => ['recipe_breakdown' => $this->recipeUsageBreakdown($items, $from, $to)],
        ];
    }

    /** Recipe detail explains sale usage by the recipes on completed orders. */
    protected function recipeUsageBreakdown(Collection $items, string $from, string $to): array
    {
        $orders = Order::where('status', Order::STATUS_COMPLETED)
            ->whereBetween('completed_at', [$from.' 00:00:00', $to.' 23:59:59'])
            ->with([
                'items.variant.recipe.lines.inventoryItem',
                'items.modifiers.modifier.recipe.lines.inventoryItem',
                'items.halves.variant.recipe.lines.inventoryItem',
            ])->get();
        $rows = [];
        $add = function ($recipe, string $recipeName, float $multiplier) use (&$rows, $items): void {
            if (! $recipe) return;
            foreach ($recipe->lines as $line) {
                $itemId = (int) $line->inventory_item_id;
                if (! $items->contains('id', $itemId)) continue;
                $quantity = (float) $line->quantity_base * (1 + ((float) $line->waste_pct / 100)) * $multiplier;
                $key = $itemId.'|'.$recipeName;
                $rows[$key] ??= ['id' => $key, 'inventory_item_id' => $itemId, 'recipe' => $recipeName, 'quantity' => 0.0, 'cost' => 0];
                $rows[$key]['quantity'] += $quantity;
                $rows[$key]['cost'] += (int) round($quantity * (float) ($line->inventoryItem?->cost_per_base_unit ?? 0));
            }
        };
        foreach ($orders as $order) {
            foreach ($order->items as $item) {
                if ($item->is_voided) continue;
                $quantity = (float) $item->quantity;
                $add($item->variant?->recipe, $item->name ?: 'Recipe', $quantity);
                foreach ($item->modifiers as $modifier) $add($modifier->modifier?->recipe, $item->name.' · '.$modifier->name, (float) $modifier->lineQuantity($item));
                foreach ($item->halves as $half) $add($half->variant?->recipe, $half->name ?: $item->name, $quantity * (float) $half->multiplier);
            }
        }
        return collect($rows)->map(function (array $row) { $row['quantity'] = round($row['quantity'], 4); return $row; })->values()->all();
    }

    /** @param Collection<int, InventoryItem> $items */
    protected function lossReport(Request $request, Collection $items, string $from, string $to): array
    {
        $types = [
            StockMovement::TYPE_WASTAGE, StockMovement::TYPE_DAMAGE, StockMovement::TYPE_EXPIRED,
            StockMovement::TYPE_ADJUSTMENT, StockMovement::TYPE_STAFF_MEAL, StockMovement::TYPE_COMPLIMENTARY,
        ];
        $query = StockMovement::with(['inventoryItem.baseUnit', 'inventoryItem.category', 'stock', 'creator'])
            ->whereIn('inventory_item_id', $items->pluck('id'))->whereIn('type', $types)
            ->whereBetween('business_date', [$from, $to])->orderByDesc('business_date')->orderByDesc('id');
        if ($type = trim((string) $request->query('loss_type'))) $query->where('type', $type);
        if ($userId = trim((string) $request->query('created_by'))) $query->where('created_by', $userId);

        $movements = $query->get();
        $rows = $movements->map(fn (StockMovement $movement) => [
            'id' => $movement->id,
            'business_date' => optional($movement->business_date)->toDateString(),
            'product' => $movement->inventoryItem?->name,
            'category' => $movement->inventoryItem?->category?->name,
            'batch' => $movement->stock?->batch_number,
            'type' => $movement->type,
            'loss_type' => StockMovement::label($movement->type),
            'direction' => $movement->direction(),
            'quantity' => abs((float) $movement->quantity_base),
            'unit' => $movement->inventoryItem?->baseUnit?->code,
            'value' => abs((int) $movement->value),
            'difference' => (int) $movement->value,
            'reason' => $movement->reason ?: $movement->reason_code,
            'user' => $movement->creator?->name,
        ])->values();
        $lossTypes = [StockMovement::TYPE_WASTAGE, StockMovement::TYPE_DAMAGE, StockMovement::TYPE_EXPIRED];

        return [
            'rows' => $rows,
            'kpis' => [
                'total_loss' => (int) $movements->whereIn('type', $lossTypes)->sum(fn (StockMovement $movement) => abs((int) $movement->value)),
                'wastage' => (int) $movements->where('type', StockMovement::TYPE_WASTAGE)->sum(fn (StockMovement $movement) => abs((int) $movement->value)),
                'expired' => (int) $movements->where('type', StockMovement::TYPE_EXPIRED)->sum(fn (StockMovement $movement) => abs((int) $movement->value)),
                'damage' => (int) $movements->where('type', StockMovement::TYPE_DAMAGE)->sum(fn (StockMovement $movement) => abs((int) $movement->value)),
                'adjustment_difference' => (int) $movements->where('type', StockMovement::TYPE_ADJUSTMENT)->sum('value'),
                'staff_complimentary' => (int) $movements->whereIn('type', [StockMovement::TYPE_STAFF_MEAL, StockMovement::TYPE_COMPLIMENTARY])->sum(fn (StockMovement $movement) => abs((int) $movement->value)),
                'entries' => $rows->count(),
            ],
            'details' => [],
        ];
    }

    /** @param Collection<int, InventoryItem> $items */
    protected function batchReport(Request $request, Collection $items): array
    {
        $expiry = trim((string) $request->query('expiry'));
        $today = BusinessDayService::today();
        $next7 = now()->addDays(7)->toDateString();
        $next30 = now()->addDays(30)->toDateString();
        $stocks = Stock::with(['inventoryItem.baseUnit', 'inventoryItem.category'])
            ->whereIn('inventory_item_id', $items->pluck('id'))->where('quantity_base', '>', 0)
            ->orderBy('expiry_date')->orderBy('received_at')->orderBy('id')->get();
        $outgoingByStock = StockMovement::whereIn('stock_id', $stocks->pluck('id'))
            ->where('quantity_base', '<', 0)->selectRaw('stock_id, SUM(ABS(quantity_base)) as used')
            ->groupBy('stock_id')->pluck('used', 'stock_id');

        $rows = $stocks->map(function (Stock $stock) use ($outgoingByStock) {
            $remaining = (float) $stock->quantity_base;
            $initial = $remaining + (float) ($outgoingByStock[$stock->id] ?? 0);
            $days = $stock->daysToExpiry();
            $status = $stock->expiry_date === null ? 'no_expiry' : ($days < 0 ? 'expired' : ($days <= 7 ? 'expiring_soon' : 'good'));
            return [
                'id' => $stock->id, 'inventory_item_id' => $stock->inventory_item_id,
                'product' => $stock->inventoryItem?->name, 'category' => $stock->inventoryItem?->category?->name,
                'batch' => $stock->batch_number ?: 'Loose stock', 'received_at' => optional($stock->received_at)->toDateString(),
                'initial_qty' => round($initial, 4), 'remaining' => round($remaining, 4),
                'unit' => $stock->inventoryItem?->baseUnit?->code, 'unit_cost' => (float) $stock->unit_cost,
                'stock_value' => $stock->value(), 'expiry' => optional($stock->expiry_date)->toDateString(),
                'days_left' => $days, 'status' => $status,
            ];
        })->filter(function (array $row) use ($expiry, $today, $next7, $next30) {
            if ($expiry === 'expired') return $row['status'] === 'expired';
            if ($expiry === '7') return $row['expiry'] !== null && $row['expiry'] >= $today && $row['expiry'] <= $next7;
            if ($expiry === '30') return $row['expiry'] !== null && $row['expiry'] >= $today && $row['expiry'] <= $next30;
            if ($expiry === 'no_expiry') return $row['status'] === 'no_expiry';
            return true;
        })->values();

        return [
            'rows' => $rows,
            'kpis' => [
                'batches' => $rows->count(), 'expired' => $rows->where('status', 'expired')->count(),
                'expiring_soon' => $rows->where('status', 'expiring_soon')->count(),
                'expired_value' => (int) $rows->where('status', 'expired')->sum('stock_value'),
                'next7_value' => (int) $rows->where('status', 'expiring_soon')->sum('stock_value'),
            ],
            'details' => [],
        ];
    }

    public function stockValuation(Request $request): JsonResponse
    {
        $items = InventoryItem::with(['baseUnit', 'category'])
            ->orderBy('name')
            ->get();
        $stocks = Stock::whereIn('inventory_item_id', $items->pluck('id'))
            ->get()->groupBy('inventory_item_id');
        $tenantStockItemIds = Stock::withoutGlobalScopes()
            ->where('tenant_id', auth()->user()->tenant_id)
            ->whereIn('inventory_item_id', $items->pluck('id'))
            ->pluck('inventory_item_id')->unique()->flip();
        $rows = $items->map(function (InventoryItem $i) use ($stocks, $tenantStockItemIds) {
            $layers = $stocks->get($i->id, collect());
            $onHand = (float) $layers->sum(fn (Stock $stock) => (float) $stock->quantity_base);
            $value = (int) $layers->sum(fn (Stock $stock) => $stock->value());
            if (! $tenantStockItemIds->has($i->id)) {
                $onHand = (float) $i->on_hand_base;
                $value = (int) round($onHand * (float) $i->cost_per_base_unit);
            }
            return [
                'inventory_item_id' => $i->id,
                'item' => $i->name,
                'category' => $i->category?->name,
                'base_unit' => $i->baseUnit?->code,
                'on_hand_base' => $onHand,
                'cost_per_base_unit' => $onHand != 0.0 ? round($value / $onHand, 4) : (float) $i->cost_per_base_unit,
                'value' => $value,
            ];
        });

        return response()->json([
            'data' => $rows,
            'meta' => ['total_value' => (int) $rows->sum('value')],
        ]);
    }
}