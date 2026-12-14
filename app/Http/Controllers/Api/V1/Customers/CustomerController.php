<?php

namespace App\Http\Controllers\Api\V1\Customers;

use App\Services\BusinessDayService;
use App\Http\Controllers\Concerns\PagedIndex;
use App\Http\Controllers\Controller;
use App\Models\Branch;
use App\Models\Customer;
use App\Models\CustomerAddress;
use App\Models\CustomerPayment;
use App\Models\CustomerTransaction;
use App\Models\Order;
use App\Services\CustomerAccountService;
use App\Services\DocumentNumberService;
use App\Services\CustomerLedgerService;
use App\Services\CustomerService;
use App\Services\LoyaltyService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * Customers — both halves of them.
 *
 * At the till a customer is a phone number: `lookup` is the one-hop call that
 * turns a number into a name, their addresses, their points and their recent
 * orders (req Phase 9).
 *
 * In the back office the same record is an ACCOUNT: a code, a credit limit, an
 * opening balance and a statement that reconciles against Accounts Receivable.
 * That half deliberately mirrors SupplierController, because it is the same
 * problem in the opposite direction.
 */
class CustomerController extends Controller
{
    /**
     * A real phone number once spaces and dashes are dropped: 7 to 15 digits
     * with an optional leading + for a country code. The till looks customers
     * up by it, so letters or a 3-digit number would make a useless record.
     */
    public const PHONE_PATTERN = '/^\+?[0-9]{7,15}$/';

    public const PHONE_MESSAGE = 'Enter a real phone number, e.g. 0300 1234567 or +92 300 1234567.';

    use PagedIndex;

    public function __construct(
        protected CustomerService $customers,
        protected LoyaltyService $loyalty,
        protected CustomerLedgerService $ledger,
        protected CustomerAccountService $accounts,
    ) {
    }

    public function index(Request $request): JsonResponse
    {
        $branchId = $request->attributes->get('branch_id');
        [$rows, $pagination] = $this->pageOf($request, $this->filtered($request, $branchId), 500, [
            'name' => 'name',
            'receivable' => 'branch_balance',
            'payable' => '-branch_balance',
        ]);

        return response()->json([
            'data' => $rows->map(fn (Customer $c) => $this->summary($c, $branchId)),
            'meta' => ['kpis' => $this->indexKpis($branchId), 'pagination' => $pagination],
        ]);
    }

    /**
     * The list, filtered. Split out so the KPI row can be computed over the
     * whole book while the table shows the filtered slice.
     */
    protected function filtered(Request $request, ?int $branchId = null)
    {
        $visibleBranchIds = $request->user()?->accessibleBranchIds();
        $query = Customer::query()->with([
            'loyaltyAccount',
            'branch',
            'branches' => fn ($branches) => $branches
                ->when($visibleBranchIds !== null, fn ($q) => $q->whereIn('branches.id', $visibleBranchIds->all())),
        ])->search($request->query('q'));
        $balanceExpression = $this->balanceExpression($branchId);

        $query->select('customers.*')->selectRaw("{$balanceExpression} AS branch_balance");

        $status = $request->query('status');
        if ($request->boolean('active_only') || $status === 'active') {
            $query->where('is_active', true);
        } elseif ($status === 'inactive') {
            $query->where('is_active', false);
        }

        match ($request->query('balance')) {
            'owing' => $query->whereRaw("{$balanceExpression} > 0"),
            'settled' => $query->whereRaw("{$balanceExpression} = 0"),
            // The restaurant is holding their money — a deposit paid ahead.
            'credit' => $query->whereRaw("{$balanceExpression} < 0"),
            'over_limit' => $query->whereNotNull('credit_limit')
                ->where('credit_limit', '>', 0)
                ->whereRaw("{$balanceExpression} > credit_limit"),
            default => null,
        };

        if ($group = $request->query('customer_group')) {
            $query->where('customer_group', $group);
        }

        $sort = match ($request->query('sort')) {
            'balance' => ['branch_balance', 'desc'],
            'spend' => ['total_spend', 'desc'],
            'recent' => ['last_order_at', 'desc'],
            'code' => ['code', 'asc'],
            default => ['name', 'asc'],
        };

        return $query->orderBy($sort[0], $sort[1]);
    }

