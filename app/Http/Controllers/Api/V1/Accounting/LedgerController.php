<?php

namespace App\Http\Controllers\Api\V1\Accounting;

use App\Services\BusinessDayService;
use App\Http\Controllers\Controller;
use App\Models\Account;
use App\Models\JournalEntry;
use App\Services\LedgerService;
use App\Support\Roles;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use RuntimeException;

/**
 * Chart of accounts and the journal (req Phase 10). Manual postings must
 * balance — the service refuses anything that does not.
 */
class LedgerController extends Controller
{
    /** The first digit of an account's code, by type. */
    public const CODE_RANGES = [
        Account::TYPE_ASSET => ['1'],
        Account::TYPE_LIABILITY => ['2'],
        Account::TYPE_EQUITY => ['3'],
        Account::TYPE_INCOME => ['4'],
        Account::TYPE_EXPENSE => ['5', '6', '7', '8'],
    ];

    public function __construct(protected LedgerService $ledger)
    {
    }

    public function accounts(Request $request): JsonResponse
    {
        $query = Account::query();
        $balances = $this->accountBalances();

        if ($search = $request->query('q')) {
            $query->where(fn ($q) => $q->where('code', 'like', "%{$search}%")
                ->orWhere('name', 'like', "%{$search}%"));
        }
        if ($type = $request->query('type')) {
            $query->where('type', $type);
        }
        if ($request->has('is_active')) {
            $query->where('is_active', $request->boolean('is_active'));
        }

        $rows = $query->with('parent')->orderBy('code')->get();

        return response()->json([
            'data' => $rows->map(fn (Account $a) => $this->row($a, $balances[$a->id] ?? null) + [
                'parent' => $a->parent ? ['id' => $a->parent->id, 'code' => $a->parent->code, 'name' => $a->parent->name] : null,
            ]),
            'meta' => [
                'types' => Account::types(),
                'branch' => $this->branchContext($request),
                'kpis' => [
                    'total' => Account::count(),
                    'active' => Account::where('is_active', true)->count(),
                    'headers' => Account::where('is_header', true)->count(),
                    // Distinct accounts the journal has actually posted to.
                    // The chart is global, so an account used by another
                    // branch is still in use and must not be deleted here.
                    'in_use' => JournalEntry::withoutGlobalScopes()
                        ->where('tenant_id', $request->user()->tenant_id)
                        ->distinct()->count('account_id'),
                ],
            ],
        ]);
    }

    public function showAccount(Request $request, Account $account): JsonResponse
    {
        $account->load('parent', 'children');
        $balances = $this->accountBalances();

        $rows = $account->entries()->with('branch')->latest('business_date')->latest('id')->limit(300)->get();
        $balance = $balances[$account->id] ?? ['debit' => 0, 'credit' => 0, 'balance' => 0];

        return response()->json(['data' => $this->row($account, $balance) + [
            'description' => $account->description,
            'normal_balance' => $account->normal_balance,
            'parent' => $account->parent ? ['id' => $account->parent->id, 'code' => $account->parent->code, 'name' => $account->parent->name] : null,
            'children' => $account->children->map(fn (Account $c) => $this->row($c, $balances[$c->id] ?? null))->values(),
            'entries' => $rows->map(fn (JournalEntry $e) => [
                'id' => $e->id,
                'business_date' => optional($e->business_date)->toDateString(),
                'reference' => $e->reference,
                'description' => $e->description,
                'debit' => (int) $e->debit,
                'credit' => (int) $e->credit,
                'branch_id' => $e->branch_id,
                'branch' => $e->branch?->name,
                'source_type' => $e->source_type ? class_basename((string) $e->source_type) : null,
            ])->values(),
            'entries_count' => $account->entries()->count(),
            'branch' => $this->branchContext($request),
        ]]);
    }

    /** One chart line, as the list and the detail popup both draw it. */
    protected function row(Account $a, ?array $balance = null): array
    {
        $balance ??= ['debit' => 0, 'credit' => 0, 'balance' => 0];

        return [
            'id' => $a->id,
            'code' => $a->code,
            'name' => $a->name,
            'type' => $a->type,
            'subtype' => $a->subtype,
            'level' => $a->level,
            'is_header' => (bool) $a->is_header,
            'is_system' => (bool) $a->is_system,
            'is_cash' => (bool) $a->is_cash,
            'is_bank_account' => (bool) $a->is_bank_account,
            'is_active' => (bool) $a->is_active,
            // The account definition is global; these figures are summed from
            // journal rows visible in the active branch context.
            'debit' => (int) ($balance['debit'] ?? 0),
            'credit' => (int) ($balance['credit'] ?? 0),
            'balance' => (int) ($balance['balance'] ?? 0),
        ];
    }

