<?php

namespace App\Http\Controllers\Api\V1\Delivery;

use App\Http\Controllers\Concerns\PagedIndex;
use App\Http\Controllers\Controller;
use App\Models\Approval;
use App\Models\Delivery;
use App\Models\DeliveryZone;
use App\Models\CustomerAddress;
use App\Models\Employee;
use App\Models\Order;
use App\Models\Rider;
use App\Services\BusinessDayService;
use App\Services\CustomerLedgerService;
use App\Services\DeliveryService;
use App\Services\ApprovalService;
use App\Services\KitchenTicketService;
use App\Services\LedgerService;
use App\Services\OrderService;
use App\Services\RegisterSessionService;
use App\Services\SaleVoidService;
use App\Services\StockMovementService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use RuntimeException;

/**
 * Delivery runs, riders and zones (req Phase 9). Settling a rider's cash posts
 * a `cash_in` movement into the cashier's OPEN register session, so the drawer
 * reconciles against money that arrived through the door.
 */
class DeliveryController extends Controller
{
    use PagedIndex;

    public function __construct(
        protected DeliveryService $deliveries,
        protected BusinessDayService $businessDays,
        protected RegisterSessionService $sessions,
        protected ApprovalService $approvals,
        protected CustomerLedgerService $customerLedger,
        protected LedgerService $ledger,
        protected OrderService $orders,
        protected KitchenTicketService $kitchen,
        protected StockMovementService $stock,
        protected SaleVoidService $saleVoids,
    ) {
    }

    /* ---- Zones ---------------------------------------------------------- */

    public function zones(Request $request): JsonResponse
    {
        $query = DeliveryZone::with('branch')->orderBy('sort_order')->orderBy('name');

        if ($request->boolean('active_only')) {
            $query->where('is_active', true);
        }

        return response()->json([
            'data' => $query->get()->map(fn (DeliveryZone $z) => [
                'id' => $z->id,
                'branch_id' => $z->branch_id,
                'branch' => $z->branch?->name,
                'name' => $z->name,
                'code' => $z->code,
                'delivery_fee' => (int) $z->delivery_fee,
                'min_order' => (int) $z->min_order,
                'eta_minutes' => (int) $z->eta_minutes,
                'is_active' => (bool) $z->is_active,
            ]),
        ]);
    }

    public function storeZone(Request $request): JsonResponse
    {
        $data = $this->zoneRules($request);
        $data['branch_id'] = $this->activeBranchId($request);
        // Zone codes are identifiers, not another thing the dispatcher should
        // have to invent. A readable code also makes the list easy to scan.
        $data['code'] = $this->uniqueZoneCode($data['code'] ?? null, $data['name'], null, $data['branch_id']);
        $zone = DeliveryZone::create($data);

        return response()->json(['data' => ['id' => $zone->id, 'name' => $zone->name]], 201);
    }

    public function updateZone(Request $request, DeliveryZone $zone): JsonResponse
    {
        $data = $this->zoneRules($request, $zone);

        DB::transaction(function () use ($zone, $data): void {
            $zone->update($data);

            // A zone fee is part of every open delivery bill using that zone.
            // Recalculate those orders and refresh the delivery snapshot so
            // the board does not continue showing the old amount.
            Order::query()
                ->where('order_type', Order::TYPE_DELIVERY)
                ->where('status', Order::STATUS_OPEN)
                ->where('delivery_zone_id', $zone->id)
                ->with('delivery')
                ->get()
                ->each(function (Order $order): void {
                    $order = $this->orders->recalculate($order);

                    if ($delivery = $order->delivery) {
                        $this->deliveries->syncCodAmount($delivery, $order);
                    }
                });
        });

        return response()->json(['data' => ['id' => $zone->id, 'name' => $zone->name]]);
    }

    /**
     * Remove a zone created by mistake. One that an order, a delivery run or
     * a customer address already uses keeps its history and can only be
     * deactivated.
     */
    public function destroyZone(DeliveryZone $zone): JsonResponse
    {
        $used = Order::where('delivery_zone_id', $zone->id)->exists()
            || Delivery::where('delivery_zone_id', $zone->id)->exists()
            || CustomerAddress::where('delivery_zone_id', $zone->id)->exists();

        abort_if($used, 422, "{$zone->name} is already used by orders or customer addresses, so it can't be deleted. Deactivate it instead.");

        $zone->delete();

        return response()->json(['message' => 'Zone deleted.']);
    }