    /** SQL expression used by branch-specific filters and server sorting. */
    protected function balanceExpression(?int $branchId): string
    {
        $branchIds = $branchId !== null
            ? collect([(int) $branchId])
            : auth()->user()?->branchIdsForCurrentContext();

        if ($branchIds === null) {
            return 'customers.current_balance';
        }

        if ($branchIds->isEmpty()) {
            return '0';
        }

        $ids = $branchIds->map(fn ($id) => (int) $id)->implode(',');

        return "(SELECT COALESCE(SUM(CASE WHEN customer_transactions.type = 'debit' THEN customer_transactions.amount ELSE -customer_transactions.amount END), 0) FROM customer_transactions WHERE customer_transactions.customer_id = customers.id AND (customer_transactions.branch_id IN ({$ids}) OR customer_transactions.branch_id IS NULL))";
    }

    /**
     * Headline figures for the index — computed over every customer, not the
     * filtered page, so the cards describe the book rather than the view.
     *
     * `receivable` is what customers owe us; `deposits` is money we are holding
     * for them, shown positive so a card never reads as negative money.
     */
    protected function indexKpis(?int $branchId = null): array
    {
        $customers = Customer::query()->get(['id', 'is_active', 'credit_limit', 'current_balance']);
        $balances = $customers->mapWithKeys(fn (Customer $customer) => [
            $customer->id => $customer->balanceForBranch($branchId),
        ]);

        $overLimit = $customers->filter(fn (Customer $customer) =>
            $customer->credit_limit !== null
            && (int) $customer->credit_limit > 0
            && $balances[$customer->id] > (int) $customer->credit_limit
        )->count();

        return [
            'customers' => $customers->count(),
            'total' => $customers->count(),
            'active' => $customers->where('is_active', true)->count(),
            'on_credit' => $customers->filter(fn (Customer $customer) => $customer->credit_limit === null || (int) $customer->credit_limit > 0)->count(),
            'receivable' => (int) $balances->sum(fn (int $balance) => max(0, $balance)),
            'deposits' => (int) $balances->sum(fn (int $balance) => max(0, -$balance)),
            'over_limit' => $overLimit,
        ];
    }

    /** Distinct groups on file, so the filter offers real options only. */
    public function filters(): JsonResponse
    {
        return response()->json([
            'data' => [
                'groups' => Customer::query()
                    ->whereNotNull('customer_group')->where('customer_group', '!=', '')
                    ->distinct()->orderBy('customer_group')->pluck('customer_group'),
                'methods' => CustomerPayment::METHODS,
            ],
        ]);
    }

    /** Phone-first lookup for the till. Creates the customer when asked to. */
    public function lookup(Request $request): JsonResponse
    {
        $data = $request->validate([
            'phone' => ['required', 'string', 'max:64'],
            'create' => ['sometimes', 'boolean'],
            'name' => ['sometimes', 'nullable', 'string', 'max:255'],
        ]);

        $phone = $this->customers->normalisePhone($data['phone']);
        $branchId = $request->attributes->get('branch_id');
        $customer = Customer::with(['addresses.zone', 'loyaltyAccount', 'branches'])
            ->where('phone', $phone)
            ->first();

        $created = false;
        if (! $customer && ($data['create'] ?? false)) {
            // Searching may use part of a number; creating needs a real one.
            if (! preg_match(self::PHONE_PATTERN, $phone)) {
                throw ValidationException::withMessages(['phone' => self::PHONE_MESSAGE]);
            }
            $customer = $this->customers->findOrCreateByPhone($phone, [
                'name' => $data['name'] ?? null,
                'branch_id' => $branchId,
            ]);
            $customer->load(['addresses.zone', 'loyaltyAccount', 'branches']);
            $created = true;
        }

        if (! $customer) {
            return response()->json(['data' => null, 'meta' => ['phone' => $phone, 'found' => false], 'toast' => false]);
        }

        return response()->json([
            'data' => $this->payload($customer, $branchId),
            'meta' => ['phone' => $phone, 'found' => true],
        ] + ($created ? ['message' => 'Customer added.'] : ['toast' => false]));
    }

    public function show(Customer $customer): JsonResponse
    {
        return response()->json([
            'data' => $this->payload($customer, request()->attributes->get('branch_id'), true),
        ]);
    }

