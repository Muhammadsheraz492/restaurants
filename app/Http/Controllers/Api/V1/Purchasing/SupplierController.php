<?php

namespace App\Http\Controllers\Api\V1\Purchasing;

use App\Http\Controllers\Api\V1\Customers\CustomerController;
use App\Http\Controllers\Controller;
use App\Models\GoodsReceipt;
use App\Models\PurchaseOrder;
use App\Models\Supplier;
use App\Models\SupplierPayment;
use App\Models\SupplierTransaction;
use App\Services\DocumentNumberService;
use App\Services\SupplierLedgerService;
use App\Services\SupplierPaymentService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * Supplier master data and the supplier statement (req Phase 6).
 *
 * `payment_terms_days` seeds each delivery's due date and therefore drives the
 * payables-ageing buckets; `current_balance` is what we owe right now, kept in
 * step by SupplierLedgerService as deliveries and payments land.
 */
class SupplierController extends Controller
{
    public function __construct(
        protected SupplierLedgerService $ledger,
        protected SupplierPaymentService $payments,
    ) {
    }

    public function index(Request $request): JsonResponse
    {
        $branchId = $request->attributes->get('branch_id');
        $rows = $this->filtered($request)->get()
            ->map(function (Supplier $supplier) use ($branchId) {
                $supplier->setAttribute('context_balance', $this->ledger->balance($supplier, $branchId));

                return $supplier;
            });

        $rows = match ($request->query('balance')) {
            'owing' => $rows->filter(fn (Supplier $s) => (int) $s->context_balance > 0),
            'settled' => $rows->filter(fn (Supplier $s) => (int) $s->context_balance <= 0),
            'credit' => $rows->filter(fn (Supplier $s) => (int) $s->context_balance < 0),
            'over_limit' => $rows->filter(fn (Supplier $s) => (int) $s->credit_limit > 0
                && (int) $s->context_balance > (int) $s->credit_limit),
            default => $rows,
        };

        $rows = match ($request->query('sort')) {
            'balance' => $rows->sortByDesc('context_balance'),
            'recent' => $rows->sortByDesc('created_at'),
            'code' => $rows->sortBy('code'),
            default => $rows->sortBy('name'),
        };

        return response()->json([
            'data' => $rows->values()->map(fn (Supplier $s) => $this->summary($s, $branchId)),
            'meta' => ['kpis' => $this->indexKpis($branchId)],
        ]);
    }

    /**
     * The list, filtered. Split out so the KPI row can be computed over the
     * whole book while the table shows the filtered slice.
     */
    protected function filtered(Request $request)
    {
        $query = Supplier::query()->search($request->query('q'));

        // `status` is the UI's single control for the active/inactive split;
        // `active_only` is kept for the older callers that still send it.
        $status = $request->query('status');
        if ($request->boolean('active_only') || $status === 'active') {
            $query->where('is_active', true);
        } elseif ($status === 'inactive') {
            $query->where('is_active', false);
        }

        if ($city = $request->query('city')) {
            $query->where('city', $city);
        }

        return $query;
    }

    /** Headline figures for the index — computed over every supplier.
     *
     * Payable is what we owe them; receivable is the money we hold with them
     * (an overpayment or a credit note), shown as a positive figure either way
     * so the cards never read as negative money.
     */
    protected function indexKpis(?int $branchId = null): array
    {
        $suppliers = Supplier::query()->get();
        $balances = $suppliers->map(fn (Supplier $supplier) => $this->ledger->balance($supplier, $branchId));

        return [
            'suppliers' => $suppliers->count(),
            'total' => $suppliers->count(),
            'active' => $suppliers->where('is_active', true)->count(),
            'payable' => (int) $balances->sum(fn (int $balance) => max(0, $balance)),
            'receivable' => (int) $balances->sum(fn (int $balance) => max(0, -$balance)),
        ];
    }

    /** Distinct cities on file, so the filter offers real options only. */
    public function filters(): JsonResponse
    {
        return response()->json([
            'data' => [
                'cities' => Supplier::query()
                    ->whereNotNull('city')->where('city', '!=', '')
                    ->distinct()->orderBy('city')->pluck('city'),
            ],
        ]);
    }

