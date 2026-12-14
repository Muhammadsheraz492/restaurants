<?php

namespace App\Http\Controllers\Api\V1\Accounting;

use App\Services\BusinessDayService;
use App\Http\Controllers\Controller;
use App\Models\Account;
use App\Models\JournalEntry;
use App\Models\OpeningBalanceEntry;
use App\Services\LedgerService;
use App\Services\OpeningBalanceService;
use App\Support\Roles;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use RuntimeException;

/**
 * Owner capital (req Phase 10 chart, mirroring the inventory-pos Capital
 * screen). Putting money IN is a journal posting that debits cash/bank and
 * credits Owner's Capital; taking money OUT debits Owner's Drawings and
 * credits the same cash/bank account. Both post immediately and appear in the
 * statements like any other entry.
 */
class CapitalController extends Controller
{
    public function __construct(protected LedgerService $ledger, protected OpeningBalanceService $opening)
    {
    }

    public function index(Request $request): JsonResponse
    {
        $capital = $this->ledger->account(LedgerService::ACC_OWNER_CAPITAL);
        $drawings = $this->ledger->account(LedgerService::ACC_OWNER_DRAWINGS);

        $cashAccounts = Account::where('is_cash', true)
            ->orderBy('code')
            ->get()
            ->map(function (Account $a) {
                $debit = (int) JournalEntry::where('account_id', $a->id)->sum('debit');
                $credit = (int) JournalEntry::where('account_id', $a->id)->sum('credit');

                return [
                    'id' => $a->id,
                    'code' => $a->code,
                    'name' => $a->name,
                    'balance' => $debit - $credit,
                ];
            })
            ->values();

        return response()->json([
            'data' => [
                'branch' => $this->branchContext($request),
                'cash_accounts' => $cashAccounts,
                'capital_account' => ['id' => $capital->id, 'code' => $capital->code, 'name' => $capital->name],
                'drawings_account' => ['id' => $drawings->id, 'code' => $drawings->code, 'name' => $drawings->name],
                'investments' => $this->history($capital->id, 'credit'),
                'withdrawals' => $this->history($drawings->id, 'debit'),
                'totals' => [
                    // Netted, not gross: a reversed investment hits the other
                    // side of the same account, and the card must not go on
                    // reporting money that was taken back out.
                    'invested' => $this->netMovement($capital->id, 'credit'),
                    'withdrawn' => $this->netMovement($drawings->id, 'debit'),
                ],
            ],
        ]);
    }

    /** Owner puts money into the restaurant: Dr cash/bank · Cr Owner's Capital. */
    public function invest(Request $request): JsonResponse
    {
        $data = $this->validateMovement($request);

        try {
            $reference = $this->ledger->post([
                ['account_code' => $data['cash_account_code'], 'debit' => (int) $data['amount']],
                [
                    'account_code' => LedgerService::ACC_OWNER_CAPITAL,
                    'credit' => (int) $data['amount'],
                    'description' => $data['note'] ?? null,
                ],
            ], $data['business_date'], null, $request->user()->id, $request->attributes->get('branch_id'), JournalEntry::TYPE_INVESTMENT);
        } catch (RuntimeException $e) {
            abort(422, $e->getMessage());
        }

        return response()->json(['data' => ['reference' => $reference]], 201);
    }

    /** Owner takes money out: Dr Owner's Drawings · Cr cash/bank. */
    public function withdraw(Request $request): JsonResponse
    {
        $data = $this->validateMovement($request);

        // The owner can only take out cash that is actually there: no override.
        $account = Account::where('code', $data['cash_account_code'])->firstOrFail();

        if ($account->is_cash) {
            $balance = (int) JournalEntry::where('account_id', $account->id)->sum('debit')
                - (int) JournalEntry::where('account_id', $account->id)->sum('credit');

            abort_if((int) $data['amount'] > $balance, 422, sprintf(
                '%s holds Rs %s, so Rs %s cannot be withdrawn from it.',
                $account->name,
                number_format($balance / 100, 2),
                number_format((int) $data['amount'] / 100, 2),
            ));
        }

        try {
            $reference = $this->ledger->post([
                [
                    'account_code' => LedgerService::ACC_OWNER_DRAWINGS,
                    'debit' => (int) $data['amount'],
                    'description' => $data['note'] ?? null,
                ],
                ['account_code' => $data['cash_account_code'], 'credit' => (int) $data['amount']],
            ], $data['business_date'], null, $request->user()->id, $request->attributes->get('branch_id'), JournalEntry::TYPE_WITHDRAWAL);
        } catch (RuntimeException $e) {
            abort(422, $e->getMessage());
        }

        return response()->json(['data' => ['reference' => $reference]], 201);
    }

    protected function validateMovement(Request $request): array
    {
        $data = $request->validate([
            'cash_account_code' => ['required', 'string', 'max:20'],
            'business_date' => ['required', 'date'],
            'amount' => ['required', 'integer', 'min:1'],
            'note' => ['nullable', 'string', 'max:255'],
        ]);

        $account = Account::where('code', $data['cash_account_code'])->first();
        abort_unless($account && ($account->is_cash || $account->is_bank_account), 422, 'Pick a cash or bank account.');

        return $data;
    }

