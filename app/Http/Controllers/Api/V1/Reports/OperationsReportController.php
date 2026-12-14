<?php

namespace App\Http\Controllers\Api\V1\Reports;

use App\Services\BusinessDayService;
use App\Http\Controllers\Controller;
use App\Models\Branch;
use App\Models\Delivery;
use App\Models\DeliveryZone;
use App\Models\DiningTable;
use App\Models\Floor;
use App\Models\KitchenTicket;
use App\Models\Order;
use App\Models\Rider;
use App\Models\Station;
use App\Models\TableSession;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Read-only operations dashboards. This controller deliberately lives beside
 * the existing report controllers: the old table, delivery and KDS reports
 * remain unchanged, while this page can combine their underlying models.
 */
class OperationsReportController extends Controller
{
    public function branches(Request $request): JsonResponse
    {
        return response()->json(['data' => $request->user()->accessibleBranches()->map->only(['id', 'name'])->values(),]);
    }

    public function tables(Request $request): JsonResponse
    {
        [$from, $to, $branchId] = $this->filters($request);

        // Orders are the source of truth for table sales. A visit can remain
        // open after its bill is completed, and older/manual orders may have a
        // dining_table_id without a table_session_id, so starting from closed
        // sessions silently loses real table orders.
        $orders = Order::with(['diningTable.floor', 'tableSession', 'waiter'])
            ->where('status', Order::STATUS_COMPLETED)
            ->whereNotNull('dining_table_id')
            ->whereNotNull('completed_at')
            ->whereBetween('completed_at', [$from.' 00:00:00', $to.' 23:59:59'])
            ->when($branchId, fn ($q) => $q->where('branch_id', $branchId))
            ->when($request->query('floor_id'), fn ($q, $id) => $q->whereHas('diningTable', fn ($table) => $table->where('floor_id', $id)))
            ->when($request->query('table_id'), fn ($q, $id) => $q->where('dining_table_id', $id))
            ->when($request->query('waiter_id'), fn ($q, $id) => $q->where('waiter_id', $id))
            ->when($request->query('order_type') && $request->query('order_type') !== 'all', fn ($q, $type) => $q->where('order_type', $type))
            ->get();

        // Sessions still provide covers and turn-time, independently of how
        // the order was attached to the visit.
        $sessions = TableSession::with(['diningTable.floor', 'waiter'])
            ->whereNull('merged_into_id')
            ->whereBetween('business_date', [$from, $to])
            ->when($branchId, fn ($q) => $q->where('branch_id', $branchId))
            ->when($request->query('floor_id'), fn ($q, $id) => $q->whereHas('diningTable', fn ($table) => $table->where('floor_id', $id)))
            ->when($request->query('table_id'), fn ($q, $id) => $q->where('dining_table_id', $id))
            ->when($request->query('waiter_id'), fn ($q, $id) => $q->where('waiter_id', $id))
            ->get();

        $duration = fn (TableSession $session) => $session->seated_at && $session->closed_at
            ? (int) round($session->seated_at->diffInSeconds($session->closed_at) / 60)
            : null;
        $net = fn (Order $order) => max(0, (int) $order->subtotal - (int) $order->discount_total);
        $sessionsByTable = $sessions->groupBy('dining_table_id');

        $tableRows = $orders->groupBy('dining_table_id')->map(function ($group) use ($sessionsByTable, $duration, $net) {
            $first = $group->first();
            $tableSessions = $sessionsByTable->get($first->dining_table_id, collect());
            $durations = $tableSessions->map($duration)->filter()->values();
            $sales = (int) $group->sum($net);

            return [
                'dining_table_id' => $first->dining_table_id,
                'table' => $first->diningTable?->number ?? $first->table_label ?? 'Unknown',
                'floor' => $first->diningTable?->floor?->name ?? 'Unassigned',
                'orders' => $group->count(),
                'guests' => (int) $tableSessions->sum('covers'),
                'net_sales' => $sales,
                'average_bill' => $group->count() ? (int) round($sales / $group->count()) : 0,
                'avg_minutes' => $durations->isEmpty() ? null : (int) round($durations->avg()),
            ];
        })->sortByDesc('net_sales')->values();

        $floorRows = $tableRows->groupBy('floor')->map(function ($group, $floor) {
            $orders = (int) $group->sum('orders');
            $sales = (int) $group->sum('net_sales');

            return [
                'floor' => $floor,
                'tables_used' => $group->count(),
                'orders' => $orders,
                'guests' => (int) $group->sum('guests'),
                'net_sales' => $sales,
                'average_bill' => $orders ? (int) round($sales / $orders) : 0,
            ];
        })->sortByDesc('net_sales')->values();

        $details = $orders->map(function (Order $order) use ($sessionsByTable, $duration, $net) {
            $session = $order->tableSession;
            $session = $session ?: $sessionsByTable->get($order->dining_table_id, collect())->first();

            return [
                'id' => $order->id,
                'date_time' => BusinessDayService::localTime($order->completed_at),
                'order_number' => $order->order_number,
                'table' => $order->diningTable?->number ?? $order->table_label ?? 'Unknown',
                'guests' => $session ? (int) $session->covers : 0,
                'opened_at' => BusinessDayService::localTime($session?->seated_at),
                'closed_at' => BusinessDayService::localTime($session?->closed_at),
                'duration_minutes' => $session ? $duration($session) : null,
                'amount' => $net($order),
                'staff' => $order->waiter?->name,
            ];
        })->sortByDesc('date_time')->values();

        $status = DiningTable::query()
            ->when($branchId, fn ($q) => $q->where('branch_id', $branchId))
            ->get(['id', 'floor_id', 'number', 'status'])
            ->groupBy('status')
            ->map->count();

        $durations = $sessions->where('status', TableSession::STATUS_CLOSED)->map($duration)->filter()->values();
        $sales = (int) $tableRows->sum('net_sales');
        $orderCount = (int) $orders->count();

        return response()->json(['data' => [
            'summary' => [
                'dine_in_sales' => $sales,
                'dine_in_orders' => $orderCount,
                'average_table_bill' => $orderCount ? (int) round($sales / $orderCount) : 0,
                'average_dining_minutes' => $durations->isEmpty() ? null : (int) round($durations->avg()),
                'tables_used' => $tableRows->count(),
                'guests_served' => (int) $tableRows->sum('guests'),
            ],
            'tables' => $tableRows,
            'floors' => $floorRows,
            'details' => $details,
            'status' => collect(DiningTable::statuses())->mapWithKeys(fn ($key) => [$key => (int) ($status[$key] ?? 0)]),
            'chart' => $floorRows->map(fn ($row) => ['label' => $row['floor'], 'orders' => $row['orders'], 'sales' => $row['net_sales']])->values(),
            'options' => [
                'floors' => Floor::query()->where('is_active', true)->when($branchId, fn ($q) => $q->where('branch_id', $branchId))->orderBy('sort_order')->orderBy('name')->get(['id', 'name']),
                'tables' => DiningTable::query()->where('is_active', true)->when($branchId, fn ($q) => $q->where('branch_id', $branchId))->orderBy('number')->get(['id', 'number']),
            ],
            'filters' => ['from' => $from, 'to' => $to, 'branch_id' => $branchId],
        ]]);
    }