    public function store(Request $request): JsonResponse
    {
        $data = $this->validated($request);
        $branchId = $request->attributes->get('branch_id');

        if ((int) ($data['opening_balance'] ?? 0) !== 0 && $branchId === null) {
            throw ValidationException::withMessages([
                'opening_balance' => 'Select a specific branch before posting a supplier opening balance.',
            ]);
        }

        $supplier = app(DocumentNumberService::class)->locked(
            Supplier::class,
            fn () => Supplier::create($data + ['code' => Supplier::nextCode()]),
        );

        // What they were already owed the day they were entered. Posted once,
        // against Opening Balance Equity.
        $this->payments->postOpeningBalance($supplier, $request->user()->id, $branchId);

        return response()->json(['data' => $this->detail($supplier->fresh(), $branchId)], 201);
    }

    public function show(Request $request, Supplier $supplier): JsonResponse
    {
        return response()->json(['data' => $this->detail($supplier, $request->attributes->get('branch_id'))]);
    }

    public function update(Request $request, Supplier $supplier): JsonResponse
    {
        $data = $this->validated($request, $supplier);

        // The opening balance is captured once, when the supplier is created,
        // and posted straight to the books. It is not an editable field: the
        // journal entry behind it is already written, and letting someone type
        // a new number here would silently move a posted balance. A correction
        // is a payment or an adjustment, not an edit.
        unset($data['opening_balance'], $data['opening_balance_date']);

        $supplier->update($data);

        return response()->json(['data' => $this->detail($supplier->fresh(), $request->attributes->get('branch_id'))]);
    }

    public function destroy(Supplier $supplier): JsonResponse
    {
        // Suppliers are referenced by historical documents, so deactivate rather
        // than delete once anything has been bought from them.
        if ($supplier->hasHistory()) {
            $supplier->update(['is_active' => false]);

            return response()->json(['message' => 'Supplier has history and was deactivated instead of deleted.']);
        }

        $supplier->delete();

        return response()->json(['message' => 'Supplier deleted.']);
    }

    /**
     * The supplier statement — every event that moved the balance, with the
     * running total recomputed from the opening position so a date-filtered
     * window still reads correctly.
     */
    public function statement(Request $request, Supplier $supplier): JsonResponse
    {
        $statement = $this->ledger->statement(
            $supplier,
            $request->query('from'),
            $request->query('to'),
            $request->attributes->get('branch_id'),
        );

        $rows = $statement['rows'];

        if ($event = $request->query('event')) {
            $rows = $rows->where('event', $event)->values();
        }

        return response()->json([
            'data' => $rows->map(fn (SupplierTransaction $t) => [
                'id' => $t->id,
                'date' => optional($t->transaction_date)->toDateString(),
                'event' => $t->event,
                'event_label' => SupplierTransaction::events()[$t->event] ?? $t->event,
                'type' => $t->type,
                'debit' => $t->type === SupplierTransaction::TYPE_DEBIT ? (int) $t->amount : 0,
                'credit' => $t->type === SupplierTransaction::TYPE_CREDIT ? (int) $t->amount : 0,
                'running_balance' => (int) $t->getAttribute('running_balance'),
                'reference' => $t->reference,
                'journal_reference' => $t->journal_reference,
                'note' => $t->note,
                'branch' => $t->branch?->name,
                'user' => $t->creator?->name,
                'source_type' => class_basename((string) $t->source_type),
                'source_id' => $t->source_id,
            ])->values(),
            'meta' => [
                'opening' => $statement['opening'],
                'closing' => $statement['closing'],
                'debit' => (int) $rows->where('type', SupplierTransaction::TYPE_DEBIT)->sum('amount'),
                'credit' => (int) $rows->where('type', SupplierTransaction::TYPE_CREDIT)->sum('amount'),
                'events' => SupplierTransaction::events(),
            ],
        ]);
    }

