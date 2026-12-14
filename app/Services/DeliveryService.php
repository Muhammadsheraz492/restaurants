<?php

namespace App\Services;

use App\Models\CashMovement;
use App\Models\Delivery;
use App\Models\Order;
use App\Models\PaymentMethod;
use App\Models\RegisterSession;
use App\Models\Rider;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/**
 * Delivery runs and rider cash (req Phase 9).
 *
 * A rider carries a float and collects cash on delivery; settling files that
 * cash into the cashier's OPEN REGISTER SESSION as a `cash_in` movement, so
 * the drawer's expected cash — and therefore the blind close — accounts for
 * money that came in through the door rather than over the counter.
 */
class DeliveryService
{
    /** Tender code for money a rider collects at the door. */
    public const METHOD_COD = 'cod';

    public function __construct(
        protected BusinessDayService $businessDays,
        protected CashMovementService $cash,
        protected CheckoutService $checkout,
        protected LoyaltyService $loyalty,
        protected CustomerService $customers,
        protected FiscalService $fiscal,
        protected CommissionService $commissions,
    ) {
    }

    /** Create the run for a delivery order. Idempotent per order. */
    public function createFor(Order $order, array $data = []): Delivery
    {
        $existing = Delivery::where('order_id', $order->id)->first();

        if ($existing) {
            return $this->syncCodAmount($existing, $order);
        }

        $address = $order->customerAddress;

        return Delivery::create([
            'branch_id' => $order->branch_id,
            'order_id' => $order->id,
            // The zone the till picked, else the address's, else what the caller says.
            'delivery_zone_id' => $order->delivery_zone_id ?? $address?->delivery_zone_id ?? ($data['delivery_zone_id'] ?? null),
            'customer_address_id' => $address?->id,
            'status' => Delivery::STATUS_PENDING,
            'business_date' => $this->businessDays
                ->businessDateFor($order->tenant_id, $order->branch_id)
                ->toDateString(),
            'cod_amount' => $this->cashToCollect($order),
            'notes' => $data['notes'] ?? null,
        ]);
    }

    /**
     * What the rider has to bring back. Only an open COD bill is collected
     * through the rider-settlement flow. Once the order is paid, nothing is
     * due from the rider regardless of the tender used.
     */
    public function cashToCollect(Order $order): int
    {
        if (! $order->isOpen()) {
            return 0;
        }

        return (int) $order->total;
    }

    /**
     * Keep the amount shown/settled on the delivery run aligned with its
     * order. The delivery row stores a snapshot so rider settlement remains
     * auditable, but an open order can still be edited before handover.
     */
    public function syncCodAmount(Delivery $delivery, Order $order): Delivery
    {
        $amount = $this->cashToCollect($order);

        if ((int) $delivery->cod_amount !== $amount) {
            $delivery->update(['cod_amount' => $amount]);
        }

        return $delivery;
    }

    public function assign(Delivery $delivery, Rider $rider): Delivery
    {
        $this->assertOpen($delivery);
        $rider->loadMissing('employee');

        if (! $rider->is_active || ($rider->employee && ! $rider->employee->is_active)) {
            throw new RuntimeException("{$rider->name} is not on duty.");
        }

        // Reassigning an order already on the road must not pull it back to
        // the assigned queue. Keep its dispatch clock and status intact.
        $status = $delivery->status === Delivery::STATUS_OUT
            ? Delivery::STATUS_OUT
            : Delivery::STATUS_ASSIGNED;

        $delivery->update([
            'rider_id' => $rider->id,
            'status' => $status,
            'assigned_at' => now(),
        ]);

        // Assignment can happen from the delivery board after the till has
        // changed the order. Refresh the cached cash amount as part of that
        // same action so the board and settlement dialog agree immediately.
        $delivery->loadMissing('order');
        if ($delivery->order) {
            $this->syncCodAmount($delivery, $delivery->order);
        }

        return $delivery->fresh(['rider', 'zone']);
    }

    /** Out the door — this starts the clock the delivery-time report reads. */
    protected function markHandedOver(Delivery $delivery): void
    {
        $delivery->order()->whereNull('handed_over_at')->update(['handed_over_at' => now()]);
    }

    public function dispatch(Delivery $delivery): Delivery
    {
        $this->assertOpen($delivery);

        if (! $delivery->rider_id) {
            throw new RuntimeException('Assign a rider before dispatching.');
        }

        $rider = $delivery->rider()->with('employee')->first();
        if (! $rider || ! $rider->is_active || ($rider->employee && ! $rider->employee->is_active)) {
            throw new RuntimeException('The assigned rider is not on duty.');
        }

        $delivery->update([
            'status' => Delivery::STATUS_OUT,
            'dispatched_at' => $delivery->dispatched_at ?? now(),
        ]);

        return $delivery->fresh(['rider', 'zone']);
    }

