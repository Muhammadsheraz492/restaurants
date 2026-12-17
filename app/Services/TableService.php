<?php

namespace App\Services;

use App\Models\DiningTable;
use App\Models\Order;
use App\Models\TableSession;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/**
 * The waiter flow: seat → order → kitchen → bill → settle.
 *
 * A table's `status` column is a denormalised mirror of its live session so the
 * floor plan renders from one query; this service is the only writer of it, and
 * refreshStatus() re-derives it from the truth (open session + its orders).
 */
class TableService
{
    public function __construct(
        protected BusinessDayService $businessDays,
    ) {
    }

    /**
     * Seat guests at a free table and open the visit.
     *
     * @param  array{covers?:int, waiter_id?:int|null, notes?:string|null, opened_by?:int|null}  $data
     */
    public function seat(DiningTable $table, array $data = []): TableSession
    {
        if (! $table->isFree() || $table->openSession()->exists()) {
            throw new RuntimeException("Table {$table->number} is already occupied.");
        }

        if (! $table->is_active) {
            throw new RuntimeException("Table {$table->number} is out of service.");
        }

        return DB::transaction(function () use ($table, $data) {
            $covers = max(1, (int) ($data['covers'] ?? 1));

            $session = TableSession::create([
                'branch_id' => $table->branch_id,
                'dining_table_id' => $table->id,
                'waiter_id' => $data['waiter_id'] ?? $data['opened_by'] ?? null,
                'opened_by' => $data['opened_by'] ?? null,
                'covers' => $covers,
                'status' => TableSession::STATUS_OPEN,
                'business_date' => $this->businessDays
                    ->businessDateFor($table->tenant_id, $table->branch_id)
                    ->toDateString(),
                'seated_at' => now(),
                'notes' => $data['notes'] ?? null,
            ]);

            $table->update(['status' => DiningTable::STATUS_SEATED]);

            return $session->fresh(['diningTable', 'waiter']);
        });
    }

    /**
     * Move a visit to a different table — the guests changed seats. Both the
     * old and new table statuses are re-derived. Approval-logged by the caller.
     */
    public function transferTable(TableSession $session, DiningTable $target): TableSession
    {
        $this->assertOpen($session);

        if ((int) $target->id === (int) $session->dining_table_id) {
            throw new RuntimeException('That visit is already at this table.');
        }

        if (! $target->isFree() || $target->openSession()->exists()) {
            throw new RuntimeException("Table {$target->number} is already occupied.");
        }

        return DB::transaction(function () use ($session, $target) {
            $from = $session->diningTable;

            $session->update(['dining_table_id' => $target->id]);
            // Orders follow the guests so the bill and the KDS ticket show the
            // table they are actually sitting at.
            $session->orders()->update(['dining_table_id' => $target->id, 'table_label' => $target->number]);

            $this->refreshStatus($target->fresh());
            if ($from) {
                $this->refreshStatus($from->fresh());
            }

            return $session->fresh(['diningTable', 'waiter']);
        });
    }

    /** Hand a table to another waiter. Approval-logged by the caller. */
    public function transferWaiter(TableSession $session, User $waiter): TableSession
    {
        $this->assertOpen($session);

        $session->update(['waiter_id' => $waiter->id]);
        $session->orders()->update(['waiter_id' => $waiter->id]);

        return $session->fresh(['diningTable', 'waiter']);
    }

    /**
     * Merge one visit into another — two tables pushed together, one bill. The
     * absorbed session's orders move across, it is closed and stamped with
     * merged_into_id, and its table is freed.
     */
    public function merge(TableSession $source, TableSession $target): TableSession
    {
        $this->assertOpen($source);
        $this->assertOpen($target);

        if ((int) $source->id === (int) $target->id) {
            throw new RuntimeException('A table cannot be merged into itself.');
        }

        return DB::transaction(function () use ($source, $target) {
            $source->orders()->update([
                'table_session_id' => $target->id,
                'dining_table_id' => $target->dining_table_id,
                'table_label' => $target->diningTable?->number,
            ]);

            $target->update(['covers' => (int) $target->covers + (int) $source->covers]);

            $source->update([
                'status' => TableSession::STATUS_CLOSED,
                'closed_at' => now(),
                'merged_into_id' => $target->id,
            ]);

            $sourceTable = $source->diningTable;
            if ($sourceTable) {
                $sourceTable->update(['status' => DiningTable::STATUS_FREE]);
            }

            $this->refreshStatus($target->diningTable?->fresh());

            return $target->fresh(['diningTable', 'waiter']);
        });
    }

    /**
     * Close a visit and free the table. Refuses while money is still owed —
     * an unpaid open order means the guests have not settled.
     */
    public function close(TableSession $session, ?int $userId = null): TableSession
    {
        $this->assertOpen($session);

        // An open bill with nothing on it and nothing paid owes nothing: the
        // table was opened and no order was taken. Void it as the table is
        // freed, instead of refusing with "still has an unpaid order".
        $empty = $session->orders()
            ->where('status', Order::STATUS_OPEN)
            ->whereDoesntHave('items', fn ($i) => $i->where('is_voided', false))
            ->whereDoesntHave('payments')
            ->get();
        foreach ($empty as $order) {
            app(OrderService::class)->voidOrder($order, 'Empty bill; table freed with nothing ordered.');
        }

        $unsettled = $session->orders()
            ->whereIn('status', [Order::STATUS_OPEN])
            ->count();

        if ($unsettled > 0) {
            throw new RuntimeException('This table still has an unpaid order — settle or void it first.');
        }

        return DB::transaction(function () use ($session, $userId) {
            $session->update([
                'status' => TableSession::STATUS_CLOSED,
                'closed_at' => now(),
                'closed_by' => $userId,
            ]);

            $table = $session->diningTable;
            if ($table) {
                $table->update(['status' => DiningTable::STATUS_FREE]);
            }

            return $session->fresh(['diningTable', 'waiter']);
        });
    }

    /**
     * Re-derive a table's colour on the plan from what is actually happening:
     * no open visit → free; visit with a completed bill → billed; visit whose
     * order has reached the kitchen → ordered; otherwise just seated.
     */
    public function refreshStatus(?DiningTable $table): void
    {
        if (! $table) {
            return;
        }

        $session = $table->openSession()->with('orders')->first();

        if (! $session) {
            $table->update(['status' => DiningTable::STATUS_FREE]);

            return;
        }

        $orders = $session->orders->where('status', '!=', Order::STATUS_VOIDED);

        $status = match (true) {
            $orders->isEmpty() => DiningTable::STATUS_SEATED,
            $orders->every(fn (Order $o) => $o->status !== Order::STATUS_OPEN) => DiningTable::STATUS_BILLED,
            $orders->contains(fn (Order $o) => $o->confirmed_at !== null) => DiningTable::STATUS_ORDERED,
            default => DiningTable::STATUS_SEATED,
        };

        $table->update(['status' => $status]);
    }

    protected function assertOpen(TableSession $session): void
    {
        if (! $session->isOpen()) {
            throw new RuntimeException('That table visit is already closed.');
        }
    }
}
