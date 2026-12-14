<?php

namespace App\Http\Controllers\Api\V1\Reports;

use App\Services\BusinessDayService;
use App\Http\Controllers\Controller;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\PriceRule;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Phase 8 reports: promotion uptake & margin, and discount split by source.
 * Both read completed sales over a date range through tenant-scoped models.
 */
class PricingReportController extends Controller
{
    /** @return array{0:string,1:string} inclusive [from, to] datetimes */
    protected function range(Request $request): array
    {
        $from = $request->query('from', now()->startOfMonth()->toDateString());
        $to = $request->query('to', BusinessDayService::today());

        return [$from.' 00:00:00', $to.' 23:59:59'];
    }

    /** Order ids completed in the range — the spine both reports hang off. */
    protected function completedOrderIds(string $from, string $to, ?string $orderType = null)
    {
        return Order::where('status', Order::STATUS_COMPLETED)
            ->whereBetween('completed_at', [$from, $to])
            ->when($orderType && $orderType !== 'all', fn ($q) => $q->where('order_type', $orderType))
            ->pluck('id');
    }

    /**
     * Promotion uptake and margin: for each rule, how often it was used, what
     * it gave away, and what margin survived. Margin is measured against the
     * SOLD price (line_total − cost), which is the money actually earned; the
     * giveaway is measured against what the line would have fetched at menu
     * price, so a deal's true cost is visible.
     */
    public function promotionUptake(Request $request): JsonResponse
    {
        [$from, $to] = $this->range($request);
        $orderIds = $this->completedOrderIds($from, $to, $request->query('order_type'));

        $lines = OrderItem::whereIn('order_id', $orderIds)
            ->where('is_voided', false)
            ->whereNotNull('price_rule_id')
            ->with('priceRule')
            ->get();

        $orderRuleOrders = Order::whereIn('id', $orderIds)
            ->whereNotNull('price_rule_id')
            ->with([
                'priceRule',
                'items' => fn ($query) => $query->where('is_voided', false),
            ])
            ->get();

        $totalLines = OrderItem::whereIn('order_id', $orderIds)->where('is_voided', false)->count();

        $lineRows = $lines->groupBy('price_rule_id')->map(function ($group) {
            $first = $group->first();
            $revenue = (int) $group->sum('line_total');
            $cost = (int) $group->sum(fn (OrderItem $i) => $i->costOfSale());
            $margin = $revenue - $cost;

            return [
                'price_rule_id' => $first->price_rule_id,
                'rule' => $first->priceRule?->name ?? 'Removed rule',
                'discount_type' => $first->priceRule?->discount_type,
                'orders' => $group->pluck('order_id')->unique()->count(),
                'lines' => $group->count(),
                'quantity' => (int) $group->sum('quantity'),
                // What the deal cost: menu price minus what was charged.
                'giveaway' => (int) $group->sum(fn (OrderItem $i) => $i->giveaway()),
                'revenue' => $revenue,
                'cost' => $cost,
                'margin' => $margin,
                'margin_pct' => $revenue > 0 ? round($margin / $revenue * 100, 2) : null,
            ];
        })->values();

        $orderRows = $orderRuleOrders->groupBy('price_rule_id')->map(function ($group) {
            $first = $group->first();
            $items = $group->flatMap(fn (Order $order) => $order->items);
            $revenue = (int) $group->sum(fn (Order $order) => max(0, (int) $order->subtotal - (int) $order->discount_total));
            $cost = (int) $items->sum(fn (OrderItem $item) => $item->costOfSale());
            $margin = $revenue - $cost;

            return [
                'price_rule_id' => $first->price_rule_id,
                'rule' => $first->priceRule?->name ?? 'Removed rule',
                'discount_type' => $first->priceRule?->discount_type,
                'orders' => $group->count(),
                'lines' => $items->count(),
                'quantity' => (int) $items->sum('quantity'),
                // An order rule writes one discount for the whole bill.
                'giveaway' => (int) $group->sum('discount_total'),
                'revenue' => $revenue,
                'cost' => $cost,
                'margin' => $margin,
                'margin_pct' => $revenue > 0 ? round($margin / $revenue * 100, 2) : null,
            ];
        })->values();

        $rows = $lineRows->concat($orderRows)->sortByDesc('revenue')->values();
        $promotedLines = $lines->count() + $orderRuleOrders->sum(fn (Order $order) => $order->items->count());
        $promotedOrders = $lines->pluck('order_id')
            ->concat($orderRuleOrders->pluck('id'))
            ->unique()
            ->count();

        return response()->json([
            'data' => $rows,
            'meta' => [
                'from' => substr($from, 0, 10),
                'to' => substr($to, 0, 10),
                'promoted_lines' => $promotedLines,
                'total_lines' => $totalLines,
                // What share of everything sold went out on a deal.
                'uptake_pct' => $totalLines > 0 ? round($promotedLines / $totalLines * 100, 2) : null,
                'revenue' => (int) $rows->sum('revenue'),
                'margin' => (int) $rows->sum('margin'),
                'giveaway' => (int) $rows->sum('giveaway'),
                'orders' => $promotedOrders,
            ],
        ]);
    }

