<?php

namespace App\Http\Controllers\Api\V1\Kitchen;

use App\Http\Controllers\Controller;
use App\Models\KitchenTicket;
use App\Services\BusinessDayService;
use App\Services\KitchenTicketService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * The kitchen ticket feed and its bump-bar actions. Reads are used to seed a
 * board and to recover after a dropped websocket; the start/bump/recall writes
 * each broadcast the new state to every connected display.
 */
class KitchenTicketController extends Controller
{
    public function __construct(
        protected KitchenTicketService $kitchen,
        protected BusinessDayService $businessDays,
    ) {
    }

    /**
     * Open tickets for a station (or all stations) on a business date. Defaults
     * to the current business date and the still-cooking statuses.
     */
    public function index(Request $request): JsonResponse
    {
        $user = $request->user();
        $branchId = $request->attributes->get('branch_id');
        $date = $request->query('date')
            ?: $this->businessDays->businessDateFor($user->tenant_id, $branchId)->toDateString();

        $query = KitchenTicket::with('items')
            ->whereDate('business_date', $date)
            ->where('display_on_board', true) // <-- ADDED: Hides "Print only" tickets
            ->orderBy('created_at');

        if ($station = $request->query('station_id')) {
            $query->where('station_id', (int) $station);
        }

        $status = $request->query('status', 'open');
        if ($status === 'open') {
            $query->whereIn('status', [KitchenTicket::STATUS_NEW, KitchenTicket::STATUS_PREPARING]);
        } elseif ($status !== 'all') {
            $query->where('status', $status);
        }

        return response()->json([
            'data' => $query->get()->map(fn (KitchenTicket $t) => $this->kitchen->present($t)),
        ]);
    }

    public function start(Request $request, KitchenTicket $ticket): JsonResponse
    {
        return response()->json(['data' => $this->kitchen->present($this->kitchen->start($ticket, $request->user()->id))]);
    }

    public function bump(Request $request, KitchenTicket $ticket): JsonResponse
    {
        return response()->json(['data' => $this->kitchen->present($this->kitchen->bump($ticket, $request->user()->id))]);
    }

    public function recall(Request $request, KitchenTicket $ticket): JsonResponse
    {
        return response()->json(['data' => $this->kitchen->present($this->kitchen->recall($ticket, $request->user()->id))]);
    }
}