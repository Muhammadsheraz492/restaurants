<?php

namespace App\Http\Controllers\Api\V1\Ordering;

use App\Http\Controllers\Concerns\PagedIndex;
use App\Http\Controllers\Controller;
use App\Models\Approval;
use App\Models\Combo;
use App\Models\Delivery;
use App\Models\DiningTable;
use App\Models\KitchenTicket;
use App\Models\Order;
use App\Models\Rider;
use App\Models\TableSession;
use App\Services\ApprovalService;
use App\Services\BusinessDayService;
use App\Services\ComboService;
use App\Services\DeliveryService;
use App\Services\KitchenTicketService;
use App\Services\OrderService;
use App\Services\PrintingService;
use App\Services\PosSettingsService;
use App\Services\RegisterSessionService;
use App\Services\SaleVoidService;
use App\Services\TableService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use RuntimeException;

class OrderController extends Controller
{
    use PagedIndex;

    public function __construct(
        protected OrderService $orders,
        protected ApprovalService $approvals,
        protected PrintingService $printing,
        protected RegisterSessionService $sessions,
        protected KitchenTicketService $kitchen,
        protected TableService $tables,
        protected ComboService $combos,
        protected PosSettingsService $pos,
    ) {}

    /**
     * Sales records for the history/report table. `status` filters the rows,
     * but the per-status counts in `meta` are always computed over the
     * UNFILTERED date range, so the status tabs can show their totals no matter
     * which tab is currently selected.
     */
    public function index(Request $request): JsonResponse
    {
        // Seeing other cashiers' sales is its own permission. Without it the
        // history — and the counts on its status tabs — is the caller's own
        $businessDate = 'COALESCE(completed_at, created_at)';

        $base = fn() => $this->orders->visibleTo(Order::query(), $request->user())
            ->when($request->query('order_type'), fn($q, $type) => $q->where('order_type', $type))
            // Orders whose DELIVERY RUN is still outstanding, whatever the
            // order's own status. A COD bill paid at the till is `completed`
            // the moment it is charged, but the rider is still carrying that
            // cash — so filtering the till's live list on order status alone
            // hid exactly the runs somebody still has to settle.
            ->when($request->boolean('delivery_unsettled'), fn($q) => $q
                ->whereHas('delivery', fn($d) => $d
                    ->whereNull('settled_at')
                    ->whereIn('status', [Delivery::STATUS_ASSIGNED, Delivery::STATUS_OUT, Delivery::STATUS_DELIVERED])))
            // Dine-in orders whose TABLE is still occupied, whatever the
            // order's own status. A settled bill leaves the visit open until
            // somebody frees the table, and that is a job the cashier standing
            // at the till can do — but only if the order is still in front of
            // them, which a status filter alone would not leave it.
            ->when($request->boolean('table_open'), fn($q) => $q
                ->whereHas('tableSession', fn($t) => $t->where('status', TableSession::STATUS_OPEN)))
            ->when($request->boolean('awaiting_dispatch'), fn($q) => $q
                ->whereIn('order_type', Order::DISPATCHED_TYPES)
                ->where('status', Order::STATUS_COMPLETED)
                ->whereNull('handed_over_at'))
            // Times are stored in UTC and the dates are Pakistan dates, so the
            // day is turned into its UTC window — DATE() on the stored value
            // would push a 00:30 sale onto yesterday.
            ->when($request->query('from'), fn($q, $from) => $q->whereRaw("{$businessDate} >= ?", [$this->utcDayBounds($request, $from)[0]]))
            ->when($request->query('to'), fn($q, $to) => $q->whereRaw("{$businessDate} <= ?", [$this->utcDayBounds($request, $to)[1]]))
            ->when($request->query('q'), function ($q, $search) {
                $q->where(function ($inner) use ($search) {
                    $inner->where('order_number', 'like', "%{$search}%")
                        ->orWhere('customer_name', 'like', "%{$search}%")
                        ->orWhere('table_label', 'like', "%{$search}%")
                        ->orWhereHas('invoice', fn($i) => $i->where('invoice_number', 'like', "%{$search}%"));
                });
            });

        $counts = $base()
            ->selectRaw('status, COUNT(*) as total')
            ->groupBy('status')
            ->pluck('total', 'status');

        $query = $base()->with(['invoice', 'cashier', 'branch', 'kitchenTickets', 'delivery.rider', 'tableSession'])->withCount([
            'items as items_count' => fn($q) => $q->where('is_voided', false),
        ])->orderByRaw("{$businessDate} DESC")->orderByDesc('id');

        if ($status = $request->query('status')) {
            $query->where('status', $status);
        }

        [$orders, $pagination] = $this->pageOf($request, $query, 200, [
            'order_number' => 'order_number',
            'completed_at' => $businessDate,
            'total' => 'total',
        ]);

        return response()->json([
            'data' => $orders->map(fn(Order $o) => $this->listPayload($o)),
            'meta' => [
                'counts' => [
                    'all' => (int) $counts->sum(),
                    'open' => (int) ($counts[Order::STATUS_OPEN] ?? 0),
                    'completed' => (int) ($counts[Order::STATUS_COMPLETED] ?? 0),
                    'voided' => (int) ($counts[Order::STATUS_VOIDED] ?? 0),
                ],
                // Over the whole date range, not the page on screen.
                'takings' => (int) $base()->where('status', Order::STATUS_COMPLETED)->sum('total'),
                'pagination' => $pagination,
            ],
        ]);
    }

