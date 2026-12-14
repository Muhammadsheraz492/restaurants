<?php

namespace App\Services;

use App\Models\CashMovement;
use App\Models\Delivery;
use App\Models\Order;
use App\Models\Payment;
use App\Models\PaymentMethod;
use App\Models\RegisterSession;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Opens, reconciles and closes cashier till sessions (req Phase 4).
 *
 * The drawer is a two-person handshake, not a self-service form:
 *
 *   openFor()  a MANAGER opens a drawer for a named cashier with a set float
 *              → PENDING
 *   verify()   the CASHIER counts what is actually in the drawer and starts
 *              their shift; any difference is recorded as a float variance
 *              → OPEN
 *   declare()  the CASHIER submits a blind end-of-day count. Expected cash is
 *              never returned to them
 *              → AWAITING_CLOSE
 *   close()    a MANAGER sees counted vs expected vs variance and confirms
 *              → CLOSED, immutable
 *
 * Other rules enforced here:
 *  - A cashier holds at most one live session at a time.
 *  - "No order without an open session" — activeFor() returns OPEN only, so a
 *    pending or declared session cannot ring sales.
 *  - Closed sessions are immutable; corrections are new cash_movements rows.
 */
class RegisterSessionService
{
    public function __construct(
        protected BusinessDayService $businessDays,
        protected LedgerService $ledger,
    )
    {
    }

    /**
     * The cashier's session that may ring sales — OPEN only. A pending drawer
     * (float not yet verified) or one already declared for close cannot sell.
     */
    public function activeFor(User $user): ?RegisterSession
    {
        return RegisterSession::where('cashier_id', $user->id)
            ->where('status', RegisterSession::STATUS_OPEN)
            ->latest('opened_at')
            ->first();
    }
    public function takePaymentInto(Order $order, User $payer): RegisterSession
    {
        $session = $this->activeFor($payer);

        if ($session === null) {
            throw ValidationException::withMessages(['order' => 'Open a cash drawer to take payment.']);
        }

        if ((int) $order->register_session_id !== (int) $session->id) {
            $order->forceFill(['register_session_id' => $session->id])->save();
            $order->unsetRelation('registerSession');
        }

        return $session;
    }

    /**
     * The cashier's current session whatever state it is in, so their drawer
     * screen can show "waiting for you to count the float" or "waiting for a
     * manager to close" rather than nothing at all.
     */
    public function liveFor(User $user): ?RegisterSession
    {
        return RegisterSession::where('cashier_id', $user->id)
            ->where('status', '!=', RegisterSession::STATUS_CLOSED)
            ->latest('id')
            ->first();
    }

    /**
     * A manager opens a drawer FOR a cashier with a set float. The session
     * starts PENDING: the cashier has to count the cash before they can sell.
     */
    public function openFor(
        User $cashier,
        User $manager,
        int $openingFloat,
        ?string $terminal = null,
        ?string $notes = null,
        ?int $sourceAccountId = null,
        ?int $branchId = null,
    ): RegisterSession {
        if ($this->liveFor($cashier)) {
            throw ValidationException::withMessages([
                'cashier_id' => $cashier->name.' already has a drawer open. Close it before opening another.',
            ]);
        }
        if ($openingFloat < 0) {
            throw ValidationException::withMessages(['opening_float' => 'Opening float cannot be negative.']);
        }

        // Every drawer open at once is a terminal in use; the plan caps them.
        if ($tenant = \App\Models\Tenant::find($cashier->tenant_id)) {
            $inUse = RegisterSession::where('status', '!=', RegisterSession::STATUS_CLOSED)->count();
            app(\App\Services\FeatureService::class)->assertWithinLimit($tenant, 'max_terminals', $inUse, 'open terminal');
        }

        $branchId ??= $cashier->branch_id ?? $manager->branch_id;

        $businessDate = $this->businessDays
            ->businessDateFor($cashier->tenant_id, $branchId)
            ->toDateString();

        return RegisterSession::create([
            'branch_id' => $branchId,
            'source_account_id' => $sourceAccountId,
            'terminal' => $terminal,
            'cashier_id' => $cashier->id,
            'opened_by' => $manager->id,
            'business_date' => $businessDate,
            'status' => RegisterSession::STATUS_PENDING,
            'opening_float' => $openingFloat,
            'opened_at' => now(),
            'notes' => $notes,
        ]);
    }