    /**
     * Branch-aware account totals while keeping Account itself tenant-global.
     * Header balances include the direct postings of all descendant accounts.
     *
     * @return array<int, array{debit:int,credit:int,balance:int}>
     */
    protected function accountBalances(): array
    {
        $direct = JournalEntry::query()
            ->select('account_id')
            ->selectRaw('SUM(debit) as debit, SUM(credit) as credit')
            ->groupBy('account_id')
            ->get()
            ->mapWithKeys(fn ($row) => [(int) $row->account_id => [
                'debit' => (int) $row->debit,
                'credit' => (int) $row->credit,
            ]])
            ->all();

        $accounts = Account::query()->get(['id', 'parent_id', 'normal_balance']);
        $children = $accounts->groupBy('parent_id');
        $memo = [];

        $sum = function (int $id) use (&$sum, &$memo, $children, $direct): array {
            if (isset($memo[$id])) {
                return $memo[$id];
            }

            $total = $direct[$id] ?? ['debit' => 0, 'credit' => 0];
            foreach ($children->get($id, collect()) as $child) {
                $childTotal = $sum((int) $child->id);
                $total['debit'] += $childTotal['debit'];
                $total['credit'] += $childTotal['credit'];
            }

            return $memo[$id] = $total;
        };

        $result = [];
        foreach ($accounts as $account) {
            $total = $sum((int) $account->id);
            $result[(int) $account->id] = $total + [
                'balance' => $account->normal_balance === Account::BALANCE_CREDIT
                    ? $total['credit'] - $total['debit']
                    : $total['debit'] - $total['credit'],
            ];
        }

        return $result;
    }

    /** The branch scope applied to every accounting response. */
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

    public function storeAccount(Request $request): JsonResponse
    {
        $data = $request->validate([
            // The database refuses a second account on a code; saying so here
            // turns that crash into a message on the Code field.
            'code' => ['required', 'string', 'regex:/^[1-8][0-9]{3}$/', Rule::unique('accounts', 'code')->where('tenant_id', $request->user()->tenant_id)],
            'name' => ['required', 'string', 'max:255'],
            'type' => ['required', Rule::in(Account::types())],
            'description' => ['nullable', 'string', 'max:255'],
            'normal_balance' => ['nullable', Rule::in([Account::BALANCE_DEBIT, Account::BALANCE_CREDIT])],
            'is_active' => ['boolean'],
        ], [
            'code.unique' => 'This code is already used by another account.',
            'code.regex' => 'The code is four digits: 1xxx assets, 2xxx liabilities, 3xxx equity, 4xxx income, 5xxx-8xxx expenses.',
        ]);

        if (! in_array($data['code'][0], self::CODE_RANGES[$data['type']] ?? [], true)) {
            throw ValidationException::withMessages([
                'code' => sprintf(
                    "%s %s account's code starts with %s.",
                    in_array($data['type'][0], ['a', 'e', 'i', 'o', 'u'], true) ? 'An' : 'A', $data['type'], implode(' or ', self::CODE_RANGES[$data['type']]),
                ),
            ]);
        }
        $parent = Account::where('is_header', true)->where('type', $data['type'])
            ->whereIn('code', [substr($data['code'], 0, 2).'00', $data['code'][0].'000'])
            ->orderByDesc('code')->first();

        $data['is_header'] = false;
        $data['parent_id'] = $parent?->id;
        $data['level'] = $parent ? $parent->level + 1 : 3;
        $data['normal_balance'] ??= Account::defaultNormalBalance($data['type']);

        $account = Account::create($data);

        return response()->json(['data' => $this->row($account)], 201);
    }

    /** Rename, re-describe or switch off an account. Its code and type stay: postings hang off them. */
    public function updateAccount(Request $request, Account $account): JsonResponse
    {
        $data = $request->validate([
            'name' => ['sometimes', 'required', 'string', 'max:255'],
            'description' => ['sometimes', 'nullable', 'string', 'max:255'],
            'is_active' => ['sometimes', 'boolean'],
        ]);

        if (($data['is_active'] ?? true) === false && ($account->is_system || $account->is_header)) {
            throw ValidationException::withMessages([
                'is_active' => 'The app posts to this account itself, so it stays active.',
            ]);
        }

        $account->update($data);

        return response()->json(['data' => $this->row($account->fresh())]);
    }

