<?php

namespace App\Services;

use App\Models\Customer;
use App\Models\CustomerTransaction;
use App\Models\Scopes\BranchScope;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * The customer subledger: what each customer owes the restaurant, and the
 * trail of events that got it there.
 *
 * Direction follows the accounts-RECEIVABLE convention — the mirror of the
 * supplier ledger's — so a customer statement reconciles line-for-line against
 * the Accounts Receivable control account that LedgerService posts to:
 *
 *   DEBIT  -> the debt goes UP   (a sale on account, an opening balance)
 *   CREDIT -> the debt goes DOWN (a receipt, a refund, a write-off)
 *
 * `customers.current_balance` is a cache of the same figure so a list of two
 * thousand customers does not have to sum two thousand histories. It is written
 * only here, and rebuild() can always reconstruct it from the rows.
 */
class CustomerLedgerService
{
    /**
     * Append one row to a customer's statement and move their balance.
     *
     * Runs inside a transaction with the customer row locked, because
     * balance_after is a running total: two tabs closed at the same instant
     * would otherwise both read the same "before" balance and one would
     * silently overwrite the other.
     *
     * @param  array{
     *   type:string, event:string, amount:int, transaction_date:string,
     *   branch_id?:int|null, order_id?:string|null, reference?:string|null,
     *   journal_reference?:string|null, note?:string|null, created_by?:int|null
     * }  $data
     */
    public function record(Customer $customer, array $data, ?Model $source = null): CustomerTransaction
    {
        return DB::transaction(function () use ($customer, $data, $source) {
            $locked = Customer::withoutGlobalScopes()->whereKey($customer->getKey())->lockForUpdate()->first();

            $amount = (int) $data['amount'];
            $signed = $data['type'] === CustomerTransaction::TYPE_DEBIT ? $amount : -$amount;
            $branchId = array_key_exists('branch_id', $data) && $data['branch_id'] !== null
                ? (int) $data['branch_id']
                : null;
            $balanceAfter = $this->balanceForCustomerId($locked->id, $branchId) + $signed;

            $row = CustomerTransaction::create([
                'branch_id' => $data['branch_id'] ?? null,
                'customer_id' => $customer->getKey(),
                'order_id' => $data['order_id'] ?? null,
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

            // The cached column is the tenant-wide source-of-truth cache. It
            // must not become branch-specific merely because the writer is
            // currently looking at one branch.
            $globalBalance = $this->allTimeBalanceForCustomerId($locked->id);
            $locked->forceFill(['current_balance' => $globalBalance])->save();
            $customer->setAttribute('current_balance', $globalBalance);

            return $row;
        });
    }

    /**
     * Tie a statement row to the journal posting it produced.
     *
     * Written as a second step because the posting needs the row first: how a
     * receipt splits between the receivable and the deposit liability depends
     * on the customer's position before the row, and only the row knows that
     * for certain under concurrent writes.
     */
    public function attachJournal(CustomerTransaction $row, ?string $reference): CustomerTransaction
    {
        if ($reference !== null) {
            $row->forceFill(['journal_reference' => $reference])->save();
        }

        return $row;
    }

    /** The debt goes up — a sale on account, an opening balance. */
    public function debit(Customer $customer, array $data, ?Model $source = null): CustomerTransaction
    {
        return $this->record($customer, $data + ['type' => CustomerTransaction::TYPE_DEBIT], $source);
    }

    /** The debt comes down — a receipt, a refund, a write-off. */
    public function credit(Customer $customer, array $data, ?Model $source = null): CustomerTransaction
    {
        return $this->record($customer, $data + ['type' => CustomerTransaction::TYPE_CREDIT], $source);
    }

    /**
     * What they owe, summed from the rows themselves rather than read off the
     * cached column. Use this when the answer has to be provably right —
     * reconciliation, a statement footer — and current_balance everywhere else.
     */
    public function balance(Customer $customer, ?int $branchId = null): int
    {
        return $this->balanceForCustomerId($customer->getKey(), $branchId);
    }

    /**
     * A customer's statement for a period, oldest first, with the running
     * balance recomputed from the opening position — so a filtered window still
     * shows a balance that starts where the period started rather than at zero.
     *
     * @return array{opening:int, closing:int, rows:Collection}
     */
    public function statement(Customer $customer, ?string $from = null, ?string $to = null, ?int $branchId = null): array
    {
        $contextBranchIds = $branchId !== null
            ? collect([(int) $branchId])
            : auth()->user()?->branchIdsForCurrentContext();

        $scope = fn ($q) => $q->withoutGlobalScope(BranchScope::class)
            ->when($contextBranchIds !== null, fn ($qq) => $qq->where(function ($branchQuery) use ($contextBranchIds) {
                $branchQuery->whereIn('branch_id', $contextBranchIds->all())->orWhereNull('branch_id');
            }));

        // Everything before the window, collapsed to one number. With no start
        // date there is no "before", so the statement opens at zero — without
        // this guard the unfiltered sum returns the CLOSING balance and every
        // running total comes out doubled.
        $opening = $from === null ? 0 : (int) $customer->transactions()
            ->tap($scope)
            ->whereDate('transaction_date', '<', $from)
            ->selectRaw("COALESCE(SUM(CASE WHEN type = 'debit' THEN amount ELSE -amount END), 0) AS net")
            ->value('net');

        $rows = $customer->transactions()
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
        $rows->each(function (CustomerTransaction $row) use (&$running) {
            $running += $row->signedAmount();
            $row->setAttribute('running_balance', $running);
        });

        return ['opening' => $opening, 'closing' => $running, 'rows' => $rows];
    }

    /**
     * Rebuild a customer's running balances from their transactions.
     *
     * The cached column and the stored balance_after are both derived, so a
     * back-dated row or a hand-edited database leaves them stale. This is the
     * repair: replay the statement in order and write both back.
     */
    public function rebuild(Customer $customer): int
    {
        return DB::transaction(function () use ($customer) {
            $running = 0;

            $customer->transactions()->withoutGlobalScope(BranchScope::class)->statementOrder()->get()
                ->each(function (CustomerTransaction $row) use (&$running) {
                    $running += $row->signedAmount();

                    if ((int) $row->balance_after !== $running) {
                        $row->forceFill(['balance_after' => $running])->save();
                    }
                });

            $customer->forceFill(['current_balance' => $running])->save();

            return $running;
        });
    }

    /**
     * Receivables ageing for one customer, bucketed by how overdue the tab is.
     *
     * A receipt settles the running balance rather than a named bill, so there
     * is no per-document "unpaid" figure to bucket. Instead the charges are
     * walked NEWEST FIRST and the balance is consumed as it goes: whatever is
     * left when the recent charges are accounted for is, by definition, the
     * oldest debt still outstanding. That is how a running-account statement
     * ages, and it is the figure someone chasing a tab is looking at.
     *
     * Age is counted from the day the charge fell due — the charge date plus
     * the customer's agreed terms — so a 30-day account is not "overdue" the
     * morning after the meal.
     *
     * A customer in credit (they have paid ahead) ages to nothing.
     *
     * @return array{current:int, d1_30:int, d31_60:int, d61_90:int, d90_plus:int, total:int}
     */
    public function ageing(Customer $customer, ?int $branchId = null): array
    {
        $buckets = ['current' => 0, 'd1_30' => 0, 'd31_60' => 0, 'd61_90' => 0, 'd90_plus' => 0, 'total' => 0];

        $outstanding = max(0, $this->balance($customer, $branchId));

        if ($outstanding === 0) {
            return $buckets;
        }

        $buckets['total'] = $outstanding;
        $remaining = $outstanding;
        $terms = (int) $customer->payment_terms_days;
        $today = Carbon::today();

        $charges = $customer->transactions()->withoutGlobalScope(BranchScope::class)
            ->when($branchId !== null, fn ($q) => $q->where(function ($branchQuery) use ($branchId) {
                $branchQuery->where('branch_id', $branchId)->orWhereNull('branch_id');
            }))
            ->where('type', CustomerTransaction::TYPE_DEBIT)
            ->orderByDesc('transaction_date')->orderByDesc('id')
            ->get(['id', 'amount', 'transaction_date']);

        foreach ($charges as $charge) {
            if ($remaining <= 0) {
                break;
            }

            $slice = min($remaining, (int) $charge->amount);
            $due = Carbon::parse($charge->transaction_date)->addDays($terms);
            $days = $due->isFuture() ? 0 : (int) $due->diffInDays($today);

            $buckets[match (true) {
                $days <= 0 => 'current',
                $days <= 30 => 'd1_30',
                $days <= 60 => 'd31_60',
                $days <= 90 => 'd61_90',
                default => 'd90_plus',
            }] += $slice;

            $remaining -= $slice;
        }

        // Anything the charges do not explain has been on the books longest.
        if ($remaining > 0) {
            $buckets['d90_plus'] += $remaining;
        }

        return $buckets;
    }

    protected function balanceForCustomerId(int $customerId, ?int $branchId = null): int
    {
        $query = CustomerTransaction::withoutGlobalScopes()->where('customer_id', $customerId);
        $contextBranchIds = $branchId !== null
            ? collect([(int) $branchId])
            : auth()->user()?->branchIdsForCurrentContext();

        if ($contextBranchIds !== null) {
            $query->where(function ($branchQuery) use ($contextBranchIds) {
                $branchQuery->whereIn('branch_id', $contextBranchIds->all())->orWhereNull('branch_id');
            });
        }

        return (int) $query
            ->selectRaw("COALESCE(SUM(CASE WHEN type = 'debit' THEN amount ELSE -amount END), 0) AS balance")
            ->value('balance');
    }

    protected function allTimeBalanceForCustomerId(int $customerId): int
    {
        return (int) CustomerTransaction::withoutGlobalScopes()
            ->where('customer_id', $customerId)
            ->selectRaw("COALESCE(SUM(CASE WHEN type = 'debit' THEN amount ELSE -amount END), 0) AS balance")
            ->value('balance');
    }
}