    /* ---- Opening balance (mirrors the reference Capital screen's tab) ---- */

    /**
     * The one-per-tenant opening-balance worksheet: its status, every
     * balance-sheet account with the amount already entered, and the auto
     * plug account (Opening Balance Equity) the grid previews.
     */
    public function opening(Request $request): JsonResponse
    {
        $branchId = $request->attributes->get('branch_id');
        $entry = $this->opening->entry($branchId);

        return response()->json(['data' => [
            'entry' => [
                'id' => $entry->id,
                'status' => $entry->status,
                'business_date' => optional($entry->business_date)->toDateString(),
                'reference' => $entry->reference,
                'posted_at' => BusinessDayService::localTime($entry->posted_at),
                'branch_id' => $entry->branch_id,
                'branch' => $entry->branch?->name,
            ],
            'accounts' => $this->opening->accountsWithAmounts($entry),
            'plug' => $this->opening->plug(),
            'totals' => $this->opening->summary($entry),
        ]]);
    }

    /** Overwrite the draft's amounts. The plug row is never part of the save. */
    public function saveOpening(Request $request): JsonResponse
    {
        $data = $request->validate([
            'entry_id' => ['required', 'integer'],
            // account_id => amount in paisa. Zero clears the account.
            'lines' => ['present', 'array'],
            'lines.*' => ['integer', 'min:0'],
        ]);

        $entry = OpeningBalanceEntry::findOrFail($data['entry_id']);

        try {
            $entry = $this->opening->saveLines($entry, $data['lines'], $request->attributes->get('branch_id'));
        } catch (RuntimeException $e) {
            abort(422, $e->getMessage());
        }

        return response()->json(['data' => [
            'entry' => ['id' => $entry->id, 'status' => $entry->status],
            'totals' => $this->opening->summary($entry),
        ]]);
    }

    /** Balance the worksheet against Opening Balance Equity, post, and lock it. */
    public function finalizeOpening(Request $request): JsonResponse
    {
        $data = $request->validate(['entry_id' => ['required', 'integer'],
            'lines' => ['sometimes', 'array'],
            'lines.*' => ['integer', 'min:0'],
        ], [
            'lines.*.min' => 'Opening amounts cannot be negative.',
        ]);

        $entry = OpeningBalanceEntry::findOrFail($data['entry_id']);

        if (array_key_exists('lines', $data)) {
            $saved = $entry->lines()->get()
                ->mapWithKeys(fn ($l) => [(int) $l->account_id => (int) $l->debit + (int) $l->credit])
                ->filter();
            $shown = collect($data['lines'])->mapWithKeys(fn ($v, $k) => [(int) $k => (int) $v])->filter();

            if ($saved->sortKeys()->all() !== $shown->sortKeys()->all()) {
                throw \Illuminate\Validation\ValidationException::withMessages([
                    'lines' => 'The amounts on screen are not saved yet. Save changes first, then finalize.',
                ]);
            }
        }

        try {
            $entry = $this->opening->finalize($entry, $request->user()->id, $request->attributes->get('branch_id'));
        } catch (RuntimeException $e) {
            abort(422, $e->getMessage());
        }

        return response()->json(['data' => [
            'entry' => [
                'id' => $entry->id,
                'status' => $entry->status,
                'reference' => $entry->reference,
                'posted_at' => BusinessDayService::localTime($entry->posted_at),
                'branch_id' => $entry->branch_id,
                'branch' => $entry->branch?->name,
            ],
            'totals' => $this->opening->summary($entry),
        ]]);
    }

    /** What an account has actually accumulated on `$side`, net of reversals. */
    protected function netMovement(int $accountId, string $side): int
    {
        $rows = JournalEntry::where('account_id', $accountId);
        $debit = (int) (clone $rows)->sum('debit');
        $credit = (int) $rows->sum('credit');

        return $side === 'credit' ? $credit - $debit : $debit - $credit;
    }

    /** The movements that hit one side of an equity account, newest first. */
    protected function history(int $accountId, string $side): array
    {
        return JournalEntry::where('account_id', $accountId)
            ->where($side, '>', 0)
            ->latest('business_date')
            ->latest('id')
            ->limit(100)
            ->get()
            ->map(fn (JournalEntry $e) => [
                'id' => $e->id,
                'reference' => $e->reference,
                'business_date' => optional($e->business_date)->toDateString(),
                'description' => $e->description,
                'amount' => (int) $e->{$side},
                'branch_id' => $e->branch_id,
                'branch' => $e->branch?->name,
            ])
            ->values()
            ->all();
    }

    protected function branchContext(Request $request): array
    {
        $branch = $request->attributes->get('branch');

        return [
            'id' => $branch?->id,
            'name' => $branch?->name
                ?? ($request->user()->hasRole(Roles::ADMIN) ? 'All branches' : 'All assigned branches'),
            'code' => $branch?->code,
            'is_all' => $branch === null,
        ];
    }
}