    /** The documents behind the statement, for the tabs on the show page. */
    public function documents(Request $request, Supplier $supplier): JsonResponse
    {
        return response()->json([
            'data' => [
                'purchase_orders' => $supplier->purchaseOrders()->with('lines')->latest('id')->limit(100)->get()
                    ->map(fn (PurchaseOrder $po) => [
                        'id' => $po->id,
                        'number' => $po->number,
                        'reference' => $po->reference,
                        'status' => $po->status,
                        'status_label' => PurchaseOrder::statuses()[$po->status] ?? $po->status,
                        'expected_at' => optional($po->expected_at)->toDateString(),
                        'received_percent' => $po->receivedPercent(),
                        'total' => (int) $po->total,
                    ]),
                'goods_receipts' => $supplier->goodsReceipts()->with('purchaseOrder:id,number')->latest('id')->limit(100)->get()
                    ->map(fn (GoodsReceipt $grn) => [
                        'id' => $grn->id,
                        'number' => $grn->number,
                        'purchase_order' => $grn->purchaseOrder?->number,
                        'received_at' => optional($grn->received_at)->toDateString(),
                        'due_date' => optional($grn->due_date)->toDateString(),
                        'days_overdue' => $grn->daysOverdue(),
                        'reference' => $grn->reference,
                        'subtotal' => (int) $grn->subtotal,
                        'tax_total' => (int) $grn->tax_total,
                        'total' => (int) $grn->total,
                    ]),
                'payments' => $request->user()->can('purchasing.payments.view')
                    ? $supplier->payments()->with('branch:id,name')->latest('id')->limit(100)->get()
                        ->map(fn (SupplierPayment $p) => [
                            'id' => $p->id,
                            'number' => $p->number,
                            'branch_id' => $p->branch_id,
                            'branch' => $p->branch?->name,
                            'paid_at' => optional($p->paid_at)->toDateString(),
                            'amount' => (int) $p->amount,
                            'method' => $p->method,
                            'reference' => $p->reference,
                            'notes' => $p->notes,
                        ])
                    : collect(),
            ],
        ]);
    }

    protected function validated(Request $request, ?Supplier $supplier = null): array
    {
        $realPhone = function (string $attribute, $value, \Closure $fail) {
            if (! preg_match(CustomerController::PHONE_PATTERN, preg_replace('/[\s\-().]/', '', (string) $value))) {
                $fail(CustomerController::PHONE_MESSAGE);
            }
        };
        $realTaxNumber = function (string $attribute, $value, \Closure $fail) use ($supplier) {
            $value = trim((string) $value);
            if (! preg_match('/^[A-Za-z0-9][A-Za-z0-9 \-\/]*$/', $value) || preg_match_all('/\d/', $value) < 7) {
                $fail('Enter the tax number as issued, e.g. 1234567-8.');

                return;
            }
            $key = self::taxNumberKey($value);
            $taken = Supplier::whereNotNull('tax_number')
                ->when($supplier, fn ($q) => $q->whereKeyNot($supplier->id))
                ->get(['id', 'name', 'tax_number'])
                ->first(fn (Supplier $s) => self::taxNumberKey((string) $s->tax_number) === $key);
            if ($taken) {
                $fail("{$taken->name} already has this tax number.");
            }
        };

        return $request->validate([
            'name' => [
                'required', 'string', 'max:255',
                Rule::unique('suppliers', 'name')
                    ->where('tenant_id', $request->user()->tenant_id)
                    ->ignore($supplier?->id),
            ],
            // Contact
            'contact_name' => ['nullable', 'string', 'max:255'],
            'phone' => ['nullable', 'string', 'max:50', $realPhone],
            'mobile' => ['nullable', 'string', 'max:50', $realPhone],
            'email' => ['nullable', 'email', 'max:255'],
            'website' => ['nullable', 'string', 'max:255'],
            'address' => ['nullable', 'string', 'max:255'],
            'city' => ['nullable', 'string', 'max:100'],
            'state' => ['nullable', 'string', 'max:100'],
            'postal_code' => ['nullable', 'string', 'max:20'],
            'country' => ['nullable', 'string', 'max:100'],
            // Terms — money is whole paisa on the wire.
            'tax_number' => ['nullable', 'string', 'max:50', $realTaxNumber],
            'payment_terms_days' => ['nullable', 'integer', 'min:0', 'max:365'],
            'credit_limit' => ['nullable', 'integer', 'min:0'],
            'opening_balance' => ['nullable', 'integer', 'min:0', 'max:100000000000'],
            'opening_balance_date' => ['nullable', 'date'],
            // Bank
            'bank_name' => ['nullable', 'string', 'max:255'],
            'bank_branch' => ['nullable', 'string', 'max:255'],
            'bank_account_title' => ['nullable', 'string', 'max:255'],
            'bank_account_number' => ['nullable', 'string', 'max:100'],
            'bank_iban' => ['nullable', 'string', 'max:100'],
            'notes' => ['nullable', 'string', 'max:2000'],
            'is_active' => ['boolean'],
        ], [
            'name.unique' => 'A supplier with this name already exists — open that one instead.',
            'opening_balance.min' => 'Enter what this supplier was owed, 0 or more. An advance you paid them goes in as a supplier payment.',
            'opening_balance.max' => 'The opening balance cannot be more than Rs 1,000,000,000.',
        ]);
    }

