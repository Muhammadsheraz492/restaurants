<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\DiningTable;
use App\Models\Expense;
use App\Models\InventoryItem;
use App\Models\Order;
use App\Models\PurchaseOrder;
use App\Models\RegisterSession;
use App\Services\BusinessDayService;
use App\Services\ImageStorageService;
use App\Services\RegisterSessionService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Today's numbers for the landing screen.
 *
 * Everything is scoped twice over: to the tenant (global scope) and to what the
 * signed-in user is allowed to see. A cashier without `pos.history-all.view`
 * gets their own takings rather than the restaurant's, and a section they have
 * no permission for is simply absent from the payload instead of being sent and
 * hidden in the UI.
 *
 * The trading day comes from BusinessDayService, so a sale rung at 01:00 in a
 * restaurant whose day starts at 06:00 still counts against yesterday.
 */
class DashboardController extends Controller
{
    public function __construct(
        protected BusinessDayService $businessDays,
        protected ImageStorageService $images,
        protected RegisterSessionService $sessions,
    ) {
    }

    public function index(Request $request): JsonResponse
    {
        $user = $request->user();
        $branchId = $request->attributes->get('branch_id');
        $branchId = $branchId !== null ? (int) $branchId : null;

        $dayStart = $this->businessDays->dayStartTimeFor($user->tenant_id, $branchId);
        $from = $this->businessDays
            ->businessDateFor($user->tenant_id, $branchId)
            ->setTimeFromTimeString($dayStart);
        $to = $from->addDay();

        $businessDate = $from->toDateString();
        $window = [$from->utc()->toDateTimeString(), $to->utc()->toDateTimeString()];

        // Seeing the whole restaurant's takings is a supervisor privilege; a
        // cashier sees the shift they are personally responsible for.
        $seesEveryone = $user->can('pos.history-all.view') || $user->can('reports.sales.view');
        // Sales figures only for someone who sells or oversees sales. For a
        // role like the storekeeper they could only ever read zero.
        $seesSales = $seesEveryone || $user->can('pos.register.sell') || $user->can('pos.history.view');
        $ifSales = fn (callable $section) => $seesSales ? $section() : null;
        $topItems = $ifSales(fn () => $this->topItems($user, $window, $seesEveryone));

        return response()->json([
            'data' => array_filter([
                'business_date' => $businessDate,
                'scope' => $seesEveryone ? 'restaurant' : 'own',
                'branch_id' => $branchId,
                'branch' => $request->attributes->get('branch')?->name
                    ?? ($branchId === null ? 'All branches' : null),
                'sales' => $ifSales(fn () => $this->sales($user, $window, $from, $seesEveryone)),
                'hourly' => $ifSales(fn () => $this->hourly($user, $from, $to, $seesEveryone, $branchId)),
                'daily' => $ifSales(fn () => $this->daily($user, $from, $seesEveryone, $branchId)),
                'mix' => $ifSales(fn () => $this->mix($user, $window, $seesEveryone)),
                'month' => $ifSales(fn () => $this->month($user, $from, $seesEveryone)),
                'top_items' => $topItems['items'] ?? null,
                'top_items_total_sold' => $topItems['total_sold'] ?? null,
                'drawer' => $this->drawer($user),
                'tables' => $this->tables($user),
                'attention' => $this->attention($user),
                'recent_orders' => $this->recentOrders($user, $window, $seesEveryone, $branchId),
            ], fn ($v) => $v !== null),
        ]);
    }

    /**
     * Today's takings, either the restaurant's or just this user's.
     *
     * @param  array{0: string, 1: string}  $window
     */
    protected function sales($user, array $window, \Carbon\CarbonInterface $from, bool $seesEveryone): array
    {
        $salesBase = fn () => Order::query()
            ->whereBetween('completed_at', $window)
            ->when(! $seesEveryone, fn ($q) => $q->where('cashier_id', $user->id));
        $activityBase = fn () => Order::query()
            ->whereBetween('created_at', $window)
            ->when(! $seesEveryone, fn ($q) => $q->where('cashier_id', $user->id));

        $completed = $salesBase()->where('status', Order::STATUS_COMPLETED);

        $orders = (clone $completed)->count();
        // "Net sales" is tax-exclusive everywhere in the reporting UI.
        $net = (int) (clone $completed)->sum('subtotal')
            - (int) (clone $completed)->sum('discount_total');

        // The month so far, to the end of today's trading day.
        $monthly = Order::query()
            ->where('status', Order::STATUS_COMPLETED)
            ->whereBetween('completed_at', [$from->startOfMonth()->utc()->toDateTimeString(), $window[1]])
            ->when(! $seesEveryone, fn ($q) => $q->where('cashier_id', $user->id));

        $monthNet = (int) (clone $monthly)->sum('subtotal')
            - (int) (clone $monthly)->sum('discount_total');

        return [
            'net' => $net,
            'orders' => $orders,
            'average' => $orders > 0 ? (int) round($net / $orders) : 0,
            'voided' => $activityBase()->where('status', Order::STATUS_VOIDED)->count(),
            'open' => $activityBase()->where('status', Order::STATUS_OPEN)->count(),
            'month_net' => $monthNet,
            'month_orders' => (clone $monthly)->count(),
        ];
    }