    public function show(Request $request, Order $order): JsonResponse
    {
        $this->orders->assertCanAccess($order, $request->user());

        return response()->json(['data' => $this->payload($order)]);
    }

    public function store(Request $request): JsonResponse
    {
        $data = $request->validate([
            'branch_id' => ['sometimes', 'nullable', 'integer'],
            'order_type' => ['sometimes', 'in:dine_in,takeaway,delivery,self_order'],
            'table_label' => ['sometimes', 'nullable', 'string', 'max:255'],
            'customer_name' => ['sometimes', 'nullable', 'string', 'max:255'],
            'customer_phone' => ['sometimes', 'nullable', 'string', 'max:64'],
            // Free text: a one-off delivery does not become a customer record.
            'delivery_address' => ['sometimes', 'nullable', 'string', 'max:500'],
            'customer_id' => ['sometimes', 'nullable', $this->branchScopedExists($request, 'customers')],
            'customer_address_id' => ['sometimes', 'nullable', $this->branchScopedExists($request, 'customer_addresses')],
            'delivery_zone_id' => ['sometimes', 'nullable', Rule::exists('delivery_zones', 'id')
                ->where('tenant_id', $request->user()->tenant_id)
                ->where(fn ($q) => $q->whereNull('branch_id')->orWhere('branch_id', $request->attributes->get('branch_id')))],
            'notes' => ['sometimes', 'nullable', 'string'],
            // Table service (Phase 7): an order taken at a seated table.
            'table_session_id' => ['sometimes', 'nullable', $this->branchScopedExists($request, 'table_sessions')],
        ]);

        // Taking an order and taking the money are separate jobs: a waiter with
        // no drawer can open an order and send it to the kitchen. The order is
        // tied to a drawer when someone holding one takes the payment.
        $session = $this->sessions->activeFor($request->user());

        $data['register_session_id'] = $session?->id;
        $data['branch_id'] = $session?->branch_id ?? ($request->attributes->get('branch_id') ?? ($data['branch_id'] ?? null));
        $data['cashier_id'] = $request->user()->id;

        // Attach the order to the visit so the floor plan, the bill and the
        // waiter reports all see it.
        $tableSession = null;
        if (! empty($data['table_session_id'])) {
            $tableSession = TableSession::findOrFail($data['table_session_id']);
            abort_unless($tableSession->isOpen(), 422, 'That table visit is already closed.');
            $this->assertNoOpenOrder($tableSession);
        } elseif (($data['order_type'] ?? null) === Order::TYPE_DINE_IN) {
            $tableSession = $this->visitForLabel($data['table_label'] ?? null, $request->user()->id);
        }

        if ($tableSession) {
            $data['table_session_id'] = $tableSession->id;
            $data['dining_table_id'] = $tableSession->dining_table_id;
            $data['waiter_id'] = $tableSession->waiter_id ?? $request->user()->id;
            $data['table_label'] = $data['table_label'] ?? $tableSession->diningTable?->number;
            $data['order_type'] = $data['order_type'] ?? Order::TYPE_DINE_IN;
        }

        $order = $this->orders->open($data);

        if ($tableSession) {
            $this->tables->refreshStatus($tableSession->diningTable);
        }

        return response()->json(['data' => $this->payload($order)], 201);
    }