    public function store(Request $request): JsonResponse
    {
        $data = $this->validated($request);
        $branchId = $this->branchId($request);
        $branchIds = $this->branchIds($request, $data['branch_ids'] ?? [], $branchId);
        unset($data['branch_ids']);
        $data['phone'] = $this->customers->normalisePhone($data['phone']);
        $data['branch_id'] = $branchId;

        $customer = app(DocumentNumberService::class)->locked(
            Customer::class,
            fn () => Customer::create($data + ['code' => Customer::nextCode()]),
        );
        $customer->syncBranchMemberships($branchIds, $branchId);

        // What they already owed the day they were entered. Posted once,
        // against Opening Balance Equity.
        $this->accounts->postOpeningBalance($customer, $request->user()->id, $branchId);

        return response()->json(['data' => $this->payload($customer->fresh(['branches']), $branchId)], 201);
    }

    public function update(Request $request, Customer $customer): JsonResponse
    {
        $data = $this->validated($request, $customer);
        $branchId = $this->branchId($request);
        $branchIds = $request->has('branch_ids')
            ? $this->branchIds($request, $data['branch_ids'] ?? [], $branchId)
            : null;
        unset($data['branch_ids']);

        if (isset($data['phone'])) {
            $data['phone'] = $this->customers->normalisePhone($data['phone']);
        }

        // The opening balance is captured once, when the customer is created,
        // and posted straight to the books. It is not an editable field: the
        // journal entry behind it is already written, and letting someone type
        // a new number here would silently move a posted balance. A correction
        // is a receipt or an adjustment, not an edit.
        unset($data['opening_balance'], $data['opening_balance_date']);

        $customer->update($data);
        if ($branchIds !== null) {
            $customer->syncBranchMemberships($branchIds, $customer->branch_id ?: $branchId);
        }

        return response()->json(['data' => $this->payload($customer->fresh(['branches']), $branchId)]);
    }

    public function destroy(Customer $customer): JsonResponse
    {
        // Customers are referenced by historical orders and statement rows, so
        // deactivate rather than delete once anything has happened on the tab.
        if ($customer->hasHistory()) {
            $customer->update(['is_active' => false]);

            return response()->json(['message' => 'Customer has history and was deactivated instead of deleted.']);
        }

        $customer->delete();

        return response()->json(['message' => 'Customer deleted.']);
    }

    /**
     * The customer statement — every event that moved the balance, with the
     * running total recomputed from the opening position so a date-filtered
     * window still reads correctly.
     */
    public function statement(Request $request, Customer $customer): JsonResponse
    {
        $statement = $this->ledger->statement(
            $customer,
            $request->query('from'),
            $request->query('to'),
            $request->attributes->get('branch_id'),
        );

        $rows = $statement['rows'];

        if ($event = $request->query('event')) {
            $rows = $rows->where('event', $event)->values();
        }

        return response()->json([
            'data' => $rows->map(fn (CustomerTransaction $t) => [
                'id' => $t->id,
                'date' => optional($t->transaction_date)->toDateString(),
                'event' => $t->event,
                'event_label' => CustomerTransaction::events()[$t->event] ?? $t->event,
                'type' => $t->type,
                'debit' => $t->type === CustomerTransaction::TYPE_DEBIT ? (int) $t->amount : 0,
                'credit' => $t->type === CustomerTransaction::TYPE_CREDIT ? (int) $t->amount : 0,
                'running_balance' => (int) $t->getAttribute('running_balance'),
                'reference' => $t->reference,
                'journal_reference' => $t->journal_reference,
                'note' => $t->note,
                'branch' => $t->branch?->name,
                'user' => $t->creator?->name,
                'order_id' => $t->order_id,
                'source_type' => class_basename((string) $t->source_type),
                'source_id' => $t->source_id,
            ])->values(),
            'meta' => [
                'opening' => $statement['opening'],
                'closing' => $statement['closing'],
                'debit' => (int) $rows->where('type', CustomerTransaction::TYPE_DEBIT)->sum('amount'),
                'credit' => (int) $rows->where('type', CustomerTransaction::TYPE_CREDIT)->sum('amount'),
                'events' => CustomerTransaction::events(),
            ],
        ]);
    }