    public function delivery(Request $request): JsonResponse
    {
        [$from, $to, $branchId] = $this->filters($request);

        $deliveries = Delivery::with(['order', 'rider', 'zone'])
            ->whereBetween('business_date', [$from, $to])
            ->when($branchId, fn ($q) => $q->where('branch_id', $branchId))
            ->when($request->query('rider_id'), fn ($q, $id) => $q->where('rider_id', $id))
            ->when($request->query('delivery_zone_id'), fn ($q, $id) => $q->where('delivery_zone_id', $id))
            ->when($request->query('status') && $request->query('status') !== 'all', fn ($q) => $q->where('status', $request->query('status')))
            ->when($request->query('order_type') && $request->query('order_type') !== 'all', fn ($q, $type) => $q->whereHas('order', fn ($order) => $order->where('order_type', $type)))
            ->get();

        // Match the delivery board's order amount: the finalized order total
        // is what the customer was actually charged and what the delivery
        // workflow settles. Do not rebuild it from subtotal/discount and lose
        // tax, rounding, or the delivery fee.
        $amount = fn (Delivery $delivery) => max(0, (int) ($delivery->order?->total ?? 0));
        $duration = fn (Delivery $delivery) => $delivery->minutesOnRoad();
        $completed = $deliveries->where('status', Delivery::STATUS_DELIVERED);
        $completedDurations = $completed->map($duration)->filter()->values();

        $orderRows = $deliveries->map(fn (Delivery $delivery) => [
            'id' => $delivery->id,
            'order_number' => $delivery->order?->order_number,
            'date_time' => BusinessDayService::localTime($delivery->created_at),
            'zone' => $delivery->zone?->name ?? 'Unzoned',
            'rider' => $delivery->rider?->name ?? 'Unassigned',
            'order_amount' => $amount($delivery),
            'delivery_charge' => (int) ($delivery->order?->delivery_fee ?? 0),
            'status' => $delivery->status,
            'assigned_at' => BusinessDayService::localTime($delivery->assigned_at),
            'dispatched_at' => BusinessDayService::localTime($delivery->dispatched_at),
            'delivered_at' => BusinessDayService::localTime($delivery->delivered_at),
            'duration_minutes' => $duration($delivery),
        ])->sortByDesc('date_time')->values();

        $riderRows = $deliveries->groupBy('rider_id')->map(function ($group) use ($amount, $duration) {
            $first = $group->first();
            $done = $group->where('status', Delivery::STATUS_DELIVERED);
            $durations = $done->map($duration)->filter()->values();
            $sales = (int) $done->sum($amount);

            return [
                'rider_id' => $first->rider_id,
                'rider' => $first->rider?->name ?? 'Unassigned',
                'assigned' => $group->count(),
                'completed' => $done->count(),
                'failed' => $group->where('status', Delivery::STATUS_FAILED)->count(),
                'average_minutes' => $durations->isEmpty() ? null : (int) round($durations->avg()),
                'delivery_sales' => $sales,
                'delivery_charges' => (int) $done->sum(fn ($d) => (int) ($d->order?->delivery_fee ?? 0)),
            ];
        })->sortByDesc('delivery_sales')->values();

        $zoneRows = $deliveries->groupBy('delivery_zone_id')->map(function ($group) use ($amount, $duration) {
            $first = $group->first();
            $done = $group->where('status', Delivery::STATUS_DELIVERED);
            $durations = $done->map($duration)->filter()->values();

            return [
                'zone_id' => $first->delivery_zone_id,
                'zone' => $first->zone?->name ?? 'Unzoned',
                'orders' => $group->count(),
                'completed' => $done->count(),
                'failed' => $group->where('status', Delivery::STATUS_FAILED)->count(),
                'net_sales' => (int) $done->sum($amount),
                'delivery_charges' => (int) $done->sum(fn ($d) => (int) ($d->order?->delivery_fee ?? 0)),
                'average_minutes' => $durations->isEmpty() ? null : (int) round($durations->avg()),
            ];
        })->sortByDesc('net_sales')->values();

        $daily = $deliveries->groupBy(fn ($delivery) => optional($delivery->business_date)->toDateString())->map(fn ($group, $day) => [
            'day' => $day,
            'orders' => $group->count(),
            'completed' => $group->where('status', Delivery::STATUS_DELIVERED)->count(),
            'sales' => (int) $group->where('status', Delivery::STATUS_DELIVERED)->sum($amount),
        ])->sortKeys()->values();

        return response()->json(['data' => [
            'summary' => [
                'delivery_sales' => (int) $completed->sum($amount),
                'delivery_orders' => $deliveries->count(),
                'completed_deliveries' => $completed->count(),
                'failed_deliveries' => $deliveries->where('status', Delivery::STATUS_FAILED)->count(),
                'average_delivery_minutes' => $completedDurations->isEmpty() ? null : (int) round($completedDurations->avg()),
                'active_riders' => $deliveries->whereNotNull('rider_id')->pluck('rider_id')->unique()->count(),
            ],
            'orders' => $orderRows,
            'riders' => $riderRows,
            'zones' => $zoneRows,
            'daily' => $daily,
            'options' => [
                'riders' => Rider::query()->where('is_active', true)
                    ->where(fn ($q) => $q->whereHas('deliveries')->orWhereHas('employee'))->orderBy('name')->get(['id', 'name']),
                'zones' => DeliveryZone::query()->where('is_active', true)
                    ->whereIn('id', $deliveries->pluck('delivery_zone_id')->filter()->unique())
                    ->orderBy('name')->get(['id', 'name']),
            ],
            'filters' => ['from' => $from, 'to' => $to, 'branch_id' => $branchId],
        ]]);
    }