    public function update(Request $request, Order $order, DeliveryService $deliveries): JsonResponse
    {
        $this->orders->assertCanAccess($order, $request->user());

        $data = $request->validate([
            'order_type' => ['sometimes', 'in:dine_in,takeaway,delivery,self_order'],
            'table_label' => ['sometimes', 'nullable', 'string', 'max:255'],
            'customer_name' => ['sometimes', 'nullable', 'string', 'max:255'],
            'customer_phone' => ['sometimes', 'nullable', 'string', 'max:64'],
            // Free text: a one-off delivery does not become a customer record.
            'delivery_address' => ['sometimes', 'nullable', 'string', 'max:500'],
            // Phase 9: attach a looked-up customer and their delivery address.
            'customer_id' => ['sometimes', 'nullable', $this->branchScopedExists($request, 'customers')],
            'customer_address_id' => ['sometimes', 'nullable', $this->branchScopedExists($request, 'customer_addresses')],
            'delivery_zone_id' => ['sometimes', 'nullable', Rule::exists('delivery_zones', 'id')
                ->where('tenant_id', $request->user()->tenant_id)
                ->where(fn ($q) => $q->whereNull('branch_id')->orWhere('branch_id', $request->attributes->get('branch_id')))],
            'rider_id' => ['sometimes', 'nullable', Rule::exists('riders', 'id')
                ->where('tenant_id', $request->user()->tenant_id)
                ->where(fn ($q) => $q->whereNull('branch_id')->orWhere('branch_id', $request->attributes->get('branch_id')))],
            'notes' => ['sometimes', 'nullable', 'string'],
            'items' => ['sometimes', 'array'],
            'items.*.variant_id' => ['sometimes', 'nullable', 'integer'],
            'items.*.quantity' => ['sometimes', 'integer', 'min:1', 'max:999'],
            'items.*.line_discount' => ['sometimes', 'integer', 'min:0'],
            'items.*.notes' => ['sometimes', 'nullable', 'string'],
            'items.*.modifiers' => ['sometimes', 'array'],
            // Each entry is either a bare modifier id or {modifier_id, quantity}
            // — the till sends the object form so "2 x Coke" prices correctly.
            'items.*.modifiers.*.modifier_id' => ['sometimes', 'integer'],
            'items.*.modifiers.*.quantity' => ['sometimes', 'integer', 'min:1', 'max:99'],
            'items.*.halves' => ['sometimes', 'array'],
            // The till echoes these back for a component sold inside a deal.
            // Only the LINK is taken from the request — the price is re-read
            // from the order's own record, so a client cannot dictate one.
            'items.*.combo_id' => ['sometimes', 'nullable', 'integer'],
            'items.*.combo_line_key' => ['sometimes', 'nullable', 'string', 'max:64'],
        ]);
        $discountsLines = collect($data['items'] ?? [])->contains(fn ($line) => (int) ($line['line_discount'] ?? 0) > 0);
        abort_if(
            $discountsLines && ! $request->user()->can('pos.register.discount'),
            403,
            'You do not have permission to give a discount.',
        );

        $hasRiderInput = array_key_exists('rider_id', $data);
        $riderId = $data['rider_id'] ?? null;
        // rider_id belongs to the delivery run, not the orders table.
        $attrs = collect($data)->except(['items', 'rider_id'])->all();
        if (! $order->isOpen()) {
            $changed = collect($attrs)
                ->filter(fn ($value, $key) => (string) $value !== (string) $order->{$key})
                ->keys();

            if (array_key_exists('items', $data)) {
                $changed->push('items');
            }

            abort_if(
                $changed->isNotEmpty(),
                422,
                sprintf(
                    'Order %s is %s — it can no longer be changed (%s).',
                    $order->order_number,
                    $order->status === Order::STATUS_COMPLETED ? 'paid' : $order->status,
                    $changed->implode(', '),
                ),
            );

            $attrs = [];
        }

        // An order seated at a table stays a dine-in order at THAT table: the
        // kitchen is cooking for it and the visit is open. Guests who move go
        // through the floor plan's transfer, not a tap on the order type.
        // Sending it back to dine-in at its own table is always allowed, which
        // also repairs an order that was switched away before this rule.
        if ($order->table_session_id && $order->isOpen()) {
            $seatedAt = (string) ($order->diningTable?->number ?? $order->table_label);
            $typeChanges = array_key_exists('order_type', $attrs) && $attrs['order_type'] !== Order::TYPE_DINE_IN;
            $tableChanges = array_key_exists('table_label', $attrs) && (string) $attrs['table_label'] !== $seatedAt;

            abort_if(
                $typeChanges || $tableChanges,
                422,
                "Order {$order->order_number} is seated at table {$seatedAt} — it stays a dine-in order there. Move the table from the floor plan if the guests changed tables.",
            );
        }

        $run = $order->delivery;
        if ($run && $run->status === Delivery::STATUS_DELIVERED) {
            foreach (['delivery_zone_id', 'order_type', 'customer_address_id'] as $locked) {
                if (array_key_exists($locked, $attrs) && $attrs[$locked] != $order->{$locked}) {
                    abort(422, "Order {$order->order_number} is already delivered — its delivery details cannot change now.");
                }
            }
            if ($hasRiderInput && (int) $riderId !== (int) $run->rider_id) {
                abort(422, "Order {$order->order_number} is already delivered — its rider cannot change now.");
            }
        } elseif ($run && $run->status === Delivery::STATUS_OUT) {
            foreach (['order_type', 'customer_address_id'] as $locked) {
                if (array_key_exists($locked, $attrs) && $attrs[$locked] != $order->{$locked}) {
                    abort(422, "Order {$order->order_number} is on the road — only its zone and rider can change now.");
                }
            }
            if ($hasRiderInput && ! $riderId) {
                abort(422, "Order {$order->order_number} is on the road — it must keep a rider.");
            }
        }
        $type = $attrs['order_type'] ?? $order->order_type;
        $label = array_key_exists('table_label', $attrs) ? $attrs['table_label'] : $order->table_label;
        if ($type === Order::TYPE_DINE_IN && ! $order->table_session_id && $order->status === Order::STATUS_OPEN) {
            $visit = $this->visitForLabel($label, $request->user()->id);
            $attrs['table_session_id'] = $visit->id;
            $attrs['dining_table_id'] = $visit->dining_table_id;
            $attrs['waiter_id'] = $order->waiter_id ?? $visit->waiter_id ?? $request->user()->id;
        }

        if ($attrs) {
            $order->update($attrs);
        }
        if (isset($visit)) {
            $this->tables->refreshStatus($visit->diningTable);
        }
        if (array_key_exists('items', $data)) {
            $this->orders->syncItems($order, $data['items']);
        } elseif ($order->isOpen() && (isset($attrs['order_type']) || array_key_exists('customer_address_id', $attrs) || array_key_exists('delivery_zone_id', $attrs))) {
            $this->orders->recalculate($order->refresh());
        }

        // Keep the delivery board in step with a draft edited at the till.
        // Until delivery is completed, changing the rider or zone is safe and
        // should not require the cashier to open the board just to correct it.
        $order = $order->refresh();
        if ($order->order_type === Order::TYPE_DELIVERY
            && $run
            && in_array($run->status, [Delivery::STATUS_PENDING, Delivery::STATUS_ASSIGNED, Delivery::STATUS_OUT], true)) {
            $run = $deliveries->syncCodAmount($run, $order);
        }

        if ($order->order_type === Order::TYPE_DELIVERY
            && ($hasRiderInput || array_key_exists('delivery_zone_id', $attrs))) {
            if ($run && in_array($run->status, [Delivery::STATUS_PENDING, Delivery::STATUS_ASSIGNED, Delivery::STATUS_OUT], true)) {
                $runChanges = [];
                if (array_key_exists('delivery_zone_id', $attrs)) {
                    $runChanges['delivery_zone_id'] = $order->delivery_zone_id;
                }
                if ($runChanges) {
                    $run->update($runChanges);
                }

                if ($hasRiderInput) {
                    if ($riderId) {
                        $rider = Rider::with('employee')->findOrFail($riderId);
                        abort_unless(
                            $rider->is_active && ($rider->employee?->is_active ?? true),
                            422,
                            "{$rider->name} is not on duty.",
                        );

                        try {
                            $run = $deliveries->assign($run, $rider);
                        } catch (RuntimeException $e) {
                            abort(422, $e->getMessage());
                        }
                    } else {
                        $run->update([
                            'rider_id' => null,
                            'status' => Delivery::STATUS_PENDING,
                            'assigned_at' => null,
                        ]);
                    }
                }
            } elseif (! $run && $hasRiderInput && $riderId) {
                $rider = Rider::with('employee')->findOrFail($riderId);
                abort_unless(
                    $rider->is_active && ($rider->employee?->is_active ?? true),
                    422,
                    "{$rider->name} is not on duty.",
                );

                try {
                    $run = $deliveries->createFor($order, [
                        'delivery_zone_id' => $order->delivery_zone_id,
                    ]);
                    $run = $deliveries->assign($run, $rider);
                } catch (RuntimeException $e) {
                    abort(422, $e->getMessage());
                }
            }
        }

        // `delivery` may have been lazy-loaded above; force payload() to read
        // the newly-created or updated run rather than its old relation cache.
        $order->unsetRelation('delivery');

        return response()->json(['data' => $this->payload($order)]);
    }

