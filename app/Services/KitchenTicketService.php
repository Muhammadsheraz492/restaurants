<?php

namespace App\Services;

use App\Events\KitchenTicketCreated;
use App\Events\KitchenTicketUpdated;
use App\Models\KitchenTicket;
use App\Models\KitchenTicketItem;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\Station;
use App\Models\User;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Owns the kitchen ticket lifecycle: firing an order to its stations, and the
 * start / bump / recall / cancel transitions. Every write broadcasts on the
 * station's private channel so open displays update live.
 *
 * Ticket lines are snapshots of the order's active items at fire time — the
 * order's own lines are rewritten on every cart edit, so the kitchen copy must
 * be independent (see KitchenTicketItem).
 */
class KitchenTicketService
{
    public function __construct(
        protected BusinessDayService $businessDays,
        protected PrintingService $printing,
    ) {}

    /**
     * Fire an order to the kitchen: snapshot its active lines into one ticket
     * per destination station, stamp confirmed_at, broadcast, and (if a station
     * has a printer) queue a KOT. Idempotent — if the order was already fired it
     * returns the existing non-cancelled tickets and changes nothing.
     *
     * Firing is best-effort with respect to setup: a tenant with no stations
     * simply produces no tickets (the sale is never blocked).
     *
     * @return Collection<int, KitchenTicket>
     */
    public function fire(Order $order, ?int $userId = null, bool $broadcast = true): Collection
    {
        $createdTickets = false;
        $tickets = DB::transaction(function () use ($order, $userId, $broadcast, &$createdTickets) {
            $order = Order::query()
                ->whereKey($order->getKey())
                ->lockForUpdate()
                ->firstOrFail();

        $pending = $order->items()
            ->where('is_voided', false)
            ->whereNull('fired_at')
            ->with(['modifiers', 'halves'])
                ->lockForUpdate()
            ->get();

            if ($pending->isEmpty()) {
            return $order->kitchenTickets()
                ->where('status', '!=', KitchenTicket::STATUS_CANCELLED)
                ->with(['items', 'station'])
                ->get();
        }

        // Rounds are per order: the first send is round 1, drinks added
        // later go out as round 2, and so on.
        $round = (int) $order->kitchenTickets()->max('round') + 1;
            $now = now();
            $claimed = OrderItem::query()
                ->where('order_id', $order->getKey())
                ->whereIn('id', $pending->pluck('id'))
                ->where('is_voided', false)
                ->whereNull('fired_at')
                ->update([
                    'fired_at' => $now,
                    'fired_round' => $round,
                    'updated_at' => $now,
                ]);

            if ($claimed !== $pending->count()) {
                throw new \RuntimeException('Kitchen lines changed while firing the order.');
            }

            $createdTickets = true;
            $businessDate = $this->businessDays
                ->businessDateFor($order->tenant_id, $order->branch_id)
                ->toDateString();

            $created = collect();
            foreach ($this->routeItems($order, $pending, $userId) as $stationId => $items) {
                $ticket = KitchenTicket::create([
                    'tenant_id' => $order->tenant_id,
                    'branch_id' => $order->branch_id,
                    'station_id' => $stationId,
                    'order_id' => $order->id,
                    'order_number' => $order->order_number,
                    'order_type' => $order->order_type,
                    'table_label' => $order->table_label,
                    'business_date' => $businessDate,
                    'round' => $round,
                    'status' => KitchenTicket::STATUS_NEW,
                    'display_on_board' => $broadcast,
                    'notes' => $order->notes,
                    'created_by' => $userId,
                ]);

                foreach ($items as $sort => $item) {
                    $ticket->items()->create([
                        'tenant_id' => $order->tenant_id,
                        'order_item_id' => $item->id,
                        'menu_item_id' => $item->menu_item_id,
                        'name' => $item->name,
                        'quantity' => (int) $item->quantity,
                        'modifiers' => $item->modifiers->map(fn($m) => [
                            'name' => $m->name,
                            'quantity' => (int) $m->quantity,
                        ])->values()->all(),
                        'halves' => $item->halves->map(fn($h) => ['name' => $h->name])->values()->all(),
                        'is_half_and_half' => (bool) $item->is_half_and_half,
                        'notes' => $item->notes,
                        'status' => KitchenTicketItem::STATUS_NEW,
                        'sort_order' => $sort,
                    ]);
                }

                $created->push($ticket->load(['items', 'station']));
            }

            // confirmed_at marks "this order has reached the kitchen at least
            // once"; it is set on the first round only.
            if (! $order->isConfirmed()) {
                $order->update(['confirmed_at' => $now]);
            }

            return $created;
        });

        // After commit: push newly-created tickets to the boards and printer.
        if ($createdTickets) {
            foreach ($tickets as $ticket) {
                if ($broadcast) {
                    $this->broadcast(new KitchenTicketCreated($ticket->tenant_id, $ticket->station_id, $this->present($ticket)));
                }
                $this->printKot($ticket);
            }
        }

        return $tickets;
    }

