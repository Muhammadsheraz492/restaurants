<?php

namespace App\Http\Controllers\Api\V1\Reports;

use App\Services\BusinessDayService;
use App\Http\Controllers\Controller;
use App\Models\Order;
use App\Models\TableSession;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Phase 7 reports: table turn time, sales by waiter, average cover value.
 * All three read closed visits over a business-date range, through
 * tenant-scoped models. Money is whole paisa on the wire.
 */
class TableReportController extends Controller
{
    /** @return array{0:string,1:string} inclusive [from, to] business dates */
    protected function range(Request $request): array
    {
        return [
            $request->query('from', BusinessDayService::today()),
            $request->query('to', BusinessDayService::today()),
        ];
    }

    /**
     * How long guests occupy each table: seated_at → closed_at across closed
     * visits. Merged-away sessions are excluded — their guests did not leave,
     * they moved onto another bill, so counting them would understate turn time.
     */
    public function turnTime(Request $request): JsonResponse
    {
        [$from, $to] = $this->range($request);

        $sessions = TableSession::with('diningTable')
            ->where('status', TableSession::STATUS_CLOSED)
            ->whereNull('merged_into_id')
            ->whereNotNull('closed_at')
            ->whereBetween('business_date', [$from, $to])
            ->get();

        $rows = $sessions
            ->groupBy('dining_table_id')
            ->map(function ($group) {
                $first = $group->first();
                $minutes = $group->map(fn (TableSession $s) => $s->turnMinutes())->filter()->values();

                return [
                    'dining_table_id' => $first->dining_table_id,
                    'table' => $first->diningTable?->number,
                    'turns' => $group->count(),
                    'covers' => (int) $group->sum('covers'),
                    'avg_minutes' => $minutes->isEmpty() ? null : (int) round($minutes->avg()),
                    'min_minutes' => $minutes->min(),
                    'max_minutes' => $minutes->max(),
                ];
            })
            ->values()
            ->sortByDesc('turns')
            ->values();

        return response()->json([
            'data' => $rows,
            'meta' => [
                'from' => $from,
                'to' => $to,
                'sessions' => $sessions->count(),
                'avg_minutes' => $sessions->isEmpty()
                    ? null
                    : (int) round($sessions->map(fn ($s) => $s->turnMinutes())->filter()->avg() ?: 0),
            ],
        ]);
    }

    /** Completed sales grouped by the waiter who looked after the table. */
    public function salesByWaiter(Request $request): JsonResponse
    {
        [$from, $to] = $this->range($request);

        $rows = Order::with('waiter')
            ->where('status', Order::STATUS_COMPLETED)
            ->whereNotNull('waiter_id')
            ->whereBetween('completed_at', [$from.' 00:00:00', $to.' 23:59:59'])
            ->get()
            ->groupBy('waiter_id')
            ->map(function ($orders) {
                $first = $orders->first();
                $total = (int) $orders->sum('total');

                return [
                    'waiter_id' => $first->waiter_id,
                    'waiter' => $first->waiter?->name ?? 'Unknown',
                    'orders' => $orders->count(),
                    'total' => $total,
                    'discount' => (int) $orders->sum('discount_total'),
                    'average_order' => $orders->count() ? (int) round($total / $orders->count()) : 0,
                ];
            })
            ->values()
            ->sortByDesc('total')
            ->values();

        return response()->json([
            'data' => $rows,
            'meta' => ['from' => $from, 'to' => $to, 'total' => (int) $rows->sum('total')],
        ]);
    }

    /**
     * Average spend per cover (per person seated), which is the number that
     * tells you whether the room is being upsold — not just how busy it is.
     */
    public function averageCoverValue(Request $request): JsonResponse
    {
        [$from, $to] = $this->range($request);

        $sessions = TableSession::with(['orders', 'diningTable'])
            ->whereNull('merged_into_id')
            ->whereBetween('business_date', [$from, $to])
            ->get();

        $rows = $sessions
            ->groupBy(fn (TableSession $s) => optional($s->business_date)->toDateString())
            ->map(function ($group, $day) {
                $covers = (int) $group->sum('covers');
                $sales = (int) $group->sum(
                    fn (TableSession $s) => $s->orders->where('status', Order::STATUS_COMPLETED)->sum('total')
                );

                return [
                    'day' => $day,
                    'sessions' => $group->count(),
                    'covers' => $covers,
                    'sales' => $sales,
                    'average_cover_value' => $covers > 0 ? (int) round($sales / $covers) : 0,
                ];
            })
            ->values()
            ->sortBy('day')
            ->values();

        $totalCovers = (int) $rows->sum('covers');
        $totalSales = (int) $rows->sum('sales');

        return response()->json([
            'data' => $rows,
            'meta' => [
                'from' => $from,
                'to' => $to,
                'covers' => $totalCovers,
                'sales' => $totalSales,
                'average_cover_value' => $totalCovers > 0 ? (int) round($totalSales / $totalCovers) : 0,
            ],
        ]);
    }
}
