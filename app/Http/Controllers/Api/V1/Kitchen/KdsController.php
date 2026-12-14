<?php

namespace App\Http\Controllers\Api\V1\Kitchen;

use App\Http\Controllers\Controller;
use App\Models\KitchenTicket;
use App\Models\Order;
use App\Models\Station;
use App\Services\BusinessDayService;
use App\Services\KitchenTicketService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * One-shot bootstrap for the Kitchen Display: the active stations, the ageing
 * colour thresholds, and today's open tickets. After loading this, the board
 * subscribes to each station's private channel for live updates.
 */
class KdsController extends Controller
{
    public function __construct(
        protected KitchenTicketService $kitchen,
        protected BusinessDayService $businessDays,
    ) {
    }

    public function board(Request $request): JsonResponse
    {
        $user = $request->user();
        $branchId = $request->attributes->get('branch_id');
        $date = $request->query('date')
            ?: $this->businessDays->businessDateFor($user->tenant_id, $branchId)->toDateString();

        $stations = Station::with('branch')->where('is_active', true)
            ->orderBy('sort_order')->orderBy('id')->get();

        $query = KitchenTicket::with('items')
            ->whereDate('business_date', $date)
            ->where('display_on_board', true) // <-- ADDED: Hides "Print only" tickets
            ->whereIn('status', [KitchenTicket::STATUS_NEW, KitchenTicket::STATUS_PREPARING])
            ->where(function ($query) {
                $query->whereNull('order_id')
                    ->orWhereHas('order', fn ($order) => $order->where('status', '!=', Order::STATUS_VOIDED));
            })
            ->orderBy('created_at');

        if ($station = $request->query('station_id')) {
            $query->where('station_id', (int) $station);
        }

        return response()->json([
            'data' => [
                'business_date' => $date,
                'tenant_id' => $user->tenant_id,
                'branch_id' => $branchId,
                'branch' => $request->attributes->get('branch')?->name
                    ?? ($branchId === null ? 'All branches' : null),
                'stations' => $stations->map(fn (Station $s) => [
                    'id' => $s->id,
                    'name' => $s->name,
                    'code' => $s->code,
                    'color' => $s->color,
                    'is_default' => $s->is_default,
                    'branch_id' => $s->branch_id,
                    'branch' => $s->branch?->name,
                ]),
                'tickets' => $query->get()->map(fn (KitchenTicket $t) => $this->kitchen->present($t)),
                'thresholds' => [
                    'warn_seconds' => (int) config('pos.kds.warn_seconds', 300),
                    'urgent_seconds' => (int) config('pos.kds.urgent_seconds', 600),
                ],
            ],
        ]);
    }
}