    protected function zoneRules(Request $request, ?DeliveryZone $zone = null): array
    {
        // Zones are picked by name at the till and on customer addresses, so
        // two with one name (any letter case) could not be told apart.
        $branchId = $zone?->branch_id ?? $this->activeBranchId($request);
        $uniqueName = Rule::unique('delivery_zones', 'name')
            ->where('tenant_id', $request->user()->tenant_id)
            ->where('branch_id', $branchId)
            ->ignore($zone?->id);

        return $request->validate([
            'name' => ['required', 'string', 'max:255', $uniqueName],
            'code' => ['nullable', 'string', 'max:50'],
            // Rs 100,000 at most: a typo of extra zeros must not reach a bill.
            'delivery_fee' => ['nullable', 'integer', 'min:0', 'max:10000000'],
            'min_order' => ['nullable', 'integer', 'min:0'],
            'eta_minutes' => ['nullable', 'integer', 'min:1', 'max:600'],
            'is_active' => ['boolean'],
            'sort_order' => ['nullable', 'integer', 'min:0', 'max:99999'],
        ], [
            'name.unique' => 'A zone with this name already exists.',
            'delivery_fee.max' => 'The delivery fee cannot be more than Rs 100,000.',
        ]);
    }

    protected function uniqueZoneCode(?string $requested, string $name, ?int $exceptId = null, ?int $branchId = null): string
    {
        $base = Str::upper(Str::substr(Str::slug($requested ?: $name, ''), 0, 12)) ?: 'ZONE';
        $code = $base;
        $suffix = 2;

        while (DeliveryZone::where('code', $code)
            ->when($branchId !== null, fn ($q) => $q->where('branch_id', $branchId))
            ->when($exceptId, fn ($q) => $q->whereKeyNot($exceptId))
            ->exists()) {
            $code = Str::substr($base, 0, 12 - strlen((string) $suffix)).'-'.$suffix++;
        }

        return $code;
    }

    /* ---- Riders --------------------------------------------------------- */

    public function riderEmployees(Request $request): JsonResponse
    {
        $employees = Employee::query()
            ->where('is_active', true)
            ->orderBy('first_name')
            ->orderBy('last_name')
            ->get(['id', 'first_name', 'last_name', 'mobile', 'position', 'branch_id']);

        return response()->json([
            'data' => $employees->map(fn (Employee $employee) => [
                'id' => $employee->id,
                'name' => $employee->name,
                'mobile' => $employee->mobile,
                'position' => $employee->position,
                'branch_id' => $employee->branch_id,
            ]),
        ]);
    }

    public function riders(Request $request): JsonResponse
    {
        $riders = Rider::with([
            'branch:id,name',
            'employee:id,first_name,last_name,mobile,position,branch_id,is_active',
        ])
            ->when($request->boolean('active_only'), fn ($q) => $q
                ->where('is_active', true)
                ->where(function ($employeeQuery) {
                    $employeeQuery
                        ->whereNull('employee_id')
                        ->orWhereHas('employee', fn ($employee) => $employee->where('is_active', true));
                }))
            ->orderBy('name')
            ->get();

        return response()->json([
            'data' => $riders->map(fn (Rider $r) => $this->deliveries->riderSummary($r) + [
                'branch_id' => $r->branch_id,
                'branch' => $r->branch?->name,
                'phone' => $r->phone,
                'vehicle' => Rider::normalizeVehicle($r->vehicle),
                'vehicle_label' => Rider::vehicleOptions()[Rider::normalizeVehicle($r->vehicle)] ?? 'Other',
                'employee_id' => $r->employee_id,
                'employee' => $r->employee?->only(['id', 'name', 'mobile', 'position', 'branch_id', 'is_active']),
                'is_active' => (bool) $r->is_active && ($r->employee?->is_active ?? true),
            ]),
        ]);
    }