    protected function assertNoOpenOrder(TableSession $visit): void
    {
        // A bill opened on this table and left empty (nothing rung up,
        // nothing paid, past the grace period) is cleared out of the way
        // rather than locking the table.
        foreach ($visit->orders()->abandonedEmpty()->get() as $empty) {
            $this->orders->voidOrder($empty, 'Empty bill left open on the table; cleared when the table was taken again.');
        }

        $open = $visit->orders()->holdingTable()->exists();

        abort_if(
            $open,
            422,
            "Table {$visit->diningTable?->number} already has an open order — add to that bill, or settle it first.",
        );
    }
    /** @return array{string, string} the UTC start and end of a local calendar day */
    protected function utcDayBounds(Request $request, string $date): array
    {
        return app(BusinessDayService::class)->utcRangeFor(
            $request->user()->tenant_id,
            $request->attributes->get('branch_id'),
            $date,
            $date,
        );
    }

    protected function visitForLabel(?string $label, int $userId): TableSession
    {
        abort_if(blank($label), 422, 'Pick a table for a dine-in order.');

        $table = DiningTable::where('number', $label)->first();
        abort_if(! $table, 422, "There is no table \"{$label}\" on the floor plan.");

        if ($open = $table->openSession()->first()) {
            $this->assertNoOpenOrder($open);

            return $open;
        }

        try {
            return $this->tables->seat($table, ['opened_by' => $userId]);
        } catch (RuntimeException $e) {
            abort(422, $e->getMessage());
        }
    }

    /**
     * Add a combo to the order (req Phase 8). The chosen components become one
     * line each — so each still resolves its own recipe — sharing the combo's
     * fixed price between them.
     */
    public function addCombo(Request $request, Order $order): JsonResponse
    {
        abort_unless($order->isOpen(), 422, 'Only open orders can be changed.');

        $tenantId = $request->user()->tenant_id;
        $data = $request->validate([
            'combo_id' => ['required', Rule::exists('combos', 'id')->where('tenant_id', $tenantId)],
            'quantity' => ['nullable', 'integer', 'min:1', 'max:99'],
            'choices' => ['required', 'array', 'min:1'],
            'choices.*.combo_slot_id' => ['required', 'integer'],
            'choices.*.menu_item_variant_id' => ['required', 'integer'],
        ]);

        $combo = Combo::findOrFail($data['combo_id']);

        try {
            $lines = $this->combos->buildLines($combo, $data['choices'], $data['quantity'] ?? 1);
        } catch (\RuntimeException $e) {
            abort(422, $e->getMessage());
        }

        // Combo lines are appended to whatever is already pending.
        $existing = $this->orders->pendingItems($order)->map(fn($i) => $this->lineToPayload($i))->all();
        $this->orders->syncItems($order, array_merge($existing, $lines));

        return response()->json(['data' => $this->payload($order->refresh())]);
    }