    /**
     * Delivered. Any cash collected is added to what the rider is holding
     * until it is settled at the till.
     */
    public function deliver(Delivery $delivery, int $collected = 0): Delivery
    {
        $this->assertOpen($delivery);

        if ($collected < 0) {
            throw new RuntimeException('Collected cash cannot be negative.');
        }

        $delivery->load('order');
        if ($delivery->order?->isOpen()) {
            $due = max(0, (int) $delivery->order->total - (int) $delivery->order->payments()->sum('amount'));
            if ($collected !== $due) {
                throw new RuntimeException(
                    "Collected cash ({$collected}) must match the COD amount still due ({$due}).",
                );
            }
        }

        $delivery->update([
            'status' => Delivery::STATUS_DELIVERED,
            'delivered_at' => now(),
            'collected_amount' => $collected,
        ]);

        // Cash on delivery: the bill was open while the food was on the road.
        // The exact cash has been verified, so now that it is in the customer's
        // hands the sale is real — settle the order so food, delivery charge,
        // tax and cost of sales all reach the books.
        if ($delivery->order && $delivery->order->isOpen() && $collected > 0) {
            $this->settleCashOnDelivery($delivery->order);
            $delivery->load('order');
        }

        // A paid bill's cash is already the drawer's: the `cod` tender counts
        // toward expected cash from the moment it is charged, and the rider
        // hands it in on return. Nothing is left to settle, so the run closes
        // out here. Only a run whose order somehow stayed unpaid leaves the
        // rider holding money the board still has to settle.
        if ($delivery->order && ! $delivery->order->isOpen()) {
            $delivery->update(['settled_at' => now()]);
            $this->markHandedOver($delivery);
        } elseif ($collected > 0 && $delivery->rider) {
            $delivery->rider->increment('float_amount', $collected);
        }

        // The run is done, so the rider has earned whatever their salary
        // structure pays per delivery.
        $this->commissions->forDelivery($delivery);

        return $delivery->fresh(['rider', 'zone', 'order']);
    }

    /**
     * Complete an open delivery order as paid in full on the `cod` tender.
     * It counts as drawer cash like a counter sale — the rider brings it in.
     */
    public function settleCashOnDelivery(Order $order): Order
    {
        $method = PaymentMethod::firstOrCreate(
            ['tenant_id' => $order->tenant_id, 'code' => self::METHOD_COD],
            ['name' => 'Cash on delivery', 'opens_drawer' => false, 'is_active' => true, 'sort_order' => 4],
        );

        $due = (int) $order->total - (int) $order->payments()->sum('amount');
        if ($due <= 0) {
            return $order;
        }

        $order = $this->checkout->pay($order, [[
            'payment_method_id' => $method->id,
            'amount' => $due,
        ]], $order->cashier_id);

        // The same aftercare a till payment gets: points, history, fiscal.
        if ($order->customer) {
            $this->loyalty->earn($order, $order->customer);
            $this->customers->recordOrder($order->customer, $order);
        }
        $this->fiscal->queueFor($order);

        return $order;
    }

    public function fail(Delivery $delivery, string $reason): Delivery
    {
        $this->assertOpen($delivery);

        $delivery->update([
            'status' => Delivery::STATUS_FAILED,
            'failure_reason' => $reason,
        ]);

        // Nothing was delivered, so nothing was earned. Any pending row is
        // withdrawn; one already paid out stays.
        $this->commissions->cancelFor($delivery);

        return $delivery->fresh();
    }

    /** Cash attributed to one rider run for a cash handover. */
    public function settlementAmount(Delivery $delivery): int
    {
        // Once an order is paid, the delivery snapshot may be stale. Paid
        // orders remain selectable so the cashier can close the run, but add
        // zero cash to the handover total.
        if ($delivery->order) {
            return $this->cashToCollect($delivery->order);
        }

        $collected = (int) $delivery->collected_amount;

        return $collected > 0 ? $collected : max(0, (int) $delivery->cod_amount);
    }

