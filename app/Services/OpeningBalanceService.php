<?php

namespace App\Services;

use App\Models\Account;
use App\Models\Branch;
use App\Models\JournalEntry;
use App\Models\OpeningBalanceEntry;
use App\Models\OpeningBalanceLine;
use App\Support\TenantContext;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/**
 * The Capital screen's Opening Balance worksheet (req Phase 10 chart, mirroring
 * the inventory-pos Capital screen's Opening Balance tab).
 *
 * One worksheet per branch. The owner types what the branch had on day one
 * against each balance-sheet account — an asset's amount sits on its debit
 * side, a liability's or equity account's on its credit side — and FINALIZES.
 * Finalizing posts ONE balanced journal entry whose balancing plug line lands
 * on Opening Balance Equity (3500), exactly like a supplier opening balance
 * does, and locks the worksheet. The journal is append-only, so a mistake
 * after finalize is a fresh offsetting journal entry, never an edit.
 */
class OpeningBalanceService
{
    /** The plug account: subtype `opening_balance` — 3500 Opening Balance Equity. */
    public const PLUG_ACCOUNT_CODE = LedgerService::ACC_OPENING_BALANCE_EQUITY;

    public function __construct(protected LedgerService $ledger, protected BusinessDayService $businessDays)
    {
    }

    /**
     * The branch's worksheet. Creates an empty draft the
     * first time the screen is opened; once finalized the same row is returned
     * read-only (status posted), so the screen never invents a second draft.
     */
    public function entry(?int $branchId = null): OpeningBalanceEntry
    {
        $branchId = $this->resolveBranchId($branchId);
        // Accounts are shared, but the opening worksheet is selected by the
        // branch whose books it seeds. A legacy NULL-branch worksheet remains
        // readable as shared history until branch-specific data replaces it.
        $entry = OpeningBalanceEntry::query()
            ->where('branch_id', $branchId)
            ->latest('id')
            ->first()
            ?? OpeningBalanceEntry::query()
                ->whereNull('branch_id')
                ->where('status', OpeningBalanceEntry::STATUS_POSTED)
                ->latest('id')
                ->first();

        if ($entry) {
            return $entry;
        }

        $tenantId = app(TenantContext::class)->id();
        $date = $this->businessDays->businessDateFor($tenantId, $branchId)->toDateString();

        return OpeningBalanceEntry::create([
            'branch_id' => $branchId,
            'business_date' => $date,
            'status' => OpeningBalanceEntry::STATUS_DRAFT,
            'total_debit' => 0,
            'total_credit' => 0,
        ]);
    }

    /**
     * The branch a worksheet belongs to.
     *
     * The user's own branch wins. Someone who belongs to no branch — an owner,
     * a head-office admin — still has to produce a posting that lands
     * somewhere, so it falls back to the tenant's first active branch. Only a
     * tenant with no branch at all ends up with none.
     */
    public function resolveBranchId(?int $branchId): ?int
    {
        if ($branchId !== null) {
            return $branchId;
        }

        return Branch::where('is_active', true)->orderBy('id')->value('id')
            ?? Branch::orderBy('id')->value('id');
    }

    /**
     * The accounts the worksheet lists, each with its current amount (paisa,
     * on the account's normal side) and whether the row is the auto plug.
     */
    public function accountsWithAmounts(OpeningBalanceEntry $entry): array
    {
        $accounts = Account::postable()
            ->whereIn('type', [Account::TYPE_ASSET, Account::TYPE_LIABILITY, Account::TYPE_EQUITY])
            ->where(fn ($q) => $q->whereNull('subtype')->orWhere('subtype', '!=', 'opening_balance'))
            ->orderBy('code')
            ->get();

        $lines = $entry->lines()->get()->keyBy('account_id');

        return $accounts->map(function (Account $account) use ($lines) {
            $line = $lines->get($account->id);
            $amount = $line
                ? (int) ($account->normal_balance === Account::BALANCE_DEBIT ? $line->debit : $line->credit)
                : 0;

            return [
                'id' => $account->id,
                'code' => $account->code,
                'name' => $account->name,
                'type' => $account->type,
                'subtype' => $account->subtype,
                'normal_balance' => $account->normal_balance,
                'amount' => $amount,
            ];
        })->values()->all();
    }

    /**
     * The auto plug line the screen previews under the grid while drafting.
     */
    public function plug(): array
    {
        $account = $this->ledger->account(self::PLUG_ACCOUNT_CODE);

        return ['code' => $account->code, 'name' => $account->name, 'id' => $account->id];
    }