    /** Rebuild a sync payload from a stored pending line. */
    protected function lineToPayload($item): array
    {
        return [
            'variant_id' => $item->variant_id,
            'quantity' => (int) $item->quantity,
            'modifiers' => $item->modifiers->map(fn($m) => [
                'modifier_id' => $m->modifier_id,
                'quantity' => (int) $m->quantity,
            ])->all(),
            'notes' => $item->notes,
            ...($item->combo_id ? [
                'combo_id' => $item->combo_id,
                'combo_line_key' => $item->combo_line_key,
                'unit_price_override' => (int) $item->unit_price,
            ] : []),
        ];
    }

    /**
     * Fire the order to the kitchen ("Send to kitchen"): snapshot the pending
     * lines into per-station tickets as the next round and broadcast them.
     */
    public function confirm(Request $request, Order $order): JsonResponse
    {
        abort_unless($order->isOpen(), 422, 'Only open orders can be sent to the kitchen.');
        abort_if($order->activeItems()->count() === 0, 422, 'Add at least one item before sending to the kitchen.');

        $data = $request->validate([
            'dispatch' => ['sometimes', 'in:print,board,both'],
        ]);

        // Lines are ALWAYS stamped as fired (that is the money-safe part);
        // only the KDS broadcast follows the till's chosen destination.
        $this->kitchen->fire(
            $order,
            $request->user()->id,
            broadcast: ($data['dispatch'] ?? $this->defaultDispatch($request)) !== 'print' && $this->hasKitchenBoard($request),
        );

        // The table turns "ordered" on the floor plan once food is with the kitchen.
        $this->tables->refreshStatus($order->diningTable);

        return response()->json(['data' => $this->payload($order->refresh())]);
    }
    public function sendOut(Request $request, Order $order, DeliveryService $deliveries): JsonResponse
    {
        abort_if($order->status === Order::STATUS_VOIDED, 422, 'A voided order cannot be sent out.');
        abort_unless($order->order_type === Order::TYPE_DELIVERY, 422, 'Only a delivery order goes out with a rider.');
        abort_if($order->activeItems()->count() === 0, 422, 'Add at least one item before sending it out.');
        abort_if($this->orders->zoneFor($order) === null, 422, 'Pick a delivery zone first.');
        $current = $order->delivery;
        if ($current && in_array($current->status, [Delivery::STATUS_OUT, Delivery::STATUS_DELIVERED], true)) {
            abort(422, "Order {$order->order_number} is already out with {$current->rider?->name}.");
        }

        $data = $request->validate([
            'rider_id' => ['required', Rule::exists('riders', 'id')
                ->where('tenant_id', $request->user()->tenant_id)
                ->where(fn ($q) => $q->whereNull('branch_id')->orWhere('branch_id', $request->attributes->get('branch_id')))],
            'dispatch' => ['sometimes', 'in:print,board,both'],
        ]);

        $rider = Rider::with('employee')->findOrFail($data['rider_id']);
        abort_unless(
            $rider->is_active && ($rider->employee?->is_active ?? true),
            422,
            "{$rider->name} is not on duty.",
        );
        if ($order->isOpen()) {
            $this->kitchen->fire(
                $order,
                $request->user()->id,
                broadcast: ($data['dispatch'] ?? $this->defaultDispatch($request)) !== 'print' && $this->hasKitchenBoard($request),
            );
        }

        try {
            $delivery = $deliveries->createFor($order);
            $delivery = $deliveries->assign($delivery, $rider);
            $delivery = $deliveries->dispatch($delivery);
        } catch (RuntimeException $e) {
            abort(422, $e->getMessage());
        }

        return response()->json(['data' => $this->payload($order->refresh())]);
    }

    public function handOver(Request $request, Order $order): JsonResponse
    {
        $this->orders->assertCanAccess($order, $request->user());
        abort_unless(in_array($order->order_type, Order::DISPATCHED_TYPES, true), 422, 'This order type is not dispatched from the till.');
        abort_if($order->status === Order::STATUS_VOIDED, 422, 'A voided order cannot be dispatched.');
        if ($order->status === Order::STATUS_OPEN) {
            abort_unless(in_array($order->order_type, Order::PAY_LATER_TYPES, true), 422, 'Take payment before dispatching the order.');
            abort_unless($order->confirmed_at, 422, 'Send the order to the kitchen before dispatching it.');
        }

        if (! $order->handed_over_at) {
            $order->forceFill(['handed_over_at' => now()])->save();
        }

        return response()->json(['data' => $this->payload($order->refresh())]);
    }

    public function voidItem(Request $request, Order $order, int $item): JsonResponse
    {
        $data = $request->validate([
            'reason' => ['required', 'string', 'max:255'],
        ]);
        $orderItem = $order->items()->findOrFail($item);

        $this->approvals->record(
            Approval::ACTION_VOID_LINE,
            $data['reason'],
            $request->user(),
            $orderItem,
            ['order_id' => $order->id, 'line_total' => (int) $orderItem->line_total],
        );
        $this->orders->voidItem($orderItem, $data['reason']);
        $this->kitchen->voidLine($orderItem, $request->user()->id);

        return response()->json(['data' => $this->payload($order->refresh())]);
    }