    protected static function taxNumberKey(string $value): string
    {
        return strtoupper(preg_replace('/[^A-Za-z0-9]/', '', $value));
    }

    /** The row shape the index table and every supplier picker reads. */
    protected function summary(Supplier $s, ?int $branchId = null): array
    {
        $balance = $this->ledger->balance($s, $branchId);

        return [
            'id' => $s->id,
            'name' => $s->name,
            'code' => $s->code,
            'contact_name' => $s->contact_name,
            'phone' => $s->phone,
            'mobile' => $s->mobile,
            'email' => $s->email,
            'city' => $s->city,
            'payment_terms_days' => (int) $s->payment_terms_days,
            'credit_limit' => $s->credit_limit === null ? null : (int) $s->credit_limit,
            'current_balance' => $balance,
            'available_credit' => $s->credit_limit === null || (int) $s->credit_limit <= 0
                ? null
                : max(0, (int) $s->credit_limit - $balance),
            'over_limit' => (int) $s->credit_limit > 0 && $balance > (int) $s->credit_limit,
            'is_active' => (bool) $s->is_active,
        ];
    }

    /** Everything the show page needs in one round trip. */
    protected function detail(Supplier $s, ?int $branchId = null): array
    {
        $balance = $this->ledger->balance($s, $branchId);
        $ageing = $this->ledger->ageing($s, $branchId);

        return $this->summary($s, $branchId) + [
            'website' => $s->website,
            'address' => $s->address,
            'state' => $s->state,
            'postal_code' => $s->postal_code,
            'country' => $s->country,
            'full_address' => $s->fullAddress(),
            'tax_number' => $s->tax_number,
            'opening_balance' => (int) $s->opening_balance,
            'opening_balance_date' => optional($s->opening_balance_date)->toDateString(),
            'opening_balance_locked' => $s->opening_balance_posted_at !== null,
            'bank_name' => $s->bank_name,
            'bank_branch' => $s->bank_branch,
            'bank_account_title' => $s->bank_account_title,
            'bank_account_number' => $s->bank_account_number,
            'bank_iban' => $s->bank_iban,
            'notes' => $s->notes,
            'created_at' => optional($s->created_at)->toDateString(),
            'kpis' => [
                'balance' => $balance,
                // Money sitting with this supplier — an advance we hold.
                'receivable' => max(0, -$balance),
                'deliveries' => $s->goodsReceipts()->count(),
                'purchased_total' => (int) $s->goodsReceipts()->sum('total'),
                'paid_total' => (int) $s->payments()->sum('amount'),
                'open_orders' => $s->purchaseOrders()->whereNotIn('status', [
                    PurchaseOrder::STATUS_RECEIVED, PurchaseOrder::STATUS_CANCELLED,
                ])->count(),
                'last_receipt_at' => optional($s->goodsReceipts()->max('received_at'))
                    ? substr((string) $s->goodsReceipts()->max('received_at'), 0, 10)
                    : null,
            ],
            'ageing' => $ageing,
        ];
    }
}