    /**
     * The cashier counts the drawer and starts their shift. Whatever they count
     * is what is recorded — a mismatch does not block service, it just lands on
     * the record against the manager who set the float.
     */
    public function verify(
        RegisterSession $session,
        User $cashier,
        int $countedFloat,
        ?string $notes = null,
    ): RegisterSession {
        if (! $session->isPending()) {
            throw ValidationException::withMessages([
                'session' => 'This drawer has already been verified.',
            ]);
        }
        if ($session->cashier_id !== $cashier->id) {
            throw ValidationException::withMessages([
                'session' => 'This drawer was opened for somebody else.',
            ]);
        }
        if ($countedFloat < 0) {
            throw ValidationException::withMessages(['counted_float' => 'Counted float cannot be negative.']);
        }

        $session->update([
            'status' => RegisterSession::STATUS_OPEN,
            'counted_float' => $countedFloat,
            'float_variance' => $countedFloat - (int) $session->opening_float,
            'verified_at' => now(),
            'notes' => $this->appendNote($session, $notes),
        ]);

        // A sourced advance is a genuine transfer out of Cash/Bank as soon as
        // the employee confirms receiving it. An unsourced advance stays off
        // the books until close, where it is reconciled to Cash.
        if ($session->source_account_id && ! $session->opening_journal_reference && $countedFloat > 0) {
            $session->loadMissing('sourceAccount');
            $source = $session->sourceAccount;

            if ($source) {
                $reference = $this->ledger->post([
                    ['account_code' => LedgerService::ACC_PETTY_CASH, 'debit' => $countedFloat, 'description' => 'Petty cash verified'],
                    ['account_code' => $source->code, 'credit' => $countedFloat, 'description' => 'Petty cash issued to '.$cashier->name],
                ], $session->business_date->toDateString(), $session, $cashier->id, $session->branch_id);
                $session->update(['opening_journal_reference' => $reference]);
            }
        }

        return $session->refresh();
    }

    /**
     * The cashier's blind end-of-day count. Expected cash is deliberately NOT
     * computed or returned here — the cashier commits to a number first, and
     * only the manager doing the close sees what it should have been.
     */
    public function declare(
        RegisterSession $session,
        User $cashier,
        int $countedCash,
        ?string $notes = null,
    ): RegisterSession {
        if (! $session->isOpen()) {
            throw ValidationException::withMessages([
                'session' => $session->isPending()
                    ? 'Verify the opening float before closing the shift.'
                    : 'This drawer is not open.',
            ]);
        }
        if ($session->cashier_id !== $cashier->id) {
            throw ValidationException::withMessages([
                'session' => 'This drawer belongs to somebody else.',
            ]);
        }
        if ($countedCash < 0) {
            throw ValidationException::withMessages(['declared_cash' => 'Counted cash cannot be negative.']);
        }

        $session->update([
            'status' => RegisterSession::STATUS_AWAITING_CLOSE,
            'declared_cash' => $countedCash,
            'declared_at' => now(),
            'notes' => $this->appendNote($session, $notes),
        ]);

        return $session->refresh();
    }