    /**
     * The trading day hour by hour, so the shape of the day is readable at a
     * glance: when the rush landed, whether it has passed, and how today is
     * tracking against the same hours yesterday.
     *
     * Every hour of the business day is emitted, including the empty ones — a
     * chart drawn only from hours that traded would silently close the gaps and
     * make a dead afternoon look busy.
     *
     * @return array<string, mixed>
     */
    protected function hourly($user, \Carbon\CarbonInterface $from, \Carbon\CarbonInterface $to, bool $seesEveryone, ?int $branchId = null): array
    {
        $take = function (\Carbon\CarbonInterface $start, \Carbon\CarbonInterface $end) use ($user, $seesEveryone, $branchId) {
            $orders = Order::query()
                ->where('status', Order::STATUS_COMPLETED)
                ->where('completed_at', '>=', $start->utc()->toDateTimeString())
                ->where('completed_at', '<', $end->utc()->toDateTimeString())
                ->when(! $seesEveryone, fn ($q) => $q->where('cashier_id', $user->id))
                ->get(['completed_at', 'subtotal', 'discount_total'])
                ->groupBy(fn (Order $order) => $this->businessDays
                    ->localize($order->completed_at, $user->tenant_id, $branchId)
                    ->format('G'));

            return $orders->map(fn ($hourOrders) => (object) [
                'orders' => $hourOrders->count(),
                'net' => $this->netSales($hourOrders),
            ]);
        };

        $today = $take($from, $to);
        $yesterday = $take($from->subDay(), $to->subDay());

        $points = [];
        // Walked as a cursor rather than 0..23: a business day that starts at
        // 6am runs to 6am, and its hours are not the clock's. Carbon here is
        // IMMUTABLE, so the cursor is reassigned — advancing it in place would
        // never move and the loop would never end.
        for ($cursor = $from; $cursor < $to; $cursor = $cursor->addHour()) {
            $hour = (int) $cursor->format('G');
            $points[] = [
                'hour' => $hour,
                'label' => $cursor->format('ga'),
                'net' => (int) ($today[$hour]->net ?? 0),
                'orders' => (int) ($today[$hour]->orders ?? 0),
                'previous_net' => (int) ($yesterday[$hour]->net ?? 0),
            ];
        }

        $net = array_sum(array_column($points, 'net'));
        $previous = array_sum(array_column($points, 'previous_net'));
        $peak = collect($points)->sortByDesc('net')->first();

        return [
            'points' => $points,
            'net' => $net,
            'previous_net' => $previous,
            // Null rather than 0% when there is nothing to compare against:
            // "up 100%" from a closed day is a lie the card would tell.
            'change_percent' => $previous > 0 ? round((($net - $previous) / $previous) * 100) : null,
            'peak_hour' => ($peak && $peak['net'] > 0) ? $peak['label'] : null,
            'peak_net' => ($peak && $peak['net'] > 0) ? $peak['net'] : 0,
        ];
    }