    public function kitchen(Request $request): JsonResponse
    {
        [$from, $to, $branchId] = $this->filters($request);
        // A print-only dispatch still creates a ticket for the KOT printer, but
        // it must not appear in the kitchen-board report. The board destination
        // is recorded separately from the ticket lifecycle in display_on_board.
        $tickets = KitchenTicket::with(['station', 'items'])
            ->where('display_on_board', true)
            ->whereBetween('business_date', [$from, $to])
            ->when($branchId, fn ($q) => $q->where('branch_id', $branchId))
            ->when($request->query('station_id'), fn ($q, $id) => $q->where('station_id', $id))
            ->when($request->query('status') && $request->query('status') !== 'all', fn ($q) => $q->where('status', $request->query('status')))
            ->when($request->query('order_type') && $request->query('order_type') !== 'all', fn ($q, $type) => $q->where('order_type', $type))
            ->orderByDesc('created_at')
            ->get();

        $prepSeconds = function (KitchenTicket $ticket): ?int {
            if (! $ticket->bumped_at) return null;
            $start = $ticket->prep_started_at ?? $ticket->created_at;
            return $start ? (int) $start->diffInSeconds($ticket->bumped_at) : null;
        };
        $ticketRows = $tickets->map(fn (KitchenTicket $ticket) => [
            'id' => $ticket->id,
            'order_number' => $ticket->order_number,
            'ticket' => $ticket->order_number ? '#'.$ticket->order_number : '#'.$ticket->id,
            'received_at' => BusinessDayService::localTime($ticket->created_at),
            'started_at' => BusinessDayService::localTime($ticket->prep_started_at),
            'ready_at' => BusinessDayService::localTime($ticket->bumped_at),
            'prep_seconds' => $prepSeconds($ticket),
            'station' => $ticket->station?->name ?? 'Unknown',
            'station_id' => $ticket->station_id,
            'status' => $ticket->status,
            'items' => (int) $ticket->items->sum('quantity'),
        ])->values();

        $bumped = $tickets->filter(fn ($ticket) => $prepSeconds($ticket) !== null);
        $stationRows = $tickets->groupBy('station_id')->map(function ($group) use ($prepSeconds) {
            $first = $group->first();
            $durations = $group->map($prepSeconds)->filter()->values();

            return [
                'station_id' => $first->station_id,
                'station' => $first->station?->name ?? 'Unknown',
                'tickets' => $group->count(),
                'items' => (int) $group->sum(fn ($ticket) => $ticket->items->sum('quantity')),
                'completed' => $group->where('status', KitchenTicket::STATUS_BUMPED)->count(),
                'average_seconds' => $durations->isEmpty() ? null : (int) round($durations->avg()),
                'longest_seconds' => $durations->max(),
            ];
        })->sortByDesc('tickets')->values();

        $itemRows = $tickets->flatMap(fn ($ticket) => $ticket->items)->filter(fn ($item) => $item->prep_started_at && $item->bumped_at)
            ->groupBy(fn ($item) => $item->menu_item_id.'|'.$item->name)->map(function ($group) {
                $durations = $group->map(fn ($item) => (int) $item->prep_started_at->diffInSeconds($item->bumped_at));
                return [
                    'menu_item_id' => $group->first()->menu_item_id,
                    'menu_item' => $group->first()->name,
                    'quantity_prepared' => (int) $group->sum('quantity'),
                    'average_seconds' => (int) round($durations->avg()),
                    'fastest_seconds' => $durations->min(),
                    'longest_seconds' => $durations->max(),
                ];
            })->sortByDesc('average_seconds')->values();

        $hourly = $tickets->groupBy(fn ($ticket) => optional($ticket->created_at)->format('H:00'))->map(function ($group, $hour) use ($prepSeconds) {
            $durations = $group->map($prepSeconds)->filter()->values();
            return [
                'hour' => $hour,
                'tickets' => $group->count(),
                'items' => (int) $group->sum(fn ($ticket) => $ticket->items->sum('quantity')),
                'average_seconds' => $durations->isEmpty() ? null : (int) round($durations->avg()),
            ];
        })->sortKeys()->values();

        return response()->json(['data' => [
            'summary' => [
                'tickets' => $tickets->count(),
                'items_prepared' => (int) $tickets->sum(fn ($ticket) => $ticket->items->sum('quantity')),
                'average_prep_seconds' => $bumped->isEmpty() ? null : (int) round($bumped->map($prepSeconds)->avg()),
                'longest_prep_seconds' => $bumped->isEmpty() ? null : (int) $bumped->map($prepSeconds)->max(),
                'active_stations' => $tickets->pluck('station_id')->unique()->count(),
                'delayed_tickets' => null,
            ],
            'tickets' => $ticketRows,
            'stations' => $stationRows,
            'items' => $itemRows,
            'hourly' => $hourly,
            'options' => [
                'stations' => Station::query()->where('is_active', true)->when($branchId, fn ($q) => $q->where('branch_id', $branchId))->orderBy('sort_order')->orderBy('name')->get(['id', 'name']),
            ],
            'filters' => ['from' => $from, 'to' => $to, 'branch_id' => $branchId],
        ]]);
    }

    /** @return array{0:string,1:string,2:int|null} */
    protected function filters(Request $request): array
    {
        $data = $request->validate([
            'from' => ['sometimes', 'date'],
            'to' => ['sometimes', 'date'],
            'branch_id' => ['sometimes', 'nullable', 'integer'],
        ]);

        $branchId = $request->query('branch_id', $request->attributes->get('branch_id'));
        $branchId = $branchId !== null ? (int) $branchId : null;

        return [$data['from'] ?? BusinessDayService::today(), $data['to'] ?? BusinessDayService::today(), $branchId];
    }
}