    /**
     * One rider: who they are, what they are carrying, and every run they have
     * done with the order behind it.
     *
     * The cards read the whole date window, never the status slice, so picking
     * "Failed" from the filter tells you how many failed OUT OF the same runs
     * the cards counted rather than turning every other card into a zero.
     */
    public function rider(Request $request, Rider $rider): JsonResponse
    {
        $data = $request->validate([
            'from' => ['nullable', 'date'],
            'to' => ['nullable', 'date'],
            'status' => ['nullable', Rule::in(Delivery::statuses())],
        ]);

        $rider->loadMissing(['employee', 'branch']);

        $window = Delivery::with(['order', 'zone', 'address'])
            ->where('rider_id', $rider->id)
            ->when($data['from'] ?? null, fn ($q, $from) => $q->whereDate('business_date', '>=', $from))
            ->when($data['to'] ?? null, fn ($q, $to) => $q->whereDate('business_date', '<=', $to))
            ->latest('business_date')
            ->latest('id')
            ->get();

        $rows = ($data['status'] ?? null)
            ? $window->where('status', $data['status'])->values()
            : $window;

        $delivered = $window->where('status', Delivery::STATUS_DELIVERED);
        $timed = $delivered->map(fn (Delivery $d) => $d->minutesOnRoad())->filter(fn ($m) => $m !== null);

        // Only a run into a zone that publishes an ETA can be called late, so
        // the on-time rate is measured against those runs alone.
        $rated = $delivered->filter(
            fn (Delivery $d) => (int) ($d->zone?->eta_minutes ?? 0) > 0 && $d->minutesOnRoad() !== null,
        );
        $onTime = $rated->filter(fn (Delivery $d) => $d->minutesOnRoad() <= (int) $d->zone->eta_minutes);

        // The cash figures are LIVE, not window-scoped: money a rider is
        // holding is owed today whichever dates the filter is showing.
        $summary = $this->deliveries->riderSummary($rider);

        return response()->json([
            'data' => [
                'rider' => $summary + [
                    'branch_id' => $rider->branch_id,
                    'branch' => $rider->branch?->name,
                    'phone' => $rider->phone,
                    'vehicle' => Rider::normalizeVehicle($rider->vehicle),
                    'vehicle_label' => Rider::vehicleOptions()[Rider::normalizeVehicle($rider->vehicle)] ?? 'Other',
                    'employee_id' => $rider->employee_id,
                    'employee' => $rider->employee?->only(['id', 'name', 'mobile', 'position', 'branch_id', 'is_active']),
                    'is_active' => (bool) $rider->is_active && ($rider->employee?->is_active ?? true),
                    'since' => optional($rider->created_at)->toDateString(),
                ],
                'runs' => $rows->map(fn (Delivery $d) => $this->payload($d) + [
                    'business_date' => optional($d->business_date)->toDateString(),
                ])->values(),
                'kpis' => [
                    'runs' => $window->count(),
                    'delivered' => $delivered->count(),
                    'failed' => $window->where('status', Delivery::STATUS_FAILED)->count(),
                    'on_road' => $window->whereIn('status', [Delivery::STATUS_ASSIGNED, Delivery::STATUS_OUT])->count(),
                    'avg_minutes' => $timed->isEmpty() ? null : (int) round($timed->avg()),
                    'on_time_rate' => $rated->isEmpty() ? null : round($onTime->count() / $rated->count() * 100, 1),
                    'delivered_value' => (int) $delivered->sum(fn (Delivery $d) => (int) ($d->order?->total ?? 0)),
                    'cash_with_rider' => $summary['cash_collected'],
                ],
                'meta' => ['statuses' => Delivery::statuses()],
            ],
        ]);
    }

    public function storeRider(Request $request): JsonResponse
    {
        $data = $this->riderRules($request);
        $data['branch_id'] = $this->activeBranchId($request);
        $rider = Rider::create($this->riderData($data));

        return response()->json(['data' => ['id' => $rider->id, 'name' => $rider->name]], 201);
    }

    public function updateRider(Request $request, Rider $rider): JsonResponse
    {
        $rider->update($this->riderData($this->riderRules($request, $rider), $rider));

        return response()->json(['data' => ['id' => $rider->id, 'name' => $rider->name]]);
    }

    protected function riderRules(Request $request, ?Rider $rider = null): array
    {
        return $request->validate([
            'employee_id' => [
                'required',
                Rule::exists('employees', 'id')->where(fn ($q) => $q
                    ->where('tenant_id', $request->user()->tenant_id)
                    ->where('is_active', true)),
                Rule::unique('riders', 'employee_id')
                    ->where(fn ($q) => $q->where('tenant_id', $request->user()->tenant_id))
                    ->where('branch_id', $request->attributes->get('branch_id'))
                    ->ignore($rider?->id),
            ],
            'vehicle' => ['required', Rule::in(array_keys(Rider::vehicleOptions()))],
            'user_id' => ['nullable', Rule::exists('users', 'id')->where('tenant_id', $request->user()->tenant_id)],
            'is_active' => ['boolean'],
        ], [
            'employee_id.unique' => 'This employee is already a rider.',
        ]);
    }

