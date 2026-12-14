<?php

namespace App\Http\Controllers\Api\V1\Reports;

use App\Services\BusinessDayService;
use App\Http\Controllers\Controller;
use App\Models\Customer;
use App\Models\Delivery;
use App\Models\Order;
use App\Models\Rider;
use App\Services\DeliveryService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Phase 9 reports: repeat-customer rate, delivery time by zone, rider
 * settlement, and COD outstanding.
 */
class DeliveryReportController extends Controller
{
    public function __construct(protected DeliveryService $deliveries)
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
     * What share of customers come back. Measured over customers who ordered at
     * all (orders_count > 0), since someone created at the till but never
     * served says nothing about retention.
     */
    public function repeatCustomers(Request $request): JsonResponse
    {
        $stats = Order::query()
            ->where('status', Order::STATUS_COMPLETED)
            ->whereNotNull('customer_id')
            ->selectRaw('customer_id, COUNT(*) as orders, SUM(total) as total_spend, MIN(completed_at) as first_order_at, MAX(completed_at) as last_order_at')
            ->groupBy('customer_id')
            ->get()->keyBy('customer_id');
        $customers = Customer::whereIn('id', $stats->keys())->get()->keyBy('id');
        $stats = $stats->filter(fn ($stat) => $customers->has($stat->customer_id));

        $repeat = $stats->filter(fn ($stat) => (int) $stat->orders > 1);
        $total = $stats->count();

        // A short leaderboard of the best regulars, which is what the manager
        // actually looks at after the headline number.
        $top = $stats->sortByDesc('total_spend')->take(20)->map(function ($stat) use ($customers) {
            $customer = $customers->get($stat->customer_id);
            return [
            'customer_id' => $customer->id,
            'name' => $customer->name ?: $customer->phone,
            'phone' => $customer->phone,
            'orders' => (int) $stat->orders,
            'total_spend' => (int) $stat->total_spend,
            'average_order' => (int) $stat->orders > 0
                ? (int) round((int) $stat->total_spend / (int) $stat->orders)
                : 0,
            'last_order_at' => BusinessDayService::localTime($stat->last_order_at),
        ];
        })->values();

        return response()->json([
            'data' => $top,
            'meta' => [
                'customers' => $total,
                'repeat_customers' => $repeat->count(),
                'repeat_rate_pct' => $total > 0 ? round($repeat->count() / $total * 100, 2) : null,
                'total_spend' => (int) $stats->sum('total_spend'),
            ],
        ]);
    }

    /**
     * How long deliveries actually take per zone, measured dispatch → delivered,
     * against the zone's promised ETA so lateness is visible rather than implied.
     */
    public function deliveryTimeByZone(Request $request): JsonResponse
    {
        [$from, $to] = $this->range($request);

        $rows = Delivery::with('zone')
            ->where('status', Delivery::STATUS_DELIVERED)
            ->whereNotNull('dispatched_at')
            ->whereNotNull('delivered_at')
            ->whereBetween('business_date', [$from, $to])
            ->get()
            ->groupBy('delivery_zone_id')
            ->map(function ($group) {
                $first = $group->first();
                $minutes = $group->map(fn (Delivery $d) => $d->minutesOnRoad())->filter()->values();
                $eta = (int) ($first->zone?->eta_minutes ?? 0);
                $late = $eta > 0 ? $minutes->filter(fn ($m) => $m > $eta)->count() : 0;

                return [
                    'zone_id' => $first->delivery_zone_id,
                    'zone' => $first->zone?->name ?? 'Unzoned',
                    'deliveries' => $group->count(),
                    'eta_minutes' => $eta,
                    'avg_minutes' => $minutes->isEmpty() ? null : (int) round($minutes->avg()),
                    'fastest' => $minutes->min(),
                    'slowest' => $minutes->max(),
                    'late' => $late,
                    'on_time_pct' => $minutes->count() > 0
                        ? round(($minutes->count() - $late) / $minutes->count() * 100, 2)
                        : null,
                ];
            })
            ->values()
            ->sortByDesc('deliveries')
            ->values();

        return response()->json([
            'data' => $rows,
            'meta' => ['from' => $from, 'to' => $to, 'deliveries' => (int) $rows->sum('deliveries')],
        ]);
    }

    /** Per rider: float held, runs out, cash collected and what is still due. */
    public function riderSettlement(Request $request): JsonResponse
    {
        [$from, $to] = $this->range($request);

        $rows = Rider::where(function ($query) {
                $query->whereHas('deliveries')->orWhereHas('employee');
            })
            ->orderBy('name')->get()->map(function (Rider $rider) use ($from, $to) {
            $inRange = Delivery::where('rider_id', $rider->id)
                ->whereBetween('business_date', [$from, $to])
                ->get();

            $delivered = $inRange->where('status', Delivery::STATUS_DELIVERED);

            return $this->deliveries->riderSummary($rider) + [
                'deliveries' => $inRange->count(),
                'delivered' => $delivered->count(),
                'failed' => $inRange->where('status', Delivery::STATUS_FAILED)->count(),
                'collected_in_range' => (int) $delivered->sum('collected_amount'),
                'settled_in_range' => (int) $delivered->whereNotNull('settled_at')->sum('collected_amount'),
            ];
        })->values();

        return response()->json([
            'data' => $rows,
            'meta' => [
                'from' => $from,
                'to' => $to,
                'cash_awaiting_settlement' => (int) $rows->sum('cash_collected'),
            ],
        ]);
    }

    /**
     * Cash on delivery still owed: runs that went out on COD and have not been
     * delivered-and-settled. This is the money at risk on the road.
     */
    public function codOutstanding(Request $request): JsonResponse
    {
        $rows = Delivery::with(['order', 'rider', 'zone'])
            ->where('cod_amount', '>', 0)
            ->whereNull('settled_at')
            ->whereNotIn('status', [Delivery::STATUS_FAILED])
            ->get()
            ->map(fn (Delivery $d) => [
                'delivery_id' => $d->id,
                'order_number' => (int) ($d->order?->order_number ?? 0),
                'rider' => $d->rider?->name ?? 'Unassigned',
                'zone' => $d->zone?->name,
                'status' => $d->status,
                'cod_amount' => (int) $d->cod_amount,
                'collected_amount' => (int) $d->collected_amount,
                'outstanding' => max(0, (int) $d->cod_amount - (int) $d->collected_amount),
                'business_date' => optional($d->business_date)->toDateString(),
            ])
            ->sortByDesc('outstanding')
            ->values();

        return response()->json([
            'data' => $rows,
            'meta' => [
                'runs' => $rows->count(),
                'cod_total' => (int) $rows->sum('cod_amount'),
                'outstanding' => (int) $rows->sum('outstanding'),
            ],
        ]);
    }
}