    /** The documents behind the statement, for the tabs on the show page. */
    public function documents(Customer $customer): JsonResponse
    {
        return response()->json([
            'data' => [
                'orders' => $customer->orders()->latest('created_at')->limit(100)->get()
                    ->map(fn (Order $o) => [
                        'id' => $o->id,
                        'order_number' => $o->order_number,
                        'order_type' => $o->order_type,
                        'status' => $o->status,
                        'total' => (int) $o->total,
                        'created_at' => BusinessDayService::localTime($o->created_at),
                        'completed_at' => BusinessDayService::localTime($o->completed_at),
                    ]),
                'payments' => $customer->payments()->with('branch:id,name')->latest('id')->limit(100)->get()
                    ->map(fn (CustomerPayment $p) => $this->receiptPayload($p)),
            ],
        ]);
    }

    /** Past orders — what the till shows when a regular calls. */
    public function history(Customer $customer): JsonResponse
    {
        return response()->json([
            'data' => $this->customers->history($customer)->map(fn (Order $o) => [
                'id' => $o->id,
                'order_number' => (int) $o->order_number,
                'order_type' => $o->order_type,
                'status' => $o->status,
                'total' => (int) $o->total,
                'created_at' => BusinessDayService::localTime($o->created_at),
            ]),
        ]);
    }

    /* ---- Addresses ------------------------------------------------------ */

    public function storeAddress(Request $request, Customer $customer): JsonResponse
    {
        $data = $this->addressRules($request);

        $address = $customer->addresses()->create($data + ['tenant_id' => $customer->tenant_id]);
        $this->enforceSingleDefault($customer, $address);

        return response()->json(['data' => $this->payload($customer->fresh(['addresses.zone', 'loyaltyAccount', 'branches']), $request->attributes->get('branch_id'))], 201);
    }

    public function updateAddress(Request $request, Customer $customer, CustomerAddress $address): JsonResponse
    {
        abort_unless((int) $address->customer_id === (int) $customer->id, 404);

        $address->update($this->addressRules($request));
        $this->enforceSingleDefault($customer, $address);

        return response()->json(['data' => $this->payload($customer->fresh(['addresses.zone', 'loyaltyAccount', 'branches']), $request->attributes->get('branch_id'))]);
    }

    public function destroyAddress(Customer $customer, CustomerAddress $address): JsonResponse
    {
        abort_unless((int) $address->customer_id === (int) $customer->id, 404);

        $address->delete();

        return response()->json(['message' => 'Address deleted.']);
    }

    protected function addressRules(Request $request): array
    {
        return $request->validate([
            'label' => ['nullable', 'string', 'max:50'],
            'line1' => ['required', 'string', 'max:255'],
            'line2' => ['nullable', 'string', 'max:255'],
            'area' => ['nullable', 'string', 'max:255'],
            'city' => ['nullable', 'string', 'max:255'],
            'directions' => ['nullable', 'string', 'max:255'],
            'delivery_zone_id' => ['nullable', Rule::exists('delivery_zones', 'id')
                ->where('tenant_id', $request->user()->tenant_id)
                ->where(fn ($q) => $q->whereNull('branch_id')->orWhere('branch_id', $request->attributes->get('branch_id')))],
            'is_default' => ['boolean'],
        ]);
    }

    /** Only one address can be the default. */
    protected function enforceSingleDefault(Customer $customer, CustomerAddress $address): void
    {
        if (! $address->is_default) {
            return;
        }

        $customer->addresses()->where('id', '!=', $address->id)->update(['is_default' => false]);
    }

    /* ---- Validation and payloads ---------------------------------------- */