    protected function riderData(array $data, ?Rider $existing = null): array
    {
        $employee = Employee::findOrFail($data['employee_id']);

        return [
            'tenant_id' => $employee->tenant_id,
            'branch_id' => $existing?->branch_id ?? ($data['branch_id'] ?? null),
            'employee_id' => $employee->id,
            'user_id' => array_key_exists('user_id', $data) ? $data['user_id'] : $existing?->user_id,
            'name' => $employee->name,
            'phone' => $employee->mobile,
            'vehicle' => Rider::normalizeVehicle($data['vehicle']),
            'is_active' => $data['is_active'] ?? true,
        ];
    }

    /* ---- Deliveries ----------------------------------------------------- */

    /** The board: today's runs, or a filtered slice of them. */
    public function index(Request $request): JsonResponse
    {
        $status = $request->query('status');
        $riderId = $request->query('rider_id');
        $date = $request->query('business_date');
        $search = trim((string) $request->query('q'));

        $filtered = fn () => Delivery::query()
            ->when($status, fn ($q) => $q->where('status', $status))
            ->when($riderId, fn ($q) => $q->where('rider_id', $riderId))
            ->when($date, fn ($q) => $q->whereDate('business_date', $date))
            ->when($request->boolean('open_only'), fn ($q) => $q
                ->whereIn('status', [Delivery::STATUS_PENDING, Delivery::STATUS_ASSIGNED, Delivery::STATUS_OUT]))
            ->when($search !== '', fn ($q) => $q->where(fn ($w) => $w
                ->whereHas('order', fn ($o) => $o->where('order_number', 'like', "%{$search}%")
                    ->orWhere('customer_name', 'like', "%{$search}%")
                    ->orWhere('customer_phone', 'like', "%{$search}%")
                    ->orWhere('delivery_address', 'like', "%{$search}%"))
                ->orWhereHas('rider', fn ($r) => $r->where('name', 'like', "%{$search}%"))
                ->orWhereHas('zone', fn ($z) => $z->where('name', 'like', "%{$search}%"))));

        [$rows, $pagination] = $this->pageOf($request, $filtered()
            ->with(['order', 'rider', 'zone', 'address'])
            ->latest('id'), 200, [
                'order_number' => '(SELECT order_number FROM orders WHERE orders.id = deliveries.order_id)',
                'customer' => '(SELECT customer_name FROM orders WHERE orders.id = deliveries.order_id)',
                'zone' => '(SELECT name FROM delivery_zones WHERE delivery_zones.id = deliveries.delivery_zone_id)',
                'rider' => '(SELECT name FROM riders WHERE riders.id = deliveries.rider_id)',
                'cod_amount' => 'cod_amount',
                'status' => 'status',
            ]);
        $live = $filtered()
            ->whereIn('status', [Delivery::STATUS_PENDING, Delivery::STATUS_ASSIGNED, Delivery::STATUS_OUT])
            ->with(['order', 'zone'])
            ->get();
        $withRider = $live->whereIn('status', [Delivery::STATUS_ASSIGNED, Delivery::STATUS_OUT]);

        // The cards count the whole board, not the slice the filters left on
        // screen: with "open runs only" on — how the board opens — a paid or
        // delivered figure taken from the visible rows can only read zero.
        //
        // "The board" is every run still outstanding PLUS the ones closed
        // today, never a plain date window. A run dispatched at eleven at night
        // is still on the road at one in the morning, and its business date is
        // yesterday's: filtering the cards on today's date alone hides exactly
        // the runs a dispatcher opened the screen to see.
        $kpiDate = $date ?: $this->businessDays
            ->businessDateFor($request->user()->tenant_id, $request->attributes->get('branch_id'))
            ->toDateString();

        $board = Delivery::with(['order', 'rider'])
            ->when($riderId, fn ($q) => $q->where('rider_id', $riderId))
            ->when(
                $date,
                // An explicit date filter is taken literally — that is someone
                // looking up a past day, not watching the live board.
                fn ($q) => $q->whereDate('business_date', $date),
                fn ($q) => $q->where(fn ($board) => $board
                    // Still out with a rider…
                    ->whereIn('status', [Delivery::STATUS_PENDING, Delivery::STATUS_ASSIGNED, Delivery::STATUS_OUT])
                    // …back, but the cash has not reached the drawer…
                    ->orWhere(fn ($held) => $held
                        ->where('status', Delivery::STATUS_DELIVERED)
                        ->whereNull('settled_at'))
                    // …or finished today.
                    ->orWhereDate('business_date', $kpiDate)),
            )
            ->get();

        return response()->json([
            'data' => $rows->map(fn (Delivery $d) => $this->payload($d)),
            'meta' => [
                'statuses' => Delivery::statuses(),
                'branch_id' => $request->attributes->get('branch_id'),
                'branch' => $request->attributes->get('branch')?->name
                    ?? ($request->attributes->get('branch_id') === null ? 'All branches' : null),
                'out' => $withRider->count(),
                'late' => $withRider->filter(fn (Delivery $d) => ($eta = (int) ($d->zone?->eta_minutes ?? 0)) > 0
                    && ($elapsed = $d->minutesElapsed()) !== null
                    && $elapsed > $eta)->count(),
                'business_date' => $kpiDate,
                'kpis' => $this->boardKpis($board),
                'cod_outstanding' => (int) $filtered()
                    ->whereHas('order', fn ($o) => $o->where('status', Order::STATUS_OPEN))
                    ->with('order')
                    ->get()
                    ->sum(fn (Delivery $d) => $d->outstandingCod()),
                'pagination' => $pagination,
            ],
        ]);
    }