    /** Mark a ticket (and its not-yet-started lines) as being prepared. */
    public function start(KitchenTicket $ticket, ?int $userId = null): KitchenTicket
    {
        $now = now();
        $ticket->update([
            'status' => KitchenTicket::STATUS_PREPARING,
            'prep_started_at' => $ticket->prep_started_at ?? $now,
        ]);
        $ticket->items()->whereNull('prep_started_at')->where('status', '!=', KitchenTicketItem::STATUS_VOIDED)->update([
            'status' => KitchenTicketItem::STATUS_PREPARING,
            'prep_started_at' => $now,
        ]);

        return $this->pushUpdate($ticket);
    }

    /** Bump a completed ticket off the board. */
    public function bump(KitchenTicket $ticket, ?int $userId = null): KitchenTicket
    {
        $now = now();
        $ticket->update([
            'status' => KitchenTicket::STATUS_BUMPED,
            'bumped_at' => $now,
            'bumped_by' => $userId,
            'prep_started_at' => $ticket->prep_started_at ?? $now,
        ]);
        $ticket->items()->whereNull('bumped_at')
            ->where('status', '!=', KitchenTicketItem::STATUS_VOIDED)
            ->update([
                'status' => KitchenTicketItem::STATUS_BUMPED,
                'bumped_at' => $now,
            ]);

        return $this->pushUpdate($ticket);
    }

    /** Recall a bumped ticket back onto the board. */
    public function recall(KitchenTicket $ticket, ?int $userId = null): KitchenTicket
    {
        $now = now();
        $ticket->update([
            'status' => KitchenTicket::STATUS_PREPARING,
            'recalled_at' => $now,
            'bumped_at' => null,
        ]);
        $ticket->items()
            ->where('status', '!=', KitchenTicketItem::STATUS_VOIDED)
            ->update([
                'status' => KitchenTicketItem::STATUS_PREPARING,
                'recalled_at' => $now,
                'bumped_at' => null,
            ]);

        return $this->pushUpdate($ticket);
    }

    /**
     * The till voided a line that was already sent. Its ticket line is marked
     * voided and the station's board is told, so nobody cooks it; a ticket
     * with nothing left on it is cancelled outright. A ticket that was already
     * bumped is left alone — that food was made.
     */
    public function voidLine(OrderItem $item, ?int $userId = null): void
    {
        $lines = KitchenTicketItem::where('order_item_id', $item->getKey())
            ->where('status', '!=', KitchenTicketItem::STATUS_VOIDED)
            ->whereHas('ticket', fn ($q) => $q->whereNotIn('status', [KitchenTicket::STATUS_BUMPED, KitchenTicket::STATUS_CANCELLED]))
            ->get();

        foreach ($lines->groupBy('kitchen_ticket_id') as $ticketId => $ticketLines) {
            KitchenTicketItem::whereIn('id', $ticketLines->pluck('id'))
                ->update(['status' => KitchenTicketItem::STATUS_VOIDED]);

            $ticket = KitchenTicket::find($ticketId);

            if (! $ticket->items()->where('status', '!=', KitchenTicketItem::STATUS_VOIDED)->exists()) {
                $ticket->update(['status' => KitchenTicket::STATUS_CANCELLED]);
            }

            $this->pushUpdate($ticket);
        }
    }

    /**
     * Cancel every still-open ticket for an order (e.g. the order was voided).
     * Bumped tickets are left alone — that work already happened.
     */
    public function cancelForOrder(Order $order, ?int $userId = null): void
    {
        $tickets = $order->kitchenTickets()
            ->whereNotIn('status', [KitchenTicket::STATUS_BUMPED, KitchenTicket::STATUS_CANCELLED])
            ->with('items')
            ->get();

        foreach ($tickets as $ticket) {
            $ticket->update(['status' => KitchenTicket::STATUS_CANCELLED]);
            $this->pushUpdate($ticket);
        }
    }

    /**
     * Present a ticket for the API and for broadcasting. Timestamps are ISO-8601
     * so the board can compute ageing colours from created_at / prep_started_at.
     *
     * @return array<string, mixed>
     */
    public function present(KitchenTicket $ticket): array
    {
        $ticket->loadMissing('items');

        return [
            'id' => $ticket->id,
            'branch_id' => $ticket->branch_id,
            'station_id' => $ticket->station_id,
            'order_id' => $ticket->order_id,
            'order_number' => $ticket->order_number,
            'order_type' => $ticket->order_type,
            'table_label' => $ticket->table_label,
            'status' => $ticket->status,
            'round' => $ticket->round,
            'notes' => $ticket->notes,
            'created_at' => optional($ticket->created_at)->toIso8601String(),
            'prep_started_at' => optional($ticket->prep_started_at)->toIso8601String(),
            'bumped_at' => optional($ticket->bumped_at)->toIso8601String(),
            'recalled_at' => optional($ticket->recalled_at)->toIso8601String(),
            'items' => $ticket->items->map(fn(KitchenTicketItem $i) => [
                'id' => $i->id,
                'name' => $i->name,
                'quantity' => $i->quantity,
                'modifiers' => $i->modifiers ?? [],
                'halves' => $i->halves ?? [],
                'is_half_and_half' => $i->is_half_and_half,
                'notes' => $i->notes,
                'status' => $i->status,
            ])->values()->all(),
        ];
    }

