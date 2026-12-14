<?php

namespace App\Services;

use App\Models\Supplier;
use App\Models\SupplierTransaction;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * The supplier subledger: what we owe each supplier, and the trail of events
 * that got it there.
 *
 * Direction follows the accounts-payable convention, so a supplier statement
 * reconciles line-for-line against the Accounts Payable control account that
 * LedgerService posts to:
 *
 *   CREDIT -> the debt goes UP   (goods received, a bill, an opening balance)
 *   DEBIT  -> the debt goes DOWN (a payment, a return, a credit note)
 *
 * `suppliers.current_balance` is a cache of the same figure so a list of two
 * hundred suppliers does not have to sum two hundred histories. It is written
 * only here, and rebuild() can always reconstruct it from the rows.
 */
class SupplierLedgerService
{
    /**
     * Append one row to a supplier's statement and move their balance.
     *
     * Runs inside a transaction with the supplier row locked, because
     * balance_after is a running total: two deliveries booked at the same
     * instant would otherwise both read the same "before" balance and one
     * would silently overwrite the other.
     *
     * @param  array{
     *   type:string, event:string, amount:int, transaction_date:string,
     *   branch_id?:int|null, purchase_order_id?:int|null, reference?:string|null,
     *   journal_reference?:string|null, note?:string|null, created_by?:int|null
     * }  $data
     */
    public function record(Supplier $supplier, array $data, ?Model $source = null): SupplierTransaction
    {
        return DB::transaction(function () use ($supplier, $data, $source) {
            $locked = Supplier::whereKey($supplier->getKey())->lockForUpdate()->first();

            $amount = (int) $data['amount'];
            $signed = $data['type'] === SupplierTransaction::TYPE_CREDIT ? $amount : -$amount;
            $balanceAfter = (int) $locked->current_balance + $signed;

            $row = SupplierTransaction::create([
                'branch_id' => $data['branch_id'] ?? null,
                'supplier_id' => $supplier->getKey(),
                'purchase_order_id' => $data['purchase_order_id'] ?? null,
                'type' => $data['type'],
                'event' => $data['event'],
                'amount' => $amount,
                'balance_after' => $balanceAfter,
                'source_type' => $source?->getMorphClass(),
                'source_id' => $source?->getKey(),
                'reference' => $data['reference'] ?? null,
                'journal_reference' => $data['journal_reference'] ?? null,
                'transaction_date' => $data['transaction_date'],
                'note' => $data['note'] ?? null,
                'created_by' => $data['created_by'] ?? null,
            ]);

            $locked->forceFill(['current_balance' => $balanceAfter])->save();
            $supplier->setAttribute('current_balance', $balanceAfter);

            return $row;
        });
    }

    /**
     * Tie a statement row to the journal posting it produced.
     *
     * Written as a second step because the posting needs the row first: how an
     * amount splits between the payable and the prepayment asset depends on the
     * supplier's position before the row, and only the row knows that for
     * certain under concurrent writes.
     */
    public function attachJournal(SupplierTransaction $row, ?string $reference): SupplierTransaction
    {
        if ($reference !== null) {
            $row->forceFill(['journal_reference' => $reference])->save();
        }

        return $row;
    }

    /** The debt goes up — goods received, a bill, an opening balance. */
    public function credit(Supplier $supplier, array $data, ?Model $source = null): SupplierTransaction
    {
        return $this->record($supplier, $data + ['type' => SupplierTransaction::TYPE_CREDIT], $source);
    }

    /** The debt comes down — a payment, a return, a credit note. */
    public function debit(Supplier $supplier, array $data, ?Model $source = null): SupplierTransaction
    {
        return $this->record($supplier, $data + ['type' => SupplierTransaction::TYPE_DEBIT], $source);
    }