    /**
     * The headline figures for one business day.
     *
     * The board's shape follows the till: sending an order to a rider creates,
     * assigns and dispatches the run in one action, so `pending` and `assigned`
     * are momentary states nobody watches — a card counting either sat at zero
     * all day. What a dispatcher needs is how many runs a rider is holding, how
     * the day's money splits between COD and already-paid bills, and how much
     * of it has not reached the drawer.
     *
     * @param  \Illuminate\Support\Collection<int, Delivery>  $runs
     */
    protected function boardKpis($runs): array
    {
        // A cancelled run has had its order voided and its sale reversed, so it
        // carries no money and belongs in none of the totals below.
        $live = $runs->where('status', '!=', Delivery::STATUS_FAILED);

        $withRider = $live->whereIn('status', [Delivery::STATUS_ASSIGNED, Delivery::STATUS_OUT]);
        $delivered = $live->where('status', Delivery::STATUS_DELIVERED);
        $unsettled = $delivered->filter(fn (Delivery $d) => $d->settled_at === null);

        // How each run's bill stands. An open order is COD — the rider collects
        // at the door. A closed one was settled at the till before it left, so
        // nothing is owed on it.
        $cod = $live->filter(fn (Delivery $d) => $d->order?->isOpen());
        $paid = $live->filter(
            fn (Delivery $d) => $d->order && ! $d->order->isOpen() && $d->order->status !== Order::STATUS_VOIDED,
        );

        // Door-to-door minutes, over the runs that have both timestamps.
        $timed = $delivered->map(fn (Delivery $d) => $d->minutesOnRoad())->filter(fn ($m) => $m !== null);

        return [
            // Assigned and on-the-road are one figure: both mean a rider has
            // the food. Anything still without a rider is counted apart so a
            // real backlog is never folded into it silently.
            'assigned' => $withRider->count(),
            'unassigned' => $runs->where('status', Delivery::STATUS_PENDING)->count(),
            'riders_out' => $withRider->pluck('rider_id')->filter()->unique()->count(),
            'delivered' => $delivered->count(),
            'failed' => $runs->where('status', Delivery::STATUS_FAILED)->count(),
            'avg_minutes' => $timed->isEmpty() ? null : (int) round($timed->avg()),

            'cod_runs' => $cod->count(),
            'cod_total' => (int) $cod->sum(fn (Delivery $d) => $this->deliveries->settlementAmount($d)),
            'paid_runs' => $paid->count(),
            'paid_total' => (int) $paid->sum(fn (Delivery $d) => (int) $d->order->total),

            // Money that has left the building and not come back: still on the
            // road, plus anything delivered and not yet handed over.
            'outstanding' => (int) $withRider->sum(fn (Delivery $d) => $this->deliveries->settlementAmount($d))
                + (int) $unsettled->sum(fn (Delivery $d) => $this->deliveries->settlementAmount($d)),
            'awaiting_settlement' => $unsettled->count(),
        ];
    }

    /** Create a run for an order that is going out. */
    public function store(Request $request): JsonResponse
    {
        $tenantId = $request->user()->tenant_id;
        $data = $request->validate([
            'order_id' => ['required', Rule::exists('orders', 'id')->where('tenant_id', $tenantId)],
            'delivery_zone_id' => ['nullable', $this->branchScopedExists($request, 'delivery_zones')],
            'notes' => ['nullable', 'string', 'max:255'],
        ]);

        $order = Order::findOrFail($data['order_id']);
        $delivery = $this->deliveries->createFor($order, $data);

        return response()->json(['data' => $this->payload($delivery)], 201);
    }