    /**
     * Group an order's active lines by destination station.
     *
     * A line goes to exactly ONE station. Mapped to one, it goes there; mapped
     * to none, or to more than one, it goes to the tenant's default station.
     * Fanning one line out to several stations meant two screens showing the
     * same food and two cooks starting it.
     *
     * @return array<int, array<int, \App\Models\OrderItem>>
     */
    /**
     * Group the given lines by destination station. $items defaults to every
     * active line, but firing passes just the pending ones so a later round
     * never re-sends food that is already being cooked.
     */
    protected function routeItems(Order $order, $items = null, ?int $userId = null): array
    {
        $items = $items ?? $order->activeItems;
        $menuItemIds = $items->pluck('menu_item_id')->filter()->unique()->values()->all();
        // Orders created before branch context was introduced may be null. A
        // fired legacy order still belongs on the branch of the cashier who
        // sends it, rather than routing against every branch's stations.
        $branchId = $order->branch_id ?? $this->legacyOrderBranchId($userId);

        // menu_item_id => [station_id, ...]. The pivot is tenant-owned, so join
        // stations explicitly: a branch A order must never route to branch B.
        $map = [];
        if ($menuItemIds !== []) {
            DB::table('station_menu_item')
                ->join('stations', 'stations.id', '=', 'station_menu_item.station_id')
                ->where('station_menu_item.tenant_id', $order->tenant_id)
                ->where('stations.tenant_id', $order->tenant_id)
                ->where('stations.is_active', true)
                ->where(function ($query) use ($branchId) {
                    $query->whereNull('stations.branch_id')
                        ->orWhere('stations.branch_id', $branchId);
                })
                ->whereIn('station_menu_item.menu_item_id', $menuItemIds)
                ->get(['station_menu_item.menu_item_id', 'station_menu_item.station_id'])
                ->each(function ($row) use (&$map) {
                    $map[(int) $row->menu_item_id][] = (int) $row->station_id;
                });
        }

        $default = $this->defaultStation($order->tenant_id, $branchId);

        $grouped = [];
        foreach ($items as $item) {
            $stationIds = $map[(int) $item->menu_item_id] ?? [];

            if ($stationIds === []) {
                $stationIds = $default !== null ? [$default->id] : [];
            } elseif (count($stationIds) > 1) {
                $stationIds = [$default?->id ?? min($stationIds)];
            }

            foreach ($stationIds as $stationId) {
                $grouped[$stationId][] = $item;
            }
        }

        return $grouped;
    }

    /** The station unmapped items fall back to: the default flag, then order. */
    protected function defaultStation(int $tenantId, ?int $branchId): ?Station
    {
        return Station::withoutGlobalScopes()
            ->where('tenant_id', $tenantId)
            ->where('is_active', true)
            ->where(function ($q) use ($branchId) {
                $q->whereNull('branch_id');
                if ($branchId !== null) {
                    $q->orWhere('branch_id', $branchId);
                }
            })
            ->orderByDesc('is_default')
            ->orderBy('sort_order')
            ->orderBy('id')
            ->first();
    }

    protected function legacyOrderBranchId(?int $userId): ?int
    {
        if ($userId === null) {
            return auth()->user()?->current_branch_id ?? auth()->user()?->branch_id;
        }

        return User::withoutGlobalScopes()->whereKey($userId)->value('current_branch_id')
            ?? User::withoutGlobalScopes()->whereKey($userId)->value('branch_id');
    }

    /** Optionally queue a KOT if the ticket's station has a printer target. */
    protected function printKot(KitchenTicket $ticket): void
    {
        $ticket->loadMissing(['station', 'items']);
        if ($ticket->station && $ticket->station->printer_target) {
            $this->printing->queueKitchenTicket($ticket);
        }
    }

    /** Reload lines and broadcast the current state; returns the ticket. */
    protected function pushUpdate(KitchenTicket $ticket): KitchenTicket
    {
        $ticket->load('items');
        $this->broadcast(new KitchenTicketUpdated($ticket->tenant_id, $ticket->station_id, $this->present($ticket)));

        return $ticket;
    }

    /**
     * Tell the kitchen screens. This is a live nicety on top of a sale that
     * is already saved: if the queue or broadcast server is down (Redis or
     * Reverb not running), log it and carry on. It used to throw after the
     * payment had gone through, so the till showed "server error", kept the
     * paid order and then answered "This order is not open."
     */
    protected function broadcast(object $event): void
    {
        try {
            event($event);
        } catch (\Throwable $e) {
            report($e);
        }
    }
}