    /**
     * A manager verifies the cash and closes the drawer.
     *
     * `$countedCash` is what the manager actually accepts. It defaults to the
     * cashier's declared figure; passing a different number means the manager
     * recounted, and both figures stay on the record.
     *
     * The cashier must have declared first — that is what keeps the count blind.
     */
    public function close(
        RegisterSession $session,
        User $closedBy,
        ?int $countedCash = null,
        ?string $notes = null,
    ): RegisterSession {
        if (! $session->isLive()) {
            throw ValidationException::withMessages(['session' => 'This session is already closed.']);
        }
        if ($session->isPending()) {
            throw ValidationException::withMessages([
                'session' => 'This drawer was never taken up by the cashier. Delete it rather than closing it.',
            ]);
        }

        // Normally the cashier declares first and the manager verifies. But a
        // cashier who goes home without handing in would otherwise leave the
        // drawer un-closeable by anybody — and with it, no way to open them a
        // new one tomorrow. A manager may close an OPEN drawer by counting it
        // themselves; they just have to supply the figure, because there is no
        // declaration to accept.
        $withoutDeclaration = ! $session->isAwaitingClose();

        if ($withoutDeclaration && $countedCash === null) {
            throw ValidationException::withMessages([
                'counted_cash' => 'The cashier has not declared a count, so enter what you counted in the drawer.',
            ]);
        }

        $countedCash ??= (int) $session->declared_cash;

        if ($countedCash < 0) {
            throw ValidationException::withMessages(['counted_cash' => 'Counted cash cannot be negative.']);
        }

        return DB::transaction(function () use ($session, $countedCash, $closedBy, $notes, $withoutDeclaration) {
            $expected = $this->expectedCash($session);

            // Say so on the record: this variance was never confirmed by the
            // person who was holding the cash.
            if ($withoutDeclaration) {
                $notes = trim('Closed by a manager without a cashier declaration. '.(string) $notes);
            }

            $session->update([
                'status' => RegisterSession::STATUS_CLOSED,
                'counted_cash' => $countedCash,
                'expected_cash' => $expected,
                'variance' => $countedCash - $expected,
                'closed_at' => now(),
                'closed_by' => $closedBy->id,
                'notes' => $this->appendNote($session, $notes),
            ]);

            // Cash received during an active petty-cash session is held in
            // Petty Cash. Closing hands the physical count into Cash in Hand.
            // An unsourced advance is kept off the books until close, when
            // both the advance and hand-in are recorded.
            if (! $session->closing_journal_reference) {
                $session->loadMissing('sourceAccount');
                $rows = [];

                if ($session->sourceAccount && $countedCash > 0) {
                    $rows = [
                        ['account_code' => LedgerService::ACC_CASH, 'debit' => $countedCash, 'description' => 'Cash in hand received from '.$session->cashier?->name],
                        ['account_code' => LedgerService::ACC_PETTY_CASH, 'credit' => $countedCash, 'description' => 'Petty cash handed in at close'],
                    ];
                } elseif (! $session->sourceAccount) {
                    $advance = (int) ($session->counted_float ?? $session->opening_float);
                    if ($advance > 0) {
                        $rows[] = ['account_code' => LedgerService::ACC_PETTY_CASH, 'debit' => $advance, 'description' => 'Petty cash advance recorded at close'];
                        $rows[] = ['account_code' => LedgerService::ACC_CASH, 'credit' => $advance, 'description' => 'Unspecified petty cash source'];
                    }
                    if ($countedCash > 0) {
                        $rows[] = ['account_code' => LedgerService::ACC_CASH, 'debit' => $countedCash, 'description' => 'Petty cash returned by '.$session->cashier?->name];
                        $rows[] = ['account_code' => LedgerService::ACC_PETTY_CASH, 'credit' => $countedCash, 'description' => 'Petty cash close'];
                    }
                }

                // What the count found missing (or extra) against what the drawer
                // should hold is a till variance, not Petty Cash: book it to
                // Cash Over & Short so Petty Cash comes back to zero.
                $variance = $countedCash - $expected;
                if ($variance < 0) {
                    $rows[] = ['account_code' => LedgerService::ACC_CASH_OVER_SHORT, 'debit' => -$variance, 'description' => 'Drawer short at close'];
                    $rows[] = ['account_code' => LedgerService::ACC_PETTY_CASH, 'credit' => -$variance, 'description' => 'Drawer short at close'];
                } elseif ($variance > 0) {
                    $rows[] = ['account_code' => LedgerService::ACC_PETTY_CASH, 'debit' => $variance, 'description' => 'Drawer over at close'];
                    $rows[] = ['account_code' => LedgerService::ACC_CASH_OVER_SHORT, 'credit' => $variance, 'description' => 'Drawer over at close'];
                }

                if ($rows) {
                    $reference = $this->ledger->post($rows, $session->business_date->toDateString(), $session, $closedBy->id, $session->branch_id);
                    $session->update(['closing_journal_reference' => $reference]);
                }
            }

            return $session->refresh();
        });
    }

    /**
     * Scrap a drawer that was opened for the wrong cashier, or with the wrong
     * float, before they took it up. Only a PENDING session can go: once the
     * cashier has verified it, the drawer has been in their hands and the shift
     * has to be closed and reconciled rather than made to disappear.
     */
    public function cancel(RegisterSession $session): void
    {
        if (! $session->isPending()) {
            throw ValidationException::withMessages([
                'session' => 'This drawer has already been taken up. Close it instead of deleting it.',
            ]);
        }

        $session->delete();
    }

    /** Append a note to a session without losing what is already there. */
    protected function appendNote(RegisterSession $session, ?string $note): ?string
    {
        if (! $note) {
            return $session->notes;
        }

        return trim(($session->notes ? $session->notes."\n" : '').$note);
    }