    /**
     * The last fourteen trading days, one point each, so the week's shape is
     * visible beside today's — the dashboard's "sales overview" line.
     *
     * Bucketed on the business day, not the calendar date: a 1am sale belongs
     * to the evening before. `from` is the start of today's business day, so
     * each earlier day is exactly one day back from it.
     *
     * @return array<string, mixed>
     */
    protected function daily($user, \Carbon\CarbonInterface $from, bool $seesEveryone, ?int $branchId = null): array
    {
        $days = 14;
        $start = $from->subDays($days - 1);
        $end = $from->addDay();

        $rows = Order::query()
            ->where('status', Order::STATUS_COMPLETED)
            ->where('completed_at', '>=', $start->utc()->toDateTimeString())
            ->where('completed_at', '<', $end->utc()->toDateTimeString())
            ->when(! $seesEveryone, fn ($q) => $q->where('cashier_id', $user->id))
            ->get(['completed_at', 'subtotal', 'discount_total'])
            ->groupBy(fn (Order $order) => $this->businessDays
                ->businessDateFor($user->tenant_id, $branchId, $order->completed_at)
                ->toDateString())
            ->map(fn ($dayOrders) => (object) [
                'orders' => $dayOrders->count(),
                'net' => $this->netSales($dayOrders),
            ]);

        $points = [];
        for ($cursor = $start; $cursor < $end; $cursor = $cursor->addDay()) {
            $key = $cursor->toDateString();
            $points[] = [
                'date' => $key,
                'label' => $cursor->format('D j'),
                'net' => (int) ($rows[$key]->net ?? 0),
                'orders' => (int) ($rows[$key]->orders ?? 0),
            ];
        }

        return [
            'points' => $points,
            'net' => array_sum(array_column($points, 'net')),
            'orders' => array_sum(array_column($points, 'orders')),
        ];
    }

    /** The shared tax-exclusive sales definition used by dashboard metrics. */
    protected function netSales($orders): int
    {
        return (int) $orders->sum(fn (Order $order) => (int) $order->subtotal - (int) $order->discount_total);
    }

    /**
     * Today's takings split by how the order came in — the doughnut beside
     * the line. Only channels that traded are returned.
     *
     * @param  array{0: string, 1: string}  $window
     * @return array<int, array{type: string, net: int, orders: int}>
     */
    protected function mix($user, array $window, bool $seesEveryone): array
    {
        return Order::query()
            ->where('status', Order::STATUS_COMPLETED)
            ->whereBetween('completed_at', $window)
            ->when(! $seesEveryone, fn ($q) => $q->where('cashier_id', $user->id))
            ->selectRaw('order_type, COUNT(*) as orders, SUM(subtotal - discount_total) as net')
            ->groupBy('order_type')
            ->orderByDesc('net')
            ->get()
            ->map(fn ($r) => [
                'type' => $r->order_type,
                'net' => (int) $r->net,
                'orders' => (int) $r->orders,
            ])
            ->all();
    }

    /**
     * Month to date: what came in against what went out. Expenses are a
     * supervisor's business, so the block is absent for anyone who cannot
     * see them — the card is meaningless with one half missing.
     *
     * @return array<string, int>|null
     */
    protected function month($user, \Carbon\CarbonInterface $from, bool $seesEveryone): ?array
    {
        if (! $seesEveryone || ! $user->can('accounting.expenses.view')) {
            return null;
        }

        $monthStart = $from->startOfMonth();
        $end = $from->addDay();

        $revenue = (int) Order::query()
            ->where('status', Order::STATUS_COMPLETED)
            ->whereBetween('completed_at', [$monthStart->utc()->toDateTimeString(), $end->utc()->toDateTimeString()])
            ->sum('subtotal')
            - (int) Order::query()
                ->where('status', Order::STATUS_COMPLETED)
                ->whereBetween('completed_at', [$monthStart->utc()->toDateTimeString(), $end->utc()->toDateTimeString()])
                ->sum('discount_total');

        // Unpaid (credit) expenses have not moved any money yet.
        $expenses = (int) Expense::query()
            ->where('payment_method', '!=', Expense::METHOD_CREDIT)
            ->whereBetween('business_date', [$monthStart->toDateString(), $from->toDateString()])
            ->sum('amount');

        return [
            'revenue' => $revenue,
            'expenses' => $expenses,
            'profit' => $revenue - $expenses,
        ];
    }