    /**
     * Settle selected rider runs into the till. Writes ONE
     * `cash_in` movement for the cash-bearing completed orders, and clears that
     * much from what the rider is holding. A run may be assigned, on the road,
     * or delivered: the cashier's handover is a verification step. Unpaid COD
     * orders are completed through the normal COD checkout so their sale is
     * posted exactly once; paid orders never receive a duplicate payment.
     * Selected runs are also marked delivered because the board no longer has
     * a manual Delivered action.
     *
     * @param  \Illuminate\Support\Collection<int, Delivery>|array<int, Delivery>  $deliveries
     */
    public function settle(Rider $rider, $deliveries, RegisterSession $session, User $by): ?CashMovement
    {
        $deliveries = collect($deliveries);

        $selected = $deliveries->filter(function (Delivery $d) {
            if (! in_array($d->status, [Delivery::STATUS_ASSIGNED, Delivery::STATUS_OUT, Delivery::STATUS_DELIVERED], true)) {
                return false;
            }

            return $d->settled_at === null
                || in_array($d->status, [Delivery::STATUS_ASSIGNED, Delivery::STATUS_OUT], true)
                || ($d->status === Delivery::STATUS_DELIVERED && $d->order?->isOpen());
        });

        if ($selected->isEmpty()) {
            throw new RuntimeException('There is nothing to settle for this rider.');
        }

        $cashBearing = $selected->filter(
            fn (Delivery $delivery) => $delivery->settled_at === null
                && ! $delivery->order?->isOpen()
                && $this->settlementAmount($delivery) > 0,
        );
        $total = (int) $cashBearing->sum(fn (Delivery $delivery) => $this->settlementAmount($delivery));

        return DB::transaction(function () use ($rider, $selected, $session, $by, $total) {
            $movement = $total > 0
                ? $this->cash->record(
                    $session,
                    CashMovement::TYPE_CASH_IN,
                    $total,
                    $by,
                    'rider_settlement',
                    "Rider settlement — {$rider->name} ({$selected->count()} delivery/ies)",
                )
                : null;

            foreach ($selected as $delivery) {
                // A COD order that was still open must be posted as a normal
                // cash-on-delivery sale. This is deliberately independent of
                // the verification input and cannot double-pay an already paid
                // order.
                if ($delivery->order?->isOpen() && $this->settlementAmount($delivery) > 0) {
                    $this->settleCashOnDelivery($delivery->order->fresh());
                }

                $delivery->update([
                    'status' => Delivery::STATUS_DELIVERED,
                    'delivered_at' => $delivery->delivered_at ?? now(),
                    'settled_at' => $delivery->settled_at ?? now(),
                    'settled_by' => $delivery->settled_by ?? $by->id,
                    'settled_session_id' => $delivery->settled_session_id ?? $session->id,
                    'cash_movement_id' => $delivery->cash_movement_id ?? $movement?->id,
                ]);
                $this->markHandedOver($delivery);

                // Settling is the OTHER way a run becomes delivered — a rider
                // who hands the cash in never touches the deliver button. The
                // same run earns the same commission either way: recording it
                // twice updates the one row rather than paying twice.
                $this->commissions->forDelivery($delivery);
            }

            // The rider hands the cash over, so it leaves their float.
            if ($total > 0) {
                $rider->update(['float_amount' => max(0, (int) $rider->float_amount - $total)]);
            }

            return $movement;
        });
    }

    /**
     * What a rider is carrying right now: float, runs out, and cash due.
     *
     * "Cash with rider" is money the till has not seen yet — every run of
     * theirs that is on the road, or delivered but not handed over. It is
     * priced with settlementAmount(), the same rule the settlement dialog
     * totals, so the figure on the rider list always matches what the cashier
     * is then asked to receive.
     *
     * It used to count only `collected_amount` on delivered, still-open runs.
     * A COD delivery posts its sale the moment it is marked delivered, which
     * closes the order, so that filter could never match and the column read
     * zero for every rider.
     */
    public function riderSummary(Rider $rider): array
    {
        $deliveries = Delivery::with('order')->where('rider_id', $rider->id)->get();

        $out = $deliveries->whereIn('status', [Delivery::STATUS_ASSIGNED, Delivery::STATUS_OUT]);
        $unsettled = $deliveries->filter(
            fn (Delivery $d) => $d->settled_at === null && $d->status === Delivery::STATUS_DELIVERED
        );

        $onRoad = (int) $out->sum(fn (Delivery $d) => $this->settlementAmount($d));
        $toSettle = (int) $unsettled->sum(fn (Delivery $d) => $this->settlementAmount($d));

        return [
            'rider_id' => $rider->id,
            'rider' => $rider->name,
            'float' => (int) $rider->float_amount,
            'orders_out' => $out->count(),
            // Split so a screen can say whether the money is still on the road
            // or already back in the rider's pocket waiting on the cashier.
            'cash_on_road' => $onRoad,
            'cash_to_settle' => $toSettle,
            'cash_collected' => $onRoad + $toSettle,
            'cod_expected' => $onRoad + $toSettle,
            'deliveries_awaiting_settlement' => $unsettled->count(),
        ];
    }

    protected function assertOpen(Delivery $delivery): void
    {
        if (in_array($delivery->status, [Delivery::STATUS_DELIVERED, Delivery::STATUS_FAILED], true)
            && $delivery->settled_at !== null) {
            throw new RuntimeException('This delivery is already settled.');
        }
    }
}