    /**
     * Where discounts came from: an automatic rule, a manual override at the
     * till, or loyalty (Phase 9). Line-level discounts are grouped by their
     * recorded source; order-level manual discounts are reported alongside,
     * since those never belong to a line.
     */
    public function discountsBySource(Request $request): JsonResponse
    {
        [$from, $to] = $this->range($request);
        $orderIds = $this->completedOrderIds($from, $to, $request->query('order_type'));

        // Older sales can have a price_rule_id but no discount_source because
        // that field was added after the sale was stored. Derive the source
        // from the rule/discount fields so those lines still report correctly.
        $lines = OrderItem::whereIn('order_id', $orderIds)
            ->where('is_voided', false)
            ->where(function ($query) {
                $query->whereNotNull('discount_source')
                    ->orWhereNotNull('price_rule_id')
                    ->orWhere('line_discount', '>', 0);
            })
            ->get();

        $rows = $lines->groupBy(fn (OrderItem $line) => $line->discount_source
            ?: ($line->price_rule_id ? 'rule' : 'manual'))
            ->map(function ($group, $source) {
                // A rule discount is the gap between the menu price snapshotted
                // on the line and what was actually charged; a manual discount
                // is the explicit line_discount. Summing line_discount alone
                // reported every automatic deal as having given away nothing.
                $given = (int) $group->sum(fn (OrderItem $i) => $i->giveaway());

                return [
                    'source' => $source,
                    'lines' => $group->count(),
                    'quantity' => (int) $group->sum('quantity'),
                    'discount' => $given,
                    'revenue' => (int) $group->sum('line_total'),
                ];
            })->values();

        $orderLevelOrders = Order::whereIn('id', $orderIds)
            ->where('discount_total', '>', 0)
            ->with(['items' => fn ($query) => $query->where('is_voided', false)])
            ->get();
        $lineDiscounts = (int) $rows->sum('discount');
        $orderLevel = (int) $orderLevelOrders->sum('discount_total');

        if ($orderLevel > 0) {
            $orderLevelItems = $orderLevelOrders->flatMap(fn (Order $order) => $order->items);
            $rows->push([
                'source' => 'order_level',
                'lines' => $orderLevelItems->count(),
                'quantity' => (int) $orderLevelItems->sum('quantity'),
                'discount' => $orderLevel,
                'revenue' => (int) $orderLevelOrders->sum(fn (Order $order) => max(0, (int) $order->subtotal - (int) $order->discount_total)),
            ]);
        }

        return response()->json([
            'data' => $rows,
            'meta' => [
                'from' => substr($from, 0, 10),
                'to' => substr($to, 0, 10),
                'line_discounts' => $lineDiscounts,
                'order_discounts' => $orderLevel,
                'total_discount' => $lineDiscounts + $orderLevel,
            ],
        ]);
    }
}