    public function voidOrder(Request $request, Order $order): JsonResponse
    {
        $data = $request->validate([
            'reason' => ['required', 'string', 'max:255'],
        ]);

        $order = DB::transaction(function () use ($order, $data, $request) {
            $order = Order::whereKey($order->getKey())->with('customer')->lockForUpdate()->firstOrFail();
            $wasPaid = $order->status === Order::STATUS_COMPLETED;

            // A completed sale is unwound first — journal reversed, stock put
            // back, the tender refunded — exactly as the delivery board does.
            $journalReference = $wasPaid
                ? app(SaleVoidService::class)->reverse(
                    $order,
                    $request->user()->id,
                    "Voided sale #{$order->order_number}: {$data['reason']}",
                    'sale_void',
                )
                : null;

            $this->orders->voidOrder($order, $data['reason'], allowPaid: $wasPaid);

            // Recorded only once the void has gone through, so a refused
            // attempt never shows up as a void in the reports.
            $this->approvals->record(
                Approval::ACTION_VOID_ORDER,
                $data['reason'],
                $request->user(),
                $order,
                ['total' => (int) $order->total, 'was_paid' => $wasPaid, 'journal_reversal' => $journalReference],
            );

            return $order;
        });

        // A voided order should never keep cooking — pull its open tickets.
        $this->kitchen->cancelForOrder($order, $request->user()->id);
        // The table may now be back to merely "seated" (or free of orders).
        $this->tables->refreshStatus($order->diningTable);

        return response()->json(['data' => $this->payload($order->refresh())]);
    }

    public function discount(Request $request, Order $order): JsonResponse
    {
        // The till applies a discount as it is typed, with no reason prompt —
        // who may discount is decided by the pos.register.discount permission
        // on the route. Every change is still recorded against the cashier.
        $data = $request->validate([
            'reason' => ['nullable', 'string', 'max:255'],
            'type' => ['required', 'in:amount,percent'],
            'value' => ['required', 'integer', 'min:0'],
        ]);
        $reason = trim((string) ($data['reason'] ?? '')) ?: 'Discount at the till';

        // Applied first, so a refused discount is never recorded as given.
        $this->orders->applyDiscount($order, $data['type'], $data['value'], $reason);
        $this->approvals->record(
            Approval::ACTION_DISCOUNT,
            $reason,
            $request->user(),
            $order,
            ['type' => $data['type'], 'value' => $data['value']],
        );

        return response()->json(['data' => $this->payload($order->refresh())]);
    }

    public function priceOverride(Request $request, Order $order, int $item): JsonResponse
    {
        $data = $request->validate([
            'reason' => ['required', 'string', 'max:255'],
            'unit_price' => ['required', 'integer', 'min:0'],
        ]);
        $orderItem = $order->items()->findOrFail($item);

        $this->approvals->record(
            Approval::ACTION_PRICE_OVERRIDE,
            $data['reason'],
            $request->user(),
            $orderItem,
            ['from' => (int) $orderItem->unit_price, 'to' => $data['unit_price']],
        );
        $this->orders->overrideLinePrice($orderItem, $data['unit_price']);

        return response()->json(['data' => $this->payload($order->refresh())]);
    }

    public function reprint(Request $request, Order $order): JsonResponse
    {
        $data = $request->validate([
            'reason' => ['required', 'string', 'max:255'],
        ]);
        abort_unless($order->status === Order::STATUS_COMPLETED, 422, 'Only completed orders can be reprinted.');

        // The approval is recorded server-side either way — a reprint is an
        // audited action, and that must not depend on the browser going on to
        // actually open the print dialog.
        $this->approvals->record(
            Approval::ACTION_REPRINT,
            $data['reason'],
            $request->user(),
            $order,
        );

        return response()->json([
            'message' => 'Reprint approved.',
            'receipt' => $this->printing->receiptDirectives($order, reprint: true),
        ]);
    }

    protected function listPayload(Order $o): array
    {
        return [
            'id' => $o->id,
            'order_number' => (int) $o->order_number,
            'order_type' => $o->order_type,
            'status' => $o->status,
            'branch' => $o->branch?->name,
            // kitchen_status is null for a PRINT-ONLY round — it reads the
            // board tickets, and a paper KOT never makes one. confirmed_at is
            // the fact underneath: this order has been fired, whichever route
            // it took. Anything asking "has the kitchen got this?" wants that.
            'kitchen_status' => $this->kitchenStatus($o),
            'confirmed_at' => BusinessDayService::localTime($o->confirmed_at),
            'table_label' => $o->table_label,
            'customer_name' => $o->customer_name,
            'customer_phone' => $o->customer_phone,
            'delivery_address' => $o->deliveryAddressLine(),
            // The run behind a delivery order, so the till can settle a
            // rider's cash for it without first going to the delivery board.
            'delivery' => $o->delivery ? [
                'id' => $o->delivery->id,
                'status' => $o->delivery->status,
                'rider_id' => $o->delivery->rider_id,
                'rider' => $o->delivery->rider?->name,
                'settled_at' => BusinessDayService::localTime($o->delivery->settled_at),
            ] : null,
            // The visit behind a dine-in order, so the till can free the table
            // once the bill is settled.
            'table_session_id' => $o->table_session_id,
            'table_open' => $o->tableSession?->status === TableSession::STATUS_OPEN,
            'cashier' => $o->cashier?->name,
            'items_count' => (int) ($o->items_count ?? 0),
            'subtotal' => (int) $o->subtotal,
            'discount_total' => (int) $o->discount_total,
            'tax_total' => (int) $o->tax_total,
            'total' => (int) $o->total,
            'void_reason' => $o->void_reason,
            'invoice_number' => $o->invoice?->invoice_number,
            'created_at' => BusinessDayService::localTime($o->created_at),
            'completed_at' => BusinessDayService::localTime($o->completed_at),
            'handed_over_at' => BusinessDayService::localTime($o->handed_over_at),
        ];
    }