    /**
     * What actually sold today, best first.
     *
     * Counted on the LINES rather than the orders: "12 orders" says nothing
     * about whether the kitchen spent the day on burgers or on biryani, and
     * that is the question this half of the screen answers.
     *
     * @param  array{0: string, 1: string}  $window
     * @return array{items: array<int, array<string, mixed>>, total_sold: int}
     */
    protected function topItems($user, array $window, bool $seesEveryone): array
    {
        $rows = \App\Models\OrderItem::query()
            ->where('order_items.is_voided', false)
            ->whereHas('order', fn ($q) => $q
                ->where('status', Order::STATUS_COMPLETED)
                ->whereBetween('completed_at', $window)
                ->when(! $seesEveryone, fn ($w) => $w->where('cashier_id', $user->id)))
            ->with('menuItem:id,image')
            // Units sold and the orders they were in are different numbers —
            // the card shows both, so "4 sold" is never read as "4 orders".
            ->selectRaw('menu_item_id, name, SUM(quantity) as sold, COUNT(DISTINCT order_id) as orders, SUM(line_total) as revenue')
            ->groupBy('menu_item_id', 'name')
            ->orderByDesc('sold')
            ->orderBy('name')
            ->orderBy('menu_item_id')
            ->get();
        return [
            'items' => $rows->take(3)->map(fn ($row) => [
                'name' => $row->name,
                'sold' => (int) $row->sold,
                'orders' => (int) $row->orders,
                'revenue' => (int) $row->revenue,
                'image_url' => $this->images->url($row->menuItem?->image),
            ])->values()->all(),
            'total_sold' => (int) $rows->sum('sold'),
        ];
    }

    /** The caller's own drawer, so the landing screen can say what to do next. */
    protected function drawer($user): ?array
    {
        $session = $this->sessions->liveFor($user);

        if (! $session) {
            return ['status' => 'none'];
        }

        return [
            'status' => $session->status,
            'id' => $session->id,
            'opening_float' => (int) $session->opening_float,
            'opened_by' => $session->opener?->name,
        ];
    }


    protected function tables($user): ?array
    {
        if (! $user->can('tables.plan.view')) {
            return null;
        }

        $total = DiningTable::count();

        return [
            'total' => $total,
            'occupied' => DiningTable::where('status', '!=', DiningTable::STATUS_FREE)->count(),
        ];
    }

    /**
     * Things that want somebody's attention today. Each line appears only for a
     * user who could actually act on it.
     *
     * @return array<int, array{key: string, label: string, count: int, route: string}>
     */
    protected function attention($user): array
    {
        $items = [];

        if ($user->can('pos.supervision.close')) {
            $count = RegisterSession::where('status', RegisterSession::STATUS_AWAITING_CLOSE)->count();

            if ($count > 0) {
                $items[] = [
                    'key' => 'drawers',
                    'label' => 'drawer(s) counted and waiting for you to close',
                    'count' => $count,
                    'route' => 'pos.session',
                ];
            }
        }

        if ($user->can('inventory.stock.view')) {
            $count = InventoryItem::where('is_active', true)
                ->where('on_hand_base', '<=', 0)
                ->count();

            if ($count > 0) {
                $items[] = [
                    'key' => 'stock',
                    'label' => 'ingredient(s) out of stock',
                    'count' => $count,
                    'route' => 'inventory.stock',
                ];
            }
        }

        if ($user->can('purchasing.orders.view')) {
            $count = PurchaseOrder::where('status', 'draft')->count();

            if ($count > 0) {
                $items[] = [
                    'key' => 'purchase_orders',
                    'label' => 'purchase order(s) still in draft',
                    'count' => $count,
                    'route' => 'purchasing.orders',
                ];
            }
        }

        return $items;
    }

    /**
     * @param  array{0: string, 1: string}  $window
     * @return array<int, array<string, mixed>>|null
     */
    protected function recentOrders($user, array $window, bool $seesEveryone, ?int $branchId = null): ?array
    {
        if (! $user->can('pos.history.view')) {
            return null;
        }

        return Order::query()
            ->whereBetween('created_at', $window)
            ->when(! $seesEveryone, fn ($q) => $q->where('cashier_id', $user->id))
            ->with(['cashier:id,name', 'branch:id,name'])
            ->latest()
            // Enough to page through: the table below carries its own
            // pagination, so a short list would leave it with nothing to do.
            ->limit(5)
            ->get()
            ->map(fn (Order $o) => [
                'id' => $o->id,
                'order_number' => $o->order_number,
                'order_type' => $o->order_type,
                'status' => $o->status,
                'total' => (int) $o->total,
                'cashier' => $o->cashier?->name,
                'branch' => $o->branch?->name,
                'created_at' => $this->businessDays
                    ->localize($o->created_at, $o->tenant_id, $branchId)
                    ?->toDateTimeString(),
            ])
            ->all();
    }
}