    /** Cash that should physically be in the drawer right now. */
    public function expectedCash(RegisterSession $session): int
    {
        $movementNet = (int) $session->movements()->get()
            ->sum(fn (CashMovement $m) => $m->signedAmount());

        $float = $session->counted_float ?? $session->opening_float;

        return (int) $float + $this->cashSales($session) + $movementNet;
    }

    /**
     * Sum of cash tenders on this session's completed orders: the drawer-
     * opening methods, plus cash on delivery. Rider cash is counted from the
     * moment the bill is paid — it is booked to this drawer's petty cash then,
     * and the rider hands it in on return without a separate settlement.
     */
    public function cashSales(RegisterSession $session): int
    {
        return (int) Payment::whereHas('order', fn ($q) => $q
                ->where('register_session_id', $session->id)
                ->whereIn('status', [Order::STATUS_COMPLETED, Order::STATUS_OPEN]))
            ->whereHas('paymentMethod', fn ($q) => $q->where('opens_drawer', true)->orWhere('code', DeliveryService::METHOD_COD))
            ->sum('amount');
    }
    public function handovers(RegisterSession $session): array
    {
        $codMethods = PaymentMethod::where('code', DeliveryService::METHOD_COD)->pluck('id');

        $row = function (Delivery $d, ?RegisterSession $other, ?string $person) use ($codMethods): ?array {
            $amount = (int) Payment::where('order_id', $d->order_id)
                ->whereIn('payment_method_id', $codMethods)
                ->sum('amount');
            if ($amount <= 0) {
                return null;
            }

            return [
                'delivery_id' => $d->id,
                'order_id' => $d->order_id,
                'order_number' => $d->order?->order_number,
                'amount' => $amount,
                'person' => $person,
                'drawer_id' => $other?->id,
                'settled_at' => BusinessDayService::localTime($d->settled_at),
            ];
        };

        $collect = Delivery::with(['order', 'settler', 'settledSession'])
            ->whereNotNull('settled_session_id')
            ->where('settled_session_id', '!=', $session->id)
            ->whereHas('order', fn ($q) => $q->where('register_session_id', $session->id))
            ->get()
            ->map(fn (Delivery $d) => $row($d, $d->settledSession, $d->settler?->name))
            ->filter()->values();

        $handOver = Delivery::with(['order.registerSession.cashier'])
            ->where('settled_session_id', $session->id)
            ->whereHas('order', fn ($q) => $q->whereNotNull('register_session_id')->where('register_session_id', '!=', $session->id))
            ->get()
            ->map(fn (Delivery $d) => $row($d, $d->order?->registerSession, $d->order?->registerSession?->cashier?->name))
            ->filter()->values();

        return [
            'collect' => $collect->all(),
            'hand_over' => $handOver->all(),
            'collect_total' => (int) $collect->sum('amount'),
            'hand_over_total' => (int) $handOver->sum('amount'),
        ];
    }

    /**
     * Structured X/Z report data. `type` is 'X' for a mid-shift snapshot of an
     * open session, or 'Z' for the final close report. For an OPEN session
     * expected/variance are computed live; for a CLOSED one the stored close
     * figures are used, so the Z-report is immutable.
     *
     * @return array<string, mixed>
     */
    /**
     * The ORDERS block of the X/Z report, built so its lines add up:
     * gross − discounts = net, + tax added on top + delivery fees ± rounding =
     * total collected. Tax already inside prices does not add to the bill, so
     * it is reported apart ("included") rather than in the sum.
     *
     * @return array<string, int>
     */
    protected function orderLines(?object $agg, int $voided): array
    {
        $gross = (int) ($agg->subtotal ?? 0);
        $discount = (int) ($agg->discount ?? 0);
        $fees = (int) ($agg->fees ?? 0);
        $rounding = (int) ($agg->rounding ?? 0);
        $total = (int) ($agg->total ?? 0);
        $tax = (int) ($agg->tax ?? 0);
        $taxAdded = $total - ($gross - $discount) - $fees - $rounding;

        return [
            'count' => (int) ($agg->orders ?? 0),
            'voided' => $voided,
            'gross' => $gross,
            'discount' => $discount,
            'net' => $gross - $discount,
            'tax_added' => $taxAdded,
            'tax_included' => max(0, $tax - $taxAdded),
            'delivery_fees' => $fees,
            'rounding' => $rounding,
            'total' => $total,
            // Kept for anything still reading the old keys.
            'subtotal' => $gross,
            'tax' => $tax,
        ];
    }