    /** Delete an account added by mistake: never a system or header account, nor one with postings. */
    public function destroyAccount(Account $account): JsonResponse
    {
        $reason = match (true) {
            (bool) $account->is_system => 'The app posts to this account itself, so it cannot be deleted.',
            (bool) $account->is_header => 'A header groups other accounts and cannot be deleted.',
            JournalEntry::withoutGlobalScopes()
                ->where('tenant_id', $account->tenant_id)
                ->where('account_id', $account->id)
                ->exists() => 'This account has postings, so it stays for the records. Deactivate it instead.',
            $account->children()->exists() => 'Other accounts sit under this one.',
            default => null,
        };

        if ($reason) {
            throw ValidationException::withMessages(['account' => $reason]);
        }

        $account->delete();

        return response()->json(['message' => 'Account deleted.']);
    }

    /**
     * The journal, newest first, optionally by date range, account, type,
     * status or reference.
     *
     * A posting is several rows sharing a reference, and the screen shows one
     * row per posting — so the references are picked FIRST and then every line
     * belonging to them is fetched. Taking a flat slice of lines instead would
     * cut the last posting in half and leave the screen showing an entry that
     * does not balance.
     */
    public function entries(Request $request): JsonResponse
    {
        $filtered = fn () => $this->filteredEntries($request);

        // One reference per posting, newest first, capped so a busy tenant
        // does not send its whole history down the wire.
        $references = $filtered()
            ->select('reference')
            ->selectRaw('MAX(business_date) as last_date')
            ->selectRaw('MAX(id) as last_id')
            ->groupBy('reference')
            ->orderByDesc('last_date')
            ->orderByDesc('last_id')
            ->limit(300)
            ->pluck('reference');

        $rows = $references->isEmpty()
            ? collect()
            : JournalEntry::with(['account', 'branch'])
                ->whereIn('reference', $references)
                ->orderByDesc('business_date')
                ->orderByDesc('id')
                ->get();

        // Every posting counted by the same filters the list uses, so the
        // cards and the table can never tell two different stories.
        $totalEntries = $filtered()->distinct()->count('reference');
        $reversed = $filtered()->whereNotNull('reversed_at')->distinct()->count('reference');

        return response()->json([
            'data' => $rows->map(fn (JournalEntry $e) => [
                'id' => $e->id,
                'business_date' => optional($e->business_date)->toDateString(),
                'reference' => $e->reference,
                'account' => $e->account?->name,
                'account_code' => $e->account?->code,
                'description' => $e->description,
                'debit' => (int) $e->debit,
                'credit' => (int) $e->credit,
                'source_type' => $e->source_type ? class_basename((string) $e->source_type) : null,
                'source_id' => $e->source_id,
                'branch_id' => $e->branch_id,
                'branch' => $e->branch?->name,
                'entry_type' => $e->entry_type,
                'entry_type_label' => JournalEntry::label($e->entry_type),
                // Postings are immediate, so the only two states an entry can
                // be in are posted and (once undone) reversed.
                'status' => $e->isReversed() ? 'reversed' : 'posted',
                'reversal_of' => $e->reversal_of,
                'reversed_at' => BusinessDayService::localTime($e->reversed_at),
            ]),
            'meta' => [
                'debit' => (int) $rows->sum('debit'),
                'credit' => (int) $rows->sum('credit'),
                // If these ever differ the ledger has been tampered with.
                'balanced' => (int) $rows->sum('debit') === (int) $rows->sum('credit'),
                'entry_types' => JournalEntry::TYPE_LABELS,
                'branch' => $this->branchContext($request),
                'manual_types' => JournalEntry::MANUAL_TYPES,
                'reversible_types' => JournalEntry::REVERSIBLE_TYPES,
                'statuses' => ['posted' => 'Posted', 'reversed' => 'Reversed'],
                // There are no drafts here — an entry is live the moment it is
                // saved — so the third card counts what has been reversed.
                'kpis' => [
                    'total_entries' => $totalEntries,
                    'posted' => $totalEntries - $reversed,
                    'reversed' => $reversed,
                ],
            ],
        ]);
    }