    public function assign(Request $request, Delivery $delivery): JsonResponse
    {
        $data = $request->validate([
            'rider_id' => ['required', $this->branchScopedExists($request, 'riders')],
        ]);

        try {
            $delivery = $this->deliveries->assign($delivery, Rider::findOrFail($data['rider_id']));
        } catch (RuntimeException $e) {
            abort(422, $e->getMessage());
        }

        return response()->json(['data' => $this->payload($delivery)]);
    }

    /** Change only the zone from the delivery board for an open COD order. */
    public function updateRunZone(Request $request, Delivery $delivery): JsonResponse
    {
        $data = $request->validate([
            'delivery_zone_id' => [
                'required',
                $this->branchScopedExists($request, 'delivery_zones'),
            ],
        ]);

        $delivery->load('order');
        abort_unless($delivery->order?->isOpen(), 422, 'A paid delivery cannot change its zone.');
        abort_unless(
            in_array($delivery->status, [Delivery::STATUS_PENDING, Delivery::STATUS_ASSIGNED, Delivery::STATUS_OUT], true),
            422,
            'A completed delivery cannot change its zone.',
        );

        try {
            $delivery = DB::transaction(function () use ($delivery, $data): Delivery {
                $order = $delivery->order;
                $order->update(['delivery_zone_id' => $data['delivery_zone_id']]);
                $order = $this->orders->recalculate($order->refresh());

                $delivery->update([
                    'delivery_zone_id' => $order->delivery_zone_id,
                    'cod_amount' => $this->deliveries->cashToCollect($order),
                ]);

                return $delivery->fresh(['order', 'rider', 'zone', 'address']);
            });
        } catch (RuntimeException $e) {
            abort(422, $e->getMessage());
        }

        return response()->json(['data' => $this->payload($delivery)]);
    }

    public function dispatchRun(Delivery $delivery): JsonResponse
    {
        try {
            $delivery = $this->deliveries->dispatch($delivery);
        } catch (RuntimeException $e) {
            abort(422, $e->getMessage());
        }

        return response()->json(['data' => $this->payload($delivery)]);
    }

    public function deliver(Request $request, Delivery $delivery): JsonResponse
    {
        $data = $request->validate([
            'collected_amount' => ['nullable', 'integer', 'min:0'],
        ]);

        $collected = isset($data['collected_amount'])
            ? (int) $data['collected_amount']
            : (int) $delivery->cod_amount;

        try {
            $delivery = $this->deliveries->deliver($delivery, $collected);
        } catch (RuntimeException $e) {
            abort(422, $e->getMessage());
        }

        return response()->json(['data' => $this->payload($delivery)]);
    }

    public function fail(Request $request, Delivery $delivery): JsonResponse
    {
        $data = $request->validate(['reason' => ['required', 'string', 'max:255']]);
        $delivery->load('order');
        $order = $delivery->order;

        // Cancelling a run from the board also cancels its active order. Paid
        // orders are allowed here too; their posted sale is reversed below.
        abort_unless(
            $order && in_array($order->status, [Order::STATUS_OPEN, Order::STATUS_COMPLETED], true),
            422,
            'Only an active delivery order can be cancelled from the delivery board.',
        );

        try {
            $delivery = DB::transaction(function () use ($delivery, $order, $data, $request) {
                // Lock the order so two quick clicks cannot create two voids or
                // two accounting reversals.
                $lockedOrder = Order::whereKey($order->getKey())
                    ->with('customer')
                    ->lockForUpdate()
                    ->firstOrFail();

                abort_unless(
                    in_array($lockedOrder->status, [Order::STATUS_OPEN, Order::STATUS_COMPLETED], true),
                    422,
                    'This delivery order has already been cancelled.',
                );

                $journalReference = null;
                if ($lockedOrder->status === Order::STATUS_COMPLETED) {
                    $journalReference = $this->saleVoids->reverse(
                        $lockedOrder,
                        $request->user()->id,
                        "Cancelled delivery order #{$lockedOrder->order_number}: {$data['reason']}",
                        'delivery_cancel',
                    );
                }

                $this->approvals->record(
                    Approval::ACTION_VOID_ORDER,
                    $data['reason'],
                    $request->user(),
                    $lockedOrder,
                    [
                        'delivery_id' => $delivery->id,
                        'source' => 'delivery_board',
                        'was_paid' => $lockedOrder->status === Order::STATUS_COMPLETED,
                        'journal_reversal' => $journalReference,
                    ],
                );
                $this->orders->voidOrder($lockedOrder, $data['reason'], allowPaid: true);
                $this->kitchen->cancelForOrder($lockedOrder, $request->user()->id);

                return $this->deliveries->fail($delivery, $data['reason']);
            });
        } catch (RuntimeException $e) {
            abort(422, $e->getMessage());
        }

        return response()->json(['data' => $this->payload($delivery)]);
    }