    protected function payload(Order $order): array
    {
        $dealQty = $order->items
            ->filter(fn ($i) => $i->combo_line_key && ! $i->is_voided)
            ->groupBy('combo_line_key')
            ->map(fn ($parts) => app(\App\Services\ReceiptRenderer::class)->dealQuantity($parts->values()->all()))
            ->all();

        $order->loadMissing([
            'items.modifiers',
            'items.halves',
            'payments.paymentMethod',
            'payments.refunds.paymentMethod',
            'invoice',
            'customer',
            // Who took it and where — the sale's own page has to say, and the
            // till ignores them.
            'cashier',
            'waiter',
            'branch',
        ]);

        // Recomputed rather than stored: splitting inclusive from exclusive tax
        // would otherwise need two more columns, and this is cheap on the lines
        // already loaded.
        $taxSplit = app(\App\Services\BillCalculator::class)
            ->totals($order->items->where('is_voided', false), (int) $order->discount_total, (int) $order->delivery_fee);

        return [
            'id' => $order->id,
            'order_number' => (int) $order->order_number,
            'order_type' => $order->order_type,
            'status' => $order->status,
            'confirmed_at' => BusinessDayService::localTime($order->confirmed_at),
            'created_at' => BusinessDayService::localTime($order->created_at),
            'completed_at' => BusinessDayService::localTime($order->completed_at),
            'voided_at' => BusinessDayService::localTime($order->voided_at),
            'cashier' => $order->cashier?->name,
            'waiter' => $order->waiter?->name,
            'branch' => $order->branch?->name,
            'table_label' => $order->table_label,
            'table_session_id' => $order->table_session_id,
            // The table the visit is actually at, even if the label was lost.
            'table_number' => $order->diningTable?->number,
            'customer_name' => $order->customer_name,
            'customer_phone' => $order->customer_phone,
            'delivery_address' => $order->delivery_address,
            'delivery_address_line' => $order->deliveryAddressLine(),
            'customer_id' => $order->customer_id,
            'customer_address_id' => $order->customer_address_id,
            // Enough for the till to put the attachment back after a resume and
            // to know, before it asks, whether this bill can go on the tab.
            'customer' => $order->customer ? [
                'id' => $order->customer->id,
                'name' => $order->customer->name,
                'phone' => $order->customer->phone,
                'code' => $order->customer->code,
                'credit_limit' => $order->customer->credit_limit === null ? null : (int) $order->customer->credit_limit,
                'current_balance' => $order->customer->balanceForBranch($order->branch_id ? (int) $order->branch_id : null),
                'available_credit' => $order->customer->availableCredit($order->branch_id ? (int) $order->branch_id : null),
                'allows_credit' => $order->customer->allowsCredit(),
            ] : null,
            'notes' => $order->notes,
            'subtotal' => (int) $order->subtotal,
            'discount_total' => (int) $order->discount_total,
            'discount_type' => $order->discount_type,
            'discount_value' => $order->discount_value !== null ? (int) $order->discount_value : null,
            'discount_reason' => $order->discount_reason,
            'tax_total' => (int) $order->tax_total,
            // Split out so the till can label it honestly: an inclusive tax is
            // already inside the prices and must not look like an extra charge,
            // while an exclusive one really is added to what the guest pays.
            'tax_inclusive' => $taxSplit['tax_inclusive'],
            'tax_exclusive' => $taxSplit['tax_exclusive'],
            'rounding_adjustment' => (int) $order->rounding_adjustment,
            'delivery_fee' => (int) $order->delivery_fee,
            'delivery_zone_id' => $this->orders->zoneFor($order)?->id,
            'delivery_zone' => $this->orders->zoneFor($order)?->name,
            'delivery' => $order->delivery ? [
                'id' => $order->delivery->id,
                'status' => $order->delivery->status,
                'rider_id' => $order->delivery->rider_id,
                'rider' => $order->delivery->rider?->name,
                'cod_amount' => (int) $order->delivery->cod_amount,
                'dispatched_at' => BusinessDayService::localTime($order->delivery->dispatched_at),
            ] : null,
            'total' => (int) $order->total,
            'amount_paid' => (int) $order->payments->sum('amount'),
            'void_reason' => $order->void_reason,
            'invoice' => $order->invoice ? [
                'invoice_number' => $order->invoice->invoice_number,
                'total' => (int) $order->invoice->total,
                'issued_at' => BusinessDayService::localTime($order->invoice->issued_at),
            ] : null,
            'items' => $order->items->map(fn($i) => [
                // How many of its deal this line's group is, so the kitchen
                // ticket can print "1 x Shawarma Duo" over its parts.
                'deal_quantity' => $i->combo_line_key ? ($dealQty[$i->combo_line_key] ?? 1) : null,
                'id' => $i->id,
                'name' => $i->name,
                'menu_item_id' => $i->menu_item_id,
                'variant_id' => $i->variant_id,
                'unit_price' => (int) $i->unit_price,
                'tax_rate' => (float) $i->tax_rate,
                'quantity' => (int) $i->quantity,
                'line_discount' => (int) $i->line_discount,
                'line_total' => (int) $i->line_total,
                'is_half_and_half' => $i->is_half_and_half,
                // The till mirrors these back into its cart so a component sold
                // inside a deal keeps its allocated share on the next sync. Drop
                // them and the line is re-priced at the à-la-carte menu price,
                // and the deal quietly costs whatever its parts cost.
                'combo_id' => $i->combo_id,
                'combo_line_key' => $i->combo_line_key,
                // Fired lines are being cooked: the till shows them read-only.
                'fired_at' => BusinessDayService::localTime($i->fired_at),
                'fired_round' => $i->fired_round !== null ? (int) $i->fired_round : null,
                'is_voided' => $i->is_voided,
                'void_reason' => $i->void_reason,
                'notes' => $i->notes,
                'modifiers' => $i->modifiers->map(fn($m) => [
                    'id' => $m->id,
                    'modifier_id' => $m->modifier_id,
                    'name' => $m->name,
                    'price_delta' => (int) $m->price_delta,
                    'quantity' => (int) $m->quantity,
                ])->values(),
                'halves' => $i->halves->map(fn($h) => [
                    'id' => $h->id,
                    'variant_id' => $h->variant_id,
                    'name' => $h->name,
                    'multiplier' => (float) $h->multiplier,
                    'price' => (int) $h->price,
                ])->values(),
            ])->values(),
            'payments' => $order->payments->map(fn($p) => [
                'id' => $p->id,
                'payment_method_id' => $p->payment_method_id,
                'method' => $p->paymentMethod?->name,
                'amount' => (int) $p->amount,
                'tax_attributed' => (int) $p->tax_attributed,
                'tendered' => $p->tendered !== null ? (int) $p->tendered : null,
                'change' => $p->change !== null ? (int) $p->change : null,
                'reference' => $p->reference,
                'refunds' => $p->refunds->map(fn ($r) => [
                    'id' => $r->id,
                    'amount' => (int) $r->amount,
                    'method' => $r->paymentMethod?->name ?: $p->paymentMethod?->name,
                    'reference' => $r->reference,
                    'reason' => $r->reason,
                    'created_at' => BusinessDayService::localTime($r->created_at),
                ])->values(),
            ])->values(),
        ];
    }