    public function summary(RegisterSession $session, string $type = 'X'): array
    {
        $session->loadMissing(['cashier', 'closer', 'branch']);

        // Sales by tender across this session's completed orders.
        $byMethod = Payment::whereHas('order', fn ($q) => $q
                ->where('register_session_id', $session->id)
                ->where('status', Order::STATUS_COMPLETED))
            ->selectRaw('payment_method_id, SUM(amount) as amount, SUM(tax_attributed) as tax, COUNT(*) as count')
            ->groupBy('payment_method_id')
            ->get();

        $methodNames = PaymentMethod::pluck('name', 'id');
        $drawerMethods = PaymentMethod::where('opens_drawer', true)->orWhere('code', DeliveryService::METHOD_COD)->pluck('id')->all();

        $tenders = $byMethod->map(fn ($r) => [
            'payment_method_id' => $r->payment_method_id,
            'method' => $methodNames[$r->payment_method_id] ?? 'Unknown',
            'is_cash' => in_array($r->payment_method_id, $drawerMethods, true),
            'amount' => (int) $r->amount,
            'tax' => (int) $r->tax,
            'count' => (int) $r->count,
        ])->values();

        // Order-level aggregates over completed orders.
        $orderAgg = Order::where('register_session_id', $session->id)
            ->where('status', Order::STATUS_COMPLETED)
            ->selectRaw('COUNT(*) as orders, SUM(subtotal) as subtotal, SUM(discount_total) as discount, SUM(tax_total) as tax, SUM(delivery_fee) as fees, SUM(rounding_adjustment) as rounding, SUM(total) as total')
            ->first();

        $voidedOrders = Order::where('register_session_id', $session->id)
            ->where('status', Order::STATUS_VOIDED)
            ->count();

        // Cash movements grouped by type.
        $moves = $session->movements()->get();
        $movementsByType = $moves->groupBy('type')->map(fn ($group, $t) => [
            'type' => $t,
            'direction' => CashMovement::directionFor($t),
            'amount' => (int) $group->sum('amount'),
            'count' => $group->count(),
        ])->values();
        $cashIn = (int) $moves->where('direction', CashMovement::DIRECTION_IN)->sum('amount');
        $cashOut = (int) $moves->where('direction', CashMovement::DIRECTION_OUT)->sum('amount');

        $cashSales = $this->cashSales($session);
        // The float the drawer actually started with is the COUNTED one — the
        // same figure expectedCash() builds on — so the reconciliation lines
        // add up on paper. What was issued stays on the report beside it.
        $issuedFloat = (int) $session->opening_float;
        $openingFloat = (int) ($session->counted_float ?? $session->opening_float);

        // Open session => compute live; closed => use the immutable snapshot.
        if ($session->isOpen()) {
            $expected = $this->expectedCash($session);
            $counted = null;
            $variance = null;
        } else {
            $expected = (int) $session->expected_cash;
            $counted = $session->counted_cash !== null ? (int) $session->counted_cash : null;
            $variance = $session->variance !== null ? (int) $session->variance : null;
        }

        return [
            'report_type' => $type, // 'X' | 'Z'
            'session' => [
                'id' => $session->id,
                'status' => $session->status,
                'terminal' => $session->terminal,
                'business_date' => optional($session->business_date)->toDateString(),
                'cashier' => $session->cashier?->name,
                'closed_by' => $session->closer?->name,
                'branch' => $session->branch?->name,
                'opened_at' => BusinessDayService::localTime($session->opened_at),
                'closed_at' => BusinessDayService::localTime($session->closed_at),
            ],
            'orders' => $this->orderLines($orderAgg, $voidedOrders),
            'tenders' => $tenders,
            'movements' => $movementsByType,
            'handovers' => $this->handovers($session),
            'cash' => [
                'opening_float' => $openingFloat,
                'issued_float' => $issuedFloat,
                'float_variance' => $openingFloat - $issuedFloat,
                'cash_sales' => $cashSales,
                'cash_in' => $cashIn,
                'cash_out' => $cashOut,
                'expected' => $expected,
                'counted' => $counted,
                'variance' => $variance,
            ],
        ];
    }
}