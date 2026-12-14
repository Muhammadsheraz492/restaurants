<?php

namespace App\Http\Controllers\Api\V1\Reports;

use App\Services\BusinessDayService;
use App\Http\Controllers\Controller;
use App\Models\KitchenTicket;
use App\Models\KitchenTicketItem;
use App\Models\Station;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Phase 5 kitchen performance reports. Prep time is measured from when a ticket
 * (or line) started being prepared — falling back to when it was fired — until
 * it was bumped, over a business-date range. Only bumped work is counted.
 */
class KitchenReportController extends Controller
{
    /** @return array{0: string, 1: string} inclusive [from, to] business dates */
    protected function range(Request $request): array
    {
        return [
            $request->query('from', BusinessDayService::today()),
            $request->query('to', BusinessDayService::today()),
        ];
    }

    /** SQL for elapsed prep seconds: bumped_at − COALESCE(prep_started_at, created_at). */
    protected function elapsed(string $table): string
    {
        return "TIMESTAMPDIFF(SECOND, COALESCE({$table}.prep_started_at, {$table}.created_at), {$table}.bumped_at)";
    }

    /**
     * Every ticket in the range, one row each — the kitchen's answer to Sale
     * history. The aggregates below tell you the kitchen was slow; this tells
     * you WHICH ticket was slow, which is the question actually asked when a
     * guest complains about a wait.
     *
     * Unlike the aggregates this includes tickets that were never bumped, so a
     * ticket still sitting on the board (or cancelled with the order) is
     * visible rather than silently absent — those are the interesting ones.
     */
    public function tickets(Request $request): JsonResponse
    {
        [$from, $to] = $this->range($request);
        $elapsed = $this->elapsed('kitchen_tickets');

        $query = KitchenTicket::query()
            ->with(['station', 'items'])
            ->whereBetween('business_date', [$from, $to])
            ->selectRaw("kitchen_tickets.*, CASE WHEN bumped_at IS NULL THEN NULL ELSE {$elapsed} END as prep_seconds")
            ->orderByDesc('created_at');

        if ($stationId = $request->query('station_id')) {
            $query->where('station_id', (int) $stationId);
        }

        if ($q = trim((string) $request->query('q', ''))) {
            $query->where(fn ($w) => $w
                ->where('order_number', 'like', "%{$q}%")
                ->orWhere('table_label', 'like', "%{$q}%"));
        }

        $tickets = $query->get();

        // Counts are for the whole range, not the filtered page, so the tabs
        // keep showing the true shape of the day while a filter is applied.
        $counts = ['all' => $tickets->count()];
        foreach ([KitchenTicket::STATUS_NEW, KitchenTicket::STATUS_PREPARING, KitchenTicket::STATUS_BUMPED, KitchenTicket::STATUS_CANCELLED] as $status) {
            $counts[$status] = $tickets->where('status', $status)->count();
        }

        $bumped = $tickets->whereNotNull('prep_seconds');

        return response()->json([
            'data' => $tickets->map(fn (KitchenTicket $t) => [
                'id' => $t->id,
                'order_id' => $t->order_id,
                'order_number' => $t->order_number,
                'order_type' => $t->order_type,
                'table_label' => $t->table_label,
                'station' => $t->station?->name ?? 'Unknown',
                'station_id' => $t->station_id,
                'round' => (int) $t->round,
                'items' => $t->items->count(),
                'quantity' => (int) $t->items->sum('quantity'),
                'status' => $t->status,
                'fired_at' => BusinessDayService::localTime($t->created_at),
                'started_at' => BusinessDayService::localTime($t->prep_started_at),
                'bumped_at' => BusinessDayService::localTime($t->bumped_at),
                'recalled' => $t->recalled_at !== null,
                'prep_seconds' => $t->prep_seconds === null ? null : (int) $t->prep_seconds,
            ])->values(),
            'meta' => [
                'counts' => $counts,
                'stations' => Station::orderBy('sort_order')->orderBy('id')
                    ->get()->map(fn (Station $s) => ['id' => $s->id, 'name' => $s->name]),
                'avg_seconds' => $bumped->count() ? (int) round($bumped->avg('prep_seconds')) : null,
                'max_seconds' => $bumped->count() ? (int) $bumped->max('prep_seconds') : null,
            ],
        ]);
    }

    public function prepTimeByStation(Request $request): JsonResponse
    {
        [$from, $to] = $this->range($request);
        $elapsed = $this->elapsed('kitchen_tickets');

        $rows = KitchenTicket::query()
            ->where('status', KitchenTicket::STATUS_BUMPED)
            ->whereNotNull('bumped_at')
            ->whereBetween('business_date', [$from, $to])
            ->selectRaw("station_id,
                COUNT(*) as tickets,
                ROUND(AVG({$elapsed})) as avg_seconds,
                MIN({$elapsed}) as min_seconds,
                MAX({$elapsed}) as max_seconds")
            ->groupBy('station_id')
            ->get();

        $names = Station::pluck('name', 'id');

        return response()->json([
            'data' => $rows->map(fn ($r) => [
                'station_id' => $r->station_id,
                'station' => $names[$r->station_id] ?? 'Unknown',
                'tickets' => (int) $r->tickets,
                'avg_seconds' => (int) $r->avg_seconds,
                'min_seconds' => (int) $r->min_seconds,
                'max_seconds' => (int) $r->max_seconds,
            ]),
        ]);
    }

    public function prepTimeByItem(Request $request): JsonResponse
    {
        [$from, $to] = $this->range($request);
        $elapsed = $this->elapsed('kitchen_ticket_items');

        $rows = KitchenTicketItem::query()
            ->whereNotNull('bumped_at')
            ->whereHas('ticket', fn ($q) => $q->whereBetween('business_date', [$from, $to]))
            // NB: `lines` is a reserved word in MySQL 8, so the count is aliased
            // as line_count here and renamed back to `lines` in the response.
            ->selectRaw("menu_item_id, name,
                COUNT(*) as line_count,
                SUM(quantity) as quantity,
                ROUND(AVG({$elapsed})) as avg_seconds,
                MAX({$elapsed}) as max_seconds")
            ->groupBy('menu_item_id', 'name')
            ->orderByDesc('avg_seconds')
            ->get();

        return response()->json([
            'data' => $rows->map(fn ($r) => [
                'menu_item_id' => $r->menu_item_id,
                'name' => $r->name,
                'lines' => (int) $r->line_count,
                'quantity' => (int) $r->quantity,
                'avg_seconds' => (int) $r->avg_seconds,
                'max_seconds' => (int) $r->max_seconds,
            ]),
        ]);
    }
}