    protected function branchScopedExists(Request $request, string $table): \Illuminate\Validation\Rules\Exists
    {
        $branchId = $request->attributes->get('branch_id');
        $rule = Rule::exists($table, 'id')->where('tenant_id', $request->user()->tenant_id);

        if ($table === 'customers') {
            return $rule->where(function ($query) use ($branchId) {
                $query->whereNull('branch_id')
                    ->orWhere('branch_id', $branchId)
                    ->orWhereExists(fn ($membership) => $membership
                        ->selectRaw('1')
                        ->from('customer_branch')
                        ->whereColumn('customer_branch.customer_id', 'customers.id')
                        ->where('customer_branch.branch_id', $branchId));
            });
        }

        if ($table === 'customer_addresses') {
            return $rule->where(function ($query) use ($request, $branchId) {
                $query->whereExists(fn ($customer) => $customer
                    ->selectRaw('1')
                    ->from('customers')
                    ->whereColumn('customers.id', 'customer_addresses.customer_id')
                    ->where('customers.tenant_id', $request->user()->tenant_id)
                    ->where(function ($branch) use ($branchId) {
                        $branch->whereNull('customers.branch_id')
                            ->orWhere('customers.branch_id', $branchId)
                            ->orWhereExists(fn ($membership) => $membership
                                ->selectRaw('1')
                                ->from('customer_branch')
                                ->whereColumn('customer_branch.customer_id', 'customers.id')
                                ->where('customer_branch.branch_id', $branchId));
                    }));
            });
        }

        return $rule->where(fn ($query) => $query
            ->whereNull('branch_id')
            ->orWhere('branch_id', $branchId));
    }
    
    protected function kitchenStatus(Order $o): ?array
    {
        $tickets = $o->relationLoaded('kitchenTickets')
            ? $o->kitchenTickets
            : $o->kitchenTickets()->get();

        $live = $tickets->filter(
            fn(KitchenTicket $t) => $t->display_on_board && $t->status !== KitchenTicket::STATUS_CANCELLED
        );

        if ($live->isEmpty()) {
            return null; // never went to the board (held draft or print-only)
        }

        if ($live->every(fn(KitchenTicket $t) => $t->status === KitchenTicket::STATUS_BUMPED)) {
            $status = 'dispatched';
        } elseif ($live->contains(fn(KitchenTicket $t) => $t->status === KitchenTicket::STATUS_PREPARING)) {
            $status = 'preparing';
        } else {
            $status = 'pending';
        }

        return [
            'status' => $status,
            'tickets' => $live->count(),
            'done' => $live->where('status', KitchenTicket::STATUS_BUMPED)->count(),
        ];
    }

    /**
     * The KDS board is the Kitchen display module: a plan without it never
     * broadcasts, whatever the till asked for.
     */
    protected function hasKitchenBoard(Request $request): bool
    {
        $tenant = $request->attributes->get('tenant');

        return $tenant ? app(\App\Services\FeatureService::class)->allows($tenant, 'kitchen') : false;
    }

    protected function defaultDispatch(Request $request): string
    {
        return $this->pos->forTenant(
            $request->user()->tenant_id,
            $request->attributes->get('branch_id'),
        )['kitchen_dispatch'];
    }
}