    /** The journal narrowed by whatever the screen asked for. */
    protected function filteredEntries(Request $request)
    {
        $query = JournalEntry::query();

        if ($from = $request->query('from')) {
            $query->whereDate('business_date', '>=', $from);
        }
        if ($to = $request->query('to')) {
            $query->whereDate('business_date', '<=', $to);
        }
        if ($accountId = $request->query('account_id')) {
            $query->where('account_id', $accountId);
        }
        if ($reference = $request->query('reference')) {
            $query->where('reference', $reference);
        }
        if ($type = $request->query('type')) {
            $query->where('entry_type', $type);
        }
        if ($status = $request->query('status')) {
            $status === 'reversed'
                ? $query->whereNotNull('reversed_at')
                : $query->whereNull('reversed_at');
        }

        return $query;
    }

    /** General ledger lines with totals over the complete filtered result. */
    public function generalLedger(Request $request): JsonResponse
    {
        $data = $request->validate([
            'from' => ['nullable', 'date'],
            'to' => ['nullable', 'date', 'after_or_equal:from'],
            'account_id' => ['nullable', 'integer'],
            'account_type' => ['nullable', Rule::in(Account::types())],
            'page' => ['nullable', 'integer', 'min:1'],
            'per_page' => ['nullable', 'integer', Rule::in([25, 50, 100])],
        ]);

        $query = JournalEntry::query()
            ->with(['account', 'branch'])
            ->when($data['from'] ?? null, fn ($q, $from) => $q->whereDate('business_date', '>=', $from))
            ->when($data['to'] ?? null, fn ($q, $to) => $q->whereDate('business_date', '<=', $to))
            ->when($data['account_id'] ?? null, fn ($q, $id) => $q->where('account_id', $id))
            ->when($data['account_type'] ?? null, fn ($q, $type) => $q->whereHas('account', fn ($a) => $a->where('type', $type)));

        $totalDebit = (int) (clone $query)->sum('debit');
        $totalCredit = (int) (clone $query)->sum('credit');
        $postingCount = (clone $query)->distinct()->count('reference');
        $accountCount = (clone $query)->distinct()->count('account_id');
        $page = $query->orderByDesc('business_date')->orderByDesc('id')->paginate($data['per_page'] ?? 25);

        return response()->json([
            'data' => collect($page->items())->map(fn (JournalEntry $entry) => [
                'id' => $entry->id,
                'business_date' => optional($entry->business_date)->toDateString(),
                'reference' => $entry->reference,
                'account_id' => $entry->account_id,
                'account_code' => $entry->account?->code,
                'account' => $entry->account?->name,
                'account_type' => $entry->account?->type,
                'description' => $entry->description,
                'debit' => (int) $entry->debit,
                'credit' => (int) $entry->credit,
                'branch_id' => $entry->branch_id,
                'branch' => $entry->branch?->name,
            ])->values(),
            'meta' => [
                'current_page' => $page->currentPage(),
                'last_page' => $page->lastPage(),
                'per_page' => $page->perPage(),
                'total' => $page->total(),
                'kpis' => [
                    'accounts' => $accountCount,
                    'postings' => $postingCount,
                    'debit' => $totalDebit,
                    'credit' => $totalCredit,
                    'difference' => $totalDebit - $totalCredit,
                ],
                'accounts' => Account::postable()->orderBy('code')->get(['id', 'code', 'name', 'type']),
                'account_types' => Account::types(),
                'branch' => $this->branchContext($request),
            ],
        ]);
    }

    /** Trial balance for a period — the proof that postings balance. */
    public function trialBalance(Request $request): JsonResponse
    {
        $from = $request->query('from', now()->startOfMonth()->toDateString());
        $to = $request->query('to', BusinessDayService::today());

        $rows = $this->ledger->trialBalance($from, $to);

        return response()->json([
            'data' => $rows,
            'meta' => [
                'from' => $from,
                'to' => $to,
                'branch' => $this->branchContext($request),
                'debit' => (int) $rows->sum('debit'),
                'credit' => (int) $rows->sum('credit'),
                'balanced' => (int) $rows->sum('debit') === (int) $rows->sum('credit'),
            ],
        ]);
    }

    /* ---- Financial statements (mirror the inventory-pos reports) --------- */