    /** Cash-bearing rider runs that have not yet been handed back to the till. */
    public function settlementOrders(Rider $rider): JsonResponse
    {
        $deliveries = Delivery::with('order')
            ->where('rider_id', $rider->id)
            ->whereIn('status', [Delivery::STATUS_ASSIGNED, Delivery::STATUS_OUT, Delivery::STATUS_DELIVERED])
            ->where(function ($query) {
                $query->where(function ($pending) {
                    $pending->whereNull('settled_at')
                        ->where(function ($cash) {
                            $cash->where('collected_amount', '>', 0)
                                ->orWhere('cod_amount', '>', 0)
                                ->orWhereHas('order', fn ($order) => $order->where('status', Order::STATUS_COMPLETED));
                        });
                })->orWhere(function ($alreadyHandedOver) {
                    $alreadyHandedOver->whereNotNull('settled_at')
                        ->where(function ($run) {
                            $run->whereIn('status', [Delivery::STATUS_ASSIGNED, Delivery::STATUS_OUT])
                                ->orWhere(function ($delivered) {
                                    $delivered->where('status', Delivery::STATUS_DELIVERED)
                                        ->whereHas('order', fn ($order) => $order->where('status', Order::STATUS_OPEN));
                                });
                        });
                });
            })
            ->latest('delivered_at')
            ->latest('id')
            ->get();

        return response()->json([
            'data' => $deliveries->map(fn (Delivery $delivery) => [
                'id' => $delivery->id,
                'order_number' => (int) ($delivery->order?->order_number ?? 0),
                'customer' => $delivery->order?->customer_name,
                'status' => $delivery->status,
                'payment_status' => $this->paymentStatus($delivery),
                'amount' => $delivery->settled_at ? 0 : $this->deliveries->settlementAmount($delivery),
                'cash_status' => $delivery->settled_at ? 'Cash verified' : 'Cash pending',
                'delivered_at' => BusinessDayService::localTime($delivery->delivered_at),
            ])->values(),
        ]);
    }

    /** Settle a rider's collected cash into the caller's open till session. */
    public function settle(Request $request, Rider $rider): JsonResponse
    {
        $session = $this->sessions->activeFor($request->user());
        abort_if($session === null, 422, 'Open a cash drawer before settling a rider.');

        $data = $request->validate([
            'delivery_ids' => ['sometimes', 'array', 'min:1'],
            'delivery_ids.*' => [
                'integer',
                Rule::exists('deliveries', 'id')->where('tenant_id', $request->user()->tenant_id),
            ],
            // Money is sent as the app's integer currency unit (paisa), just
            // like order totals and cash movements everywhere else.
            'received_amount' => ['sometimes', 'integer', 'min:0'],
        ]);

        $query = Delivery::with('order')->where('rider_id', $rider->id)
            ->whereIn('status', [Delivery::STATUS_ASSIGNED, Delivery::STATUS_OUT, Delivery::STATUS_DELIVERED])
            ->where(function ($query) {
                $query->where(function ($pending) {
                    $pending->whereNull('settled_at')
                        ->where(function ($cash) {
                            $cash->where('collected_amount', '>', 0)
                                ->orWhere('cod_amount', '>', 0)
                                ->orWhereHas('order', fn ($order) => $order->where('status', Order::STATUS_COMPLETED));
                        });
                })->orWhere(function ($alreadyHandedOver) {
                    $alreadyHandedOver->whereNotNull('settled_at')
                        ->where(function ($run) {
                            $run->whereIn('status', [Delivery::STATUS_ASSIGNED, Delivery::STATUS_OUT])
                                ->orWhere(function ($delivered) {
                                    $delivered->where('status', Delivery::STATUS_DELIVERED)
                                        ->whereHas('order', fn ($order) => $order->where('status', Order::STATUS_OPEN));
                                });
                        });
                });
            });

        if (array_key_exists('delivery_ids', $data)) {
            $query->whereIn('id', $data['delivery_ids']);
        }

        $deliveries = $query->get();
        $expected = (int) $deliveries
            ->filter(fn (Delivery $delivery) => $delivery->settled_at === null)
            ->sum(fn (Delivery $delivery) => $this->deliveries->settlementAmount($delivery));
        abort_if($deliveries->isEmpty(), 422, 'There is nothing to settle for this rider.');

        if (array_key_exists('received_amount', $data)) {
            abort_unless(
                (int) $data['received_amount'] === $expected,
                422,
                'The received amount does not match the selected deliveries.',
            );
        }

        try {
            $movement = $this->deliveries->settle($rider, $deliveries, $session, $request->user());
        } catch (RuntimeException $e) {
            abort(422, $e->getMessage());
        }

        return response()->json([
            'data' => [
                'cash_movement_id' => $movement?->id,
                'amount' => (int) ($movement?->amount ?? 0),
                'deliveries_settled' => $deliveries->count(),
                'expected_amount' => $expected,
                'received_amount' => array_key_exists('received_amount', $data)
                    ? (int) $data['received_amount']
                    : $expected,
                'rider' => $this->deliveries->riderSummary($rider->fresh()),
            ],
        ]);
    }
    protected function paymentStatus(Delivery $d): string
    {
        if ($d->order && ! $d->order->isOpen()) {
            return $d->order->status === Order::STATUS_VOIDED ? 'voided' : 'paid';
        }
        if (in_array($d->status, [Delivery::STATUS_ASSIGNED, Delivery::STATUS_OUT], true)) {
            return 'cod';
        }

        return 'unpaid';
    }

    protected function payload(Delivery $d): array
    {
        $d->loadMissing(['branch', 'order', 'rider.branch', 'zone.branch', 'address']);

        return [
            'id' => $d->id,
            'branch_id' => $d->branch_id,
            'branch' => $d->branch?->name,
            'order_id' => $d->order_id,
            'order_number' => (int) ($d->order?->order_number ?? 0),
            'order_total' => (int) ($d->order?->total ?? 0),
            'payment_status' => $this->paymentStatus($d),
            'customer' => $d->order?->customer_name,
            'phone' => $d->order?->customer_phone,
            // The saved address if the order has one, else the line the
            // cashier typed for a one-off delivery. A rider needs the street
            // either way.
            'address' => $d->address?->oneLine() ?: $d->order?->deliveryAddressLine(),
            'directions' => $d->address?->directions,
            'zone_id' => $d->delivery_zone_id,
            'zone' => $d->zone?->name,
            'zone_branch' => $d->zone?->branch?->name,
            'eta_minutes' => (int) ($d->zone?->eta_minutes ?? 0),
            'rider_id' => $d->rider_id,
            'rider' => $d->rider?->name,
            'status' => $d->status,
            'assigned_at' => BusinessDayService::localTime($d->assigned_at),
            'dispatched_at' => BusinessDayService::localTime($d->dispatched_at),
            'delivered_at' => BusinessDayService::localTime($d->delivered_at),
            'minutes_on_road' => $d->minutesOnRoad(),
            'minutes_elapsed' => $d->minutesElapsed(),
            // Past the zone's promise. Only a zone that publishes an ETA can
            // make a run late, so one without never flags.
            'is_late' => ($eta = (int) ($d->zone?->eta_minutes ?? 0)) > 0
                && ($elapsed = $d->minutesElapsed()) !== null
                && $elapsed > $eta,
            // Open orders are editable until settlement, so their current
            // total is the source of truth even if an older run snapshot was
            // created before the zone/order was changed.
            'cod_amount' => $d->order
                ? $this->deliveries->cashToCollect($d->order)
                : (int) $d->cod_amount,
            'collected_amount' => (int) $d->collected_amount,
            'outstanding_cod' => $d->order?->isOpen() ? $d->outstandingCod() : 0,
            'settled_at' => BusinessDayService::localTime($d->settled_at),
            'failure_reason' => $d->failure_reason,
            'notes' => $d->notes,
        ];
    }

    protected function activeBranchId(Request $request): int
    {
        $branchId = $request->attributes->get('branch_id');

        abort_unless($branchId !== null, 422, 'Select a specific branch before creating or updating delivery setup.');

        return (int) $branchId;
    }

    protected function branchScopedExists(Request $request, string $table): \Illuminate\Validation\Rules\Exists
    {
        $rule = Rule::exists($table, 'id')
            ->where('tenant_id', $request->user()->tenant_id);
        $branchId = $request->attributes->get('branch_id');

        return $rule->where(fn ($query) => $query
            ->whereNull('branch_id')
            ->orWhere('branch_id', $branchId));
    }
}