    /**
     * Overwrite the worksheet with the given amounts. Zero (or an absent row)
     * clears that account. Drafts only — a posted worksheet is locked.
     *
     * @param  array<int, int>  $amounts  account_id => amount in paisa (>= 0)
     */
    public function saveLines(OpeningBalanceEntry $entry, array $amounts, ?int $branchId = null): OpeningBalanceEntry
    {
        $this->assertDraft($entry);

        if ($entry->branch_id === null && ($resolved = $this->resolveBranchId($branchId)) !== null) {
            $entry->forceFill(['branch_id' => $resolved])->save();
        }

        $amounts = collect($amounts)->filter(fn ($amount) => (int) $amount > 0);

        $allowed = $amounts->isEmpty()
            ? collect()
            : Account::postable()
                ->whereIn('type', [Account::TYPE_ASSET, Account::TYPE_LIABILITY, Account::TYPE_EQUITY])
            ->where(fn ($q) => $q->whereNull('subtype')->orWhere('subtype', '!=', 'opening_balance'))
                ->whereIn('id', $amounts->keys())
                ->pluck('normal_balance', 'id');

        DB::transaction(function () use ($entry, $amounts, $allowed) {
            $entry->lines()->delete();

            $debit = 0;
            $credit = 0;

            $amounts->each(function ($rawAmount, int $accountId) use ($allowed, &$debit, &$credit, $entry) {
                if (! $allowed->has($accountId)) {
                    throw new RuntimeException('That account cannot carry an opening balance.');
                }

                $amount = (int) $rawAmount;
                $isDebit = $allowed->get($accountId) === Account::BALANCE_DEBIT;

                $debit += $isDebit ? $amount : 0;
                $credit += $isDebit ? 0 : $amount;

                $entry->lines()->create([
                    'account_id' => $accountId,
                    'debit' => $isDebit ? $amount : 0,
                    'credit' => $isDebit ? 0 : $amount,
                ]);
            });

            $entry->forceFill(['total_debit' => $debit, 'total_credit' => $credit])->save();
        });

        return $entry->fresh();
    }

    /**
     * Post the worksheet to the journal and lock it.
     *
     * The entered lines are balanced automatically: whatever the accounts
     * themselves do not cover lands on Opening Balance Equity (3500), so the
     * entry always balances and the balance sheet always foots.
     */
    public function finalize(OpeningBalanceEntry $entry, ?int $userId = null, ?int $branchId = null): OpeningBalanceEntry
    {
        $this->assertDraft($entry);
        $branchId = $entry->branch_id ?? $this->resolveBranchId($branchId);

        $lines = $entry->lines()->with('account')->get();

        if ($lines->count() === 0) {
            throw new RuntimeException('Add at least one account balance before finalizing.');
        }

        $debit = (int) $lines->sum('debit');
        $credit = (int) $lines->sum('credit');
        // What the entered accounts still need on the other side.
        $diff = $debit - $credit;
        $plugDebit = $diff < 0 ? -$diff : 0;
        $plugCredit = $diff > 0 ? $diff : 0;

        $plug = $this->ledger->account(self::PLUG_ACCOUNT_CODE);
        $plugLabel = "Opening balance — {$plug->name} (auto-balance)";

        $rows = $lines->map(fn (OpeningBalanceLine $line) => [
            'account_code' => $line->account->code,
            'debit' => (int) $line->debit,
            'credit' => (int) $line->credit,
            'description' => "Opening balance — {$line->account->name}",
        ])->values()->all();

        if ($plugDebit > 0 || $plugCredit > 0) {
            $rows[] = [
                'account_code' => $plug->code,
                'debit' => $plugDebit,
                'credit' => $plugCredit,
                'description' => $plugLabel,
            ];
        }

        DB::transaction(function () use ($entry, $rows, $plug, $plugDebit, $plugCredit, $userId, $branchId, $debit, $credit) {
            $reference = $this->ledger->post(
                $rows,
                $entry->business_date->toDateString(),
                $entry,
                $userId,
                $branchId,
                JournalEntry::TYPE_OPENING,
            );

            // Keep the plug line on the worksheet too, so a finalized entry
            // shows the complete, balanced picture.
            if ($plugDebit > 0 || $plugCredit > 0) {
                $entry->lines()->create([
                    'account_id' => $plug->id,
                    'debit' => $plugDebit,
                    'credit' => $plugCredit,
                ]);
            }

            $entry->forceFill([
                'branch_id' => $branchId,
                'total_debit' => $debit + $plugDebit,
                'total_credit' => $credit + $plugCredit,
                'status' => OpeningBalanceEntry::STATUS_POSTED,
                'reference' => $reference,
                'posted_by' => $userId,
                'posted_at' => now(),
            ])->save();

            return $reference;
        });

        return $entry->fresh('lines');
    }

    /** The totals and the imbalance the plug will cover, for the status card. */
    public function summary(OpeningBalanceEntry $entry): array
    {
        return [
            'debit' => (int) $entry->total_debit,
            'credit' => (int) $entry->total_credit,
            // Positive when the plug must sit on the credit side (assets the
            // owner entered exceed what liabilities/equity cover) and vice
            // versa — the auto line carries exactly this much.
            'plug_amount' => (int) $entry->total_debit - (int) $entry->total_credit,
            'balanced' => (int) $entry->total_debit === (int) $entry->total_credit,
        ];
    }

    protected function assertDraft(OpeningBalanceEntry $entry): void
    {
        if (! $entry->isDraft()) {
            throw new RuntimeException('Opening balance already finalized — it is locked. Correct it with a fresh journal entry.');
        }
    }
}