    /**
     * Trial balance as of one date: proof the whole ledger balances.
     *
     * Each account is NETTED and shown on one side only — the side its normal
     * balance points at, or the opposite side when the account runs against
     * its grain (a credit balance in an asset, say). An account that nets to
     * zero appears nowhere, so nothing is ever counted on both sides.
     */
    public function reportTrialBalance(Request $request): JsonResponse
    {
        $date = $request->query('date', BusinessDayService::today());
        $branch = $this->branchContext($request);

        $accounts = [];
        $totalDebit = 0;
        $totalCredit = 0;

        foreach (collect($this->ledger->trialBalanceAsOf($date))->filter(fn (array $a) => $a['signed_balance'] !== 0) as $a) {
            // The signed balance is positive when the net sits on the account's
            // normal side; a negative one is a contra and lands opposite.
            $onNormalSide = $a['signed_balance'] > 0;
            $amount = abs($a['signed_balance']);
            $isDebitNormal = $a['normal_balance'] === Account::BALANCE_DEBIT;

            $debit = ($isDebitNormal && $onNormalSide) || (! $isDebitNormal && ! $onNormalSide) ? $amount : 0;
            $credit = $amount - $debit;

            $accounts[] = [
                'account_id' => $a['account_id'],
                'code' => $a['code'],
                'name' => $a['name'],
                'type' => $a['type'],
                'subtype' => $a['subtype'],
                'branch' => $branch['name'],
                'debit' => $debit,
                'credit' => $credit,
            ];
            $totalDebit += $debit;
            $totalCredit += $credit;
        }

        return response()->json([
            'data' => [
                'as_of_date' => $date,
                'branch' => $branch,
                'accounts' => $accounts,
                'total_debit' => $totalDebit,
                'total_credit' => $totalCredit,
                'is_balanced' => $totalDebit === $totalCredit,
            ],
        ]);
    }

    /** Profit & loss for a period: revenue, cost of sales, expenses, net. */
    public function reportProfitLoss(Request $request): JsonResponse
    {
        $data = $request->validate([
            'from' => ['nullable', 'date'],
            'to' => ['nullable', 'date'],
        ]);
        $from = $data['from'] ?? now()->startOfMonth()->toDateString();
        $to = $data['to'] ?? BusinessDayService::today();

        $report = $this->ledger->profitLoss($from, $to);
        $branch = $this->branchContext($request);
        foreach (['revenue', 'expenses'] as $section) {
            $report[$section]['accounts'] = collect($report[$section]['accounts'] ?? [])
                ->map(fn (array $row) => $row + ['branch' => $branch['name']])
                ->all();
        }

        return response()->json(['data' => $report + ['branch' => $branch]]);
    }

    /** Balance sheet as of one date: assets against liabilities + equity. */
    public function reportBalanceSheet(Request $request): JsonResponse
    {
        $date = $request->query('date', BusinessDayService::today());

        $report = $this->ledger->balanceSheet($date);
        $branch = $this->branchContext($request);
        foreach (['assets', 'liabilities', 'equity'] as $section) {
            $report[$section]['accounts'] = collect($report[$section]['accounts'] ?? [])
                ->map(fn (array $row) => $row + ['branch' => $branch['name']])
                ->all();
        }

        return response()->json(['data' => $report + ['branch' => $branch]]);
    }

    /** Cash flow for a period: operating, investing and financing movements. */
    public function reportCashFlow(Request $request): JsonResponse
    {
        $data = $request->validate([
            'from' => ['nullable', 'date'],
            'to' => ['nullable', 'date'],
        ]);
        $from = $data['from'] ?? now()->startOfMonth()->toDateString();
        $to = $data['to'] ?? BusinessDayService::today();

        $report = $this->ledger->cashFlow($from, $to);
        $branch = $this->branchContext($request);
        $report['rows'] = collect($report['rows'] ?? [])
            ->map(fn (array $row) => $row + ['branch' => $branch['name']])
            ->all();

        return response()->json(['data' => $report + ['branch' => $branch]]);
    }