    protected function validated(Request $request, ?Customer $customer = null): array
    {
        $tenantId = $request->user()->tenant_id;
        if ($request->filled('phone')) {
            $request->merge(['phone' => $this->customers->normalisePhone($request->input('phone'))]);
        }

        // The phone is the till's key, so two records must never share one.
        $uniquePhone = Rule::unique('customers', 'phone')
            ->where('tenant_id', $tenantId)
            ->ignore($customer?->id);

        $rules = [
            'name' => $customer
                ? ['sometimes', 'required', 'string', 'max:255']
                : ['required', 'string', 'max:255'],
            // The till looks customers up by this number, so it has to be a
            // real one: 7 to 15 digits once spaces and dashes are dropped, with
            // an optional leading + for a country code.
            'phone' => [$customer ? 'sometimes' : 'required', 'string', 'max:64', 'regex:'.self::PHONE_PATTERN, $uniquePhone],
            'email' => ['nullable', 'email', 'max:255'],
            'customer_group' => ['nullable', 'string', 'max:100'],
            'tax_number' => ['nullable', 'string', 'max:50'],
            // Terms — money is whole paisa on the wire.
            'payment_terms_days' => ['nullable', 'integer', 'min:0', 'max:365'],
            // Null is a deliberate value here: unlimited credit.
            'credit_limit' => ['nullable', 'integer', 'min:0'],
            // Only meaningful on create — update() drops it, because by then it
            // is already posted to the books.
            'opening_balance' => $customer
                ? ['nullable', 'integer']
                : ['nullable', 'integer', $this->withinCreditLimit($request)],
            'opening_balance_date' => ['nullable', 'date'],
            'notes' => ['nullable', 'string', 'max:2000'],
            'is_active' => ['boolean'],
            'branch_ids' => ['sometimes', 'array'],
            'branch_ids.*' => ['integer', 'distinct'],
        ];

        return $request->validate($rules, [
            'phone.regex' => self::PHONE_MESSAGE,
        ]);
    }

    protected function branchId(Request $request): int
    {
        $branchId = $request->attributes->get('branch_id');
        abort_unless($branchId, 422, 'Select a specific branch before creating or updating a customer.');

        return (int) $branchId;
    }

    /** Validate branch membership against the user's accessible branches. */
    protected function branchIds(Request $request, array $branchIds, int $currentBranchId): array
    {
        $ids = collect($branchIds)
            ->filter(fn ($id) => $id !== null && $id !== '')
            ->map(fn ($id) => (int) $id)
            ->filter()
            ->unique()
            ->values();

        if ($ids->isEmpty()) {
            $ids = collect([$currentBranchId]);
        }

        $available = $request->user()->accessibleBranches()->pluck('id')->map(fn ($id) => (int) $id);
        if ($ids->diff($available)->isNotEmpty()) {
            throw ValidationException::withMessages([
                'branch_ids' => 'One or more selected branches are not available to you.',
            ]);
        }

        if (! $ids->contains($currentBranchId)) {
            $ids->push($currentBranchId);
        }

        return $ids->unique()->values()->all();
    }

    /**
     * An opening balance is a tab the customer walks in already carrying, so it
     * has to fit under the same ceiling every later bill does — otherwise the
     * account is over its limit from the first day and checkout refuses the next
     * thing added to it.
     *
     * A null limit is unlimited and has no ceiling to breach; a negative opening
     * balance is money paid ahead, which is not a tab at all.
     */
    protected function withinCreditLimit(Request $request): callable
    {
        return function (string $attribute, $value, callable $fail) use ($request) {
            $limit = $request->input('credit_limit');

            if (! $request->exists('credit_limit') || $limit === null || (int) $value <= 0) {
                return;
            }

            if ((int) $value > (int) $limit) {
                $fail('The opening balance cannot be more than the credit limit.');
            }
        };
    }

    /** Only branch memberships visible to the current user are returned. */
    protected function visibleBranches(Customer $customer, bool $currentContext = false)
    {
        $branches = $customer->branches;
        $visibleBranchIds = $currentContext
            ? auth()->user()?->branchIdsForCurrentContext()
            : auth()->user()?->accessibleBranchIds();

        return $visibleBranchIds === null
            ? $branches
            : $branches->whereIn('id', $visibleBranchIds->all())->values();
    }

    /** The row shape the index table and every customer picker reads. */
    protected function summary(Customer $c, ?int $branchId = null, bool $currentContext = false): array
    {
        $balance = (int) ($c->getAttribute('branch_balance') ?? $c->balanceForBranch($branchId));
        $branches = $this->visibleBranches($c, $currentContext);
        $primary = $branches->firstWhere('id', (int) $c->branch_id) ?? $branches->first();

        return [
            'id' => $c->id,
            'name' => $c->name,
            'code' => $c->code,
            'phone' => $c->phone,
            'email' => $c->email,
            'customer_group' => $c->customer_group,
            'payment_terms_days' => (int) $c->payment_terms_days,
            'credit_limit' => $c->credit_limit === null ? null : (int) $c->credit_limit,
            'current_balance' => $balance,
            'available_credit' => $c->availableCredit($branchId),
            'over_limit' => $c->hasExceededCreditLimit($branchId),
            'allows_credit' => $c->allowsCredit(),
            'branch_id' => $primary?->id,
            'branch' => $primary?->only(['id', 'name', 'code']),
            'branches' => $branches->map(fn (Branch $branch) => [
                'id' => $branch->id,
                'name' => $branch->name,
                'code' => $branch->code,
            ])->values()->all(),
            'branch_ids' => $branches->pluck('id')->map(fn ($id) => (int) $id)->values()->all(),
            'orders_count' => (int) $c->orders_count,
            'total_spend' => (int) $c->total_spend,
            'is_repeat' => $c->isRepeat(),
            'points' => (int) ($c->loyaltyAccount?->points_balance ?? 0),
            'last_order_at' => BusinessDayService::localTime($c->last_order_at),
            'is_active' => (bool) $c->is_active,
        ];
    }