    /**
     * What we owe, summed from the rows themselves rather than read off the
     * cached column. Use this when the answer has to be provably right —
     * reconciliation, a statement footer — and current_balance everywhere else.
     */
    public function balance(Supplier $supplier, ?int $branchId = null): int
    {
        $totals = $supplier->transactions()
            ->when($branchId, fn ($q) => $q->where('branch_id', $branchId))
            ->selectRaw("
                COALESCE(SUM(CASE WHEN type = 'credit' THEN amount ELSE 0 END), 0) AS owed,
                COALESCE(SUM(CASE WHEN type = 'debit'  THEN amount ELSE 0 END), 0) AS settled
            ")
            ->first();

        return (int) ($totals->owed ?? 0) - (int) ($totals->settled ?? 0);
    }

    /**
     * A supplier's statement for a period, oldest first, with the running
     * balance recomputed from the opening position — so a filtered window still
     * shows a balance that starts where the period started rather than at zero.
     *
     * @return array{opening:int, closing:int, rows:Collection}
     */
    public function statement(Supplier $supplier, ?string $from = null, ?string $to = null, ?int $branchId = null): array
    {
        $scope = fn ($q) => $q->when($branchId, fn ($qq) => $qq->where('branch_id', $branchId));

        // Everything before the window, collapsed to one number. With no start
        // date there is no "before", so the statement opens at zero — without
        // this guard the unfiltered sum returns the CLOSING balance and every
        // running total comes out doubled.
        $opening = $from === null ? 0 : (int) $supplier->transactions()
            ->tap($scope)
            ->whereDate('transaction_date', '<', $from)
            ->selectRaw("COALESCE(SUM(CASE WHEN type = 'credit' THEN amount ELSE -amount END), 0) AS net")
            ->value('net');

        $rows = $supplier->transactions()
            ->with(['branch:id,name', 'creator:id,name'])
            ->tap($scope)
            ->when($from, fn ($q) => $q->whereDate('transaction_date', '>=', $from))
            ->when($to, fn ($q) => $q->whereDate('transaction_date', '<=', $to))
            ->statementOrder()
            ->get();

        // Recompute rather than trust the stored balance_after: inside a date
        // window the stored figure is the all-time running total, which is the
        // right number for the full ledger and the wrong one for a period.
        $running = $opening;
        $rows->each(function (SupplierTransaction $row) use (&$running) {
            $running += $row->signedAmount();
            $row->setAttribute('running_balance', $running);
        });

        return ['opening' => $opening, 'closing' => $running, 'rows' => $rows];
    }

    /**
     * Rebuild a supplier's running balances from their transactions.
     *
     * The cached column and the stored balance_after are both derived, so a
     * back-dated row or a hand-edited database leaves them stale. This is the
     * repair: replay the statement in order and write both back.
     */
    public function rebuild(Supplier $supplier): int
    {
        return DB::transaction(function () use ($supplier) {
            $running = 0;

            $supplier->transactions()->statementOrder()->get()
                ->each(function (SupplierTransaction $row) use (&$running) {
                    $running += $row->signedAmount();

                    if ((int) $row->balance_after !== $running) {
                        $row->forceFill(['balance_after' => $running])->save();
                    }
                });

            $supplier->forceFill(['current_balance' => $running])->save();

            return $running;
        });
    }

    /**
     * Payables ageing for one supplier, bucketed by how late the debt is.
     *
     * Payments are made against the running balance rather than against a named
     * delivery, so there is no per-document "unpaid" figure to bucket. Instead
     * the deliveries are walked NEWEST FIRST and the balance is consumed as it
     * goes: whatever is left over when the recent deliveries are accounted for
     * is, by definition, the oldest debt still outstanding. That is how a
     * running-account statement ages, and it is what a supplier chasing payment
     * is actually looking at.
     *
     * A supplier in credit (we have paid ahead) ages to nothing.
     *
     * @return array{current:int, d1_30:int, d31_60:int, d61_90:int, d90_plus:int, total:int}
     */
    public function ageing(Supplier $supplier, ?int $branchId = null): array
    {
        $buckets = ['current' => 0, 'd1_30' => 0, 'd31_60' => 0, 'd61_90' => 0, 'd90_plus' => 0, 'total' => 0];

        $outstanding = max(0, $this->balance($supplier, $branchId));

        if ($outstanding === 0) {
            return $buckets;
        }

        $buckets['total'] = $outstanding;
        $remaining = $outstanding;

        $deliveries = $supplier->goodsReceipts()
            ->when($branchId !== null, fn ($q) => $q->where('branch_id', $branchId))
            ->orderByDesc('received_at')->orderByDesc('id')
            ->get(['id', 'total', 'due_date', 'received_at']);

        foreach ($deliveries as $delivery) {
            if ($remaining <= 0) {
                break;
            }

            $slice = min($remaining, (int) $delivery->total);
            $days = $delivery->daysOverdue();

            $buckets[match (true) {
                $days <= 0 => 'current',
                $days <= 30 => 'd1_30',
                $days <= 60 => 'd31_60',
                $days <= 90 => 'd61_90',
                default => 'd90_plus',
            }] += $slice;

            $remaining -= $slice;
        }

        // Anything the deliveries do not explain is an opening balance or an
        // adjustment, which has been on the books the longest.
        if ($remaining > 0) {
            $buckets['d90_plus'] += $remaining;
        }

        return $buckets;
    }
}