    /**
     * A manual journal posting. Must balance.
     *
     * Only General and Adjustment can be hand-posted — every other type names
     * a document that produced it, and claiming one of those by hand would make
     * the journal lie about where a figure came from.
     */
    public function post(Request $request): JsonResponse
    {
        $data = $request->validate([
            'business_date' => ['required', 'date', 'before_or_equal:'.BusinessDayService::today()],
            'entry_type' => ['nullable', Rule::in(JournalEntry::MANUAL_TYPES)],
            // The entry's own narration; a line without one inherits it.
            'description' => ['nullable', 'string', 'max:255'],
            'rows' => ['required', 'array', 'min:2'],
            'rows.*.account_code' => ['required', 'string', 'max:20'],
            'rows.*.debit' => ['nullable', 'integer', 'min:0'],
            'rows.*.credit' => ['nullable', 'integer', 'min:0'],
            'rows.*.description' => ['nullable', 'string', 'max:255'],
        ], [
            'business_date.before_or_equal' => 'A journal entry cannot be dated in the future.',
        ]);

        foreach ($data['rows'] as $i => $row) {
            $debit = (int) ($row['debit'] ?? 0);
            $credit = (int) ($row['credit'] ?? 0);

            if (($debit > 0) === ($credit > 0)) {
                throw ValidationException::withMessages([
                    "rows.{$i}.debit" => sprintf(
                        'Line %d (%s) needs either a debit or a credit — not %s.',
                        $i + 1,
                        $row['account_code'],
                        $debit > 0 ? 'both' : 'neither',
                    ),
                ]);
            }
        }

        // One account on both sides moves nothing and only inflates totals.
        $debited = collect($data['rows'])->filter(fn ($r) => (int) ($r['debit'] ?? 0) > 0)->pluck('account_code');
        $credited = collect($data['rows'])->filter(fn ($r) => (int) ($r['credit'] ?? 0) > 0)->pluck('account_code');
        if ($both = $debited->intersect($credited)->first()) {
            throw ValidationException::withMessages([
                'rows' => "Account {$both} is on both sides. An account is debited or credited in one entry, not both.",
            ]);
        }

        // Only leaf accounts that are switched on take postings.
        foreach ($data['rows'] as $i => $row) {
            $account = Account::where('code', $row['account_code'])->first();
            // A code not in the chart yet is the ledger's to create or refuse.
            if (! $account) {
                continue;
            }
            $problem = match (true) {
                (bool) $account->is_header => "{$account->code} {$account->name} is a header. Post to one of the accounts under it.",
                ! $account->is_active => "{$account->code} {$account->name} is deactivated.",
                default => null,
            };
            if ($problem) {
                throw ValidationException::withMessages(["rows.{$i}.account_code" => $problem]);
            }
        }

        // A blank line description falls back to the entry's own, so the list
        // has something to show against every posting.
        $rows = array_map(function (array $row) use ($data) {
            $row['description'] = $row['description'] ?? null ?: ($data['description'] ?? null);

            return $row;
        }, $data['rows']);

        try {
            $reference = $this->ledger->post(
                $rows,
                $data['business_date'],
                null,
                $request->user()->id,
                $request->attributes->get('branch_id'),
                $data['entry_type'] ?? JournalEntry::TYPE_GENERAL,
            );
        } catch (RuntimeException $e) {
            abort(422, $e->getMessage());
        }

        return response()->json(['data' => ['reference' => $reference]], 201);
    }

    /**
     * Undo one posting by writing its mirror image.
     *
     * Nothing is edited or deleted: the original stays exactly as posted and is
     * only stamped as reversed, and a new posting with the sides swapped lands
     * in the journal pointing back at it. That is the only honest way to
     * correct an append-only ledger, and it is what the reference app does.
     */
    public function reverse(Request $request, string $reference): JsonResponse
    {
        $data = $request->validate([
            'business_date' => ['nullable', 'date', 'before_or_equal:'.BusinessDayService::today()],
            'description' => ['nullable', 'string', 'max:255'],
        ], [
            'business_date.before_or_equal' => 'A reversal cannot be dated in the future.',
        ]);

        $originalDate = optional(JournalEntry::reference($reference)->first()?->business_date)->toDateString();
        if ($originalDate && isset($data['business_date']) && $data['business_date'] < $originalDate) {
            throw ValidationException::withMessages([
                'business_date' => "The reversal cannot be dated before the entry it reverses ({$originalDate}).",
            ]);
        }

        try {
            $mirror = $this->ledger->reverseReference(
                $reference,
                $data['business_date'] ?? null,
                $request->user()->id,
                $data['description'] ?? null,
            );
        } catch (RuntimeException $e) {
            abort(422, $e->getMessage());
        }

        return response()->json(['data' => ['reference' => $mirror, 'reversed' => $reference]], 201);
    }
}