    /**
     * Everything a customer's page needs in one round trip — the account, the
     * loyalty position, the addresses and the ageing of what they owe.
     */
    protected function payload(Customer $c, ?int $branchId = null, bool $currentContext = false): array
    {
        $c->loadMissing(['addresses.zone', 'loyaltyAccount', 'branch', 'branches']);
        $account = $c->loyaltyAccount;

        $balance = $c->balanceForBranch($branchId);

        return $this->summary($c, $branchId, $currentContext) + [
            'tax_number' => $c->tax_number,
            'notes' => $c->notes,
            'opening_balance' => (int) $c->opening_balance,
            'opening_balance_date' => optional($c->opening_balance_date)->toDateString(),
            'opening_balance_locked' => $c->opening_balance_posted_at !== null,
            'due_date' => $c->dueDate($branchId),
            'first_order_at' => BusinessDayService::localTime($c->first_order_at),
            'created_at' => optional($c->created_at)->toDateString(),
            'kpis' => [
                'balance' => $balance,
                // Money sitting with us — a deposit they paid ahead.
                'deposit' => max(0, -$balance),
                'orders' => (int) $c->orders_count,
                'spend' => (int) $c->total_spend,
                'charged_total' => (int) $c->transactions()->where('type', CustomerTransaction::TYPE_DEBIT)->sum('amount'),
                'received_total' => (int) $c->payments()->whereNull('reversed_at')->sum('amount'),
                'last_receipt_at' => ($last = $c->payments()->whereNull('reversed_at')->max('received_at'))
                    ? substr((string) $last, 0, 10)
                    : null,
            ],
            'ageing' => $this->ledger->ageing($c, $branchId),
            'loyalty' => [
                'points' => (int) ($account?->points_balance ?? 0),
                'lifetime_points' => (int) ($account?->lifetime_points ?? 0),
                'value' => (int) ($account?->valueInPaisa() ?? 0),
                'point_value_paisa' => (int) config('loyalty.point_value_paisa', 100),
                'min_redeem_points' => (int) config('loyalty.min_redeem_points', 50),
            ],
            'addresses' => $c->addresses->map(fn (CustomerAddress $a) => [
                'id' => $a->id,
                'label' => $a->label,
                'line1' => $a->line1,
                'line2' => $a->line2,
                'area' => $a->area,
                'city' => $a->city,
                'directions' => $a->directions,
                'one_line' => $a->oneLine(),
                'delivery_zone_id' => $a->delivery_zone_id,
                'zone' => $a->zone?->name,
                'delivery_fee' => (int) ($a->zone?->delivery_fee ?? 0),
                'is_default' => (bool) $a->is_default,
            ])->values()->all(),
        ];
    }

    protected function receiptPayload(CustomerPayment $p): array
    {
        return [
            'id' => $p->id,
            'number' => $p->number,
            'customer_id' => $p->customer_id,
            'customer' => $p->customer?->name,
            'branch_id' => $p->branch_id,
            'branch' => $p->branch?->name,
            'received_at' => optional($p->received_at)->toDateString(),
            'amount' => (int) $p->amount,
            'method' => $p->method,
            'reference' => $p->reference,
            'bank_name' => $p->bank_name,
            'cheque_number' => $p->cheque_number,
            'cheque_date' => optional($p->cheque_date)->toDateString(),
            'notes' => $p->notes,
            'status' => $p->reversed_at ? 'reversed' : 'posted',
            'reversed_at' => BusinessDayService::localTime($p->reversed_at),
            'reversal_reason' => $p->reversal_reason,
        ];
    }
}
