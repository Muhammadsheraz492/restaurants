<?php

namespace App\Http\Controllers\Api\V1\Accounting;

use App\Http\Controllers\Controller;
use App\Models\CashMovement;
use App\Models\Expense;
use App\Models\ExpenseCategory;
use App\Services\BusinessDayService;
use App\Services\CashMovementService;
use App\Services\DocumentNumberService;
use App\Services\LedgerService;
use App\Services\RegisterSessionService;
use App\Support\Roles;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

/**
 * Expenses and their categories (req Phase 10). An expense paid in cash is
 * ALSO written into the open drawer as a petty-cash-out movement, so the till
 * reconciles against money that actually left it.
 *
 * An expense recorded as **credit** is UNPAID — no money moves, but the cost
 * is accrued the day it is recorded (Dr Expense / Cr Accrued Expenses), so
 * the P&L and the liabilities are right before it is paid. The Pay action
 * only clears that liability. While unpaid it can be edited (the accrual is
 * reversed and rebooked) or deleted (the accrual is reversed); once paid it
 * is locked, exactly like the reference app.
 */
class ExpenseController extends Controller
{
    /** Methods that settle an expense NOW (credit is the unpaid draft). */
    public const PAYMENT_METHODS = ['cash', 'bank', 'cheque', 'other'];

    public function __construct(
        protected DocumentNumberService $numbers,
        protected BusinessDayService $businessDays,
        protected LedgerService $ledger,
        protected CashMovementService $cash,
        protected RegisterSessionService $sessions,
    ) {
    }

    public function index(Request $request): JsonResponse
    {
        $query = Expense::with(['category', 'branch'])->latest('business_date')->latest('id');

        if ($from = $request->query('from')) {
            $query->whereDate('business_date', '>=', $from);
        }
        if ($to = $request->query('to')) {
            $query->whereDate('business_date', '<=', $to);
        }
        if ($categoryId = $request->query('expense_category_id')) {
            $query->where('expense_category_id', $categoryId);
        }
        if ($method = $request->query('payment_method')) {
            $query->where('payment_method', $method);
        }
        if ($q = trim((string) $request->query('q'))) {
            $query->where(fn ($w) => $w->where('number', 'like', "%{$q}%")
                ->orWhere('paid_to', 'like', "%{$q}%")
                ->orWhere('description', 'like', "%{$q}%")
                ->orWhere('reference', 'like', "%{$q}%")
                ->orWhereHas('category', fn ($c) => $c->where('name', 'like', "%{$q}%")));
        }

        $rows = $query->limit(300)->get();

        return response()->json([
            'data' => $rows->map(fn (Expense $e) => [
                'id' => $e->id,
                'branch_id' => $e->branch_id,
                'branch' => $e->branch?->name,
                'number' => $e->number,
                'business_date' => optional($e->business_date)->toDateString(),
                'category' => $e->category?->name,
                'category_id' => $e->expense_category_id,
                'bucket' => $e->category?->bucket,
                'amount' => (int) $e->amount,
                'paid_to' => $e->paid_to,
                'payment_method' => $e->payment_method,
                'reference' => $e->reference,
                'description' => $e->description,
                'from_drawer' => $e->cash_movement_id !== null,
                // Credit = recorded but not yet paid; nothing else is locked
                // the way the reference app locks paid rows.
                'status' => $e->payment_method === Expense::METHOD_CREDIT ? 'unpaid' : 'paid',
            ]),
            // The summary the header reads (mirrors the reference app's cards).
            'meta' => [
                'total' => (int) $rows->sum('amount'),
                'count' => $rows->count(),
                'average' => $rows->count() ? (int) round($rows->avg('amount')) : 0,
                'largest' => $rows->count() ? (int) $rows->max('amount') : 0,
                'unpaid_total' => (int) $rows->where('payment_method', Expense::METHOD_CREDIT)->sum('amount'),
                'from' => $from,
                'to' => $to,
                'branch' => $this->branchContext($request),
            ],
        ]);
    }

    public function store(Request $request): JsonResponse
    {
        $tenantId = $request->user()->tenant_id;

        $data = $request->validate([
            'expense_category_id' => ['nullable', Rule::exists('expense_categories', 'id')->where('tenant_id', $tenantId)],
            'business_date' => $this->dateRules($request),
            'amount' => ['required', 'integer', 'min:1'],
            'paid_to' => ['nullable', 'string', 'max:255'],
            'payment_method' => ['nullable', Rule::in([...self::PAYMENT_METHODS, Expense::METHOD_CREDIT])],
            'reference' => ['nullable', 'string', 'max:255'],
            'description' => ['nullable', 'string', 'max:255'],
            // Cash expenses can be taken straight out of the open drawer.
            'from_drawer' => ['sometimes', 'boolean'],
        ], $this->dateMessages());

        $this->assertCategoryAvailable($data['expense_category_id'] ?? null);
        $branchId = $request->attributes->get('branch_id');

        // An unpaid (credit) expense does not leave the till, so it cannot be
        // taken out of the drawer yet — that happens when it is paid.
        abort_if(
            ($data['payment_method'] ?? 'cash') === Expense::METHOD_CREDIT && ($data['from_drawer'] ?? false),
            422,
            'A credit expense is not paid yet — choose Cash and take it from the drawer when you settle it.',
        );

        $businessDate = $data['business_date']
            ?? $this->businessDays->businessDateFor($tenantId, $branchId)->toDateString();

        if (($data['payment_method'] ?? 'cash') !== Expense::METHOD_CREDIT && ! ($data['from_drawer'] ?? false)) {
            $this->ledger->assertCashCovers(
                $this->ledger->cashAccountFor($data['payment_method'] ?? 'cash'),
                (int) $data['amount'],
                $request->boolean('confirm_overdraw'),
                $request->user()->id,
                'expense',
            );
        }

        $expense = $this->numbers->locked(Expense::class, fn () => DB::transaction(function () use ($data, $request, $businessDate, $branchId) {
            $expense = Expense::create([
                'branch_id' => $branchId,
                'expense_category_id' => $data['expense_category_id'] ?? null,
                'number' => $this->numbers->next(Expense::class, 'EXP-'),
                'business_date' => $businessDate,
                'amount' => (int) $data['amount'],
                'paid_to' => $data['paid_to'] ?? null,
                'payment_method' => $data['payment_method'] ?? 'cash',
                'reference' => $data['reference'] ?? null,
                'description' => $data['description'] ?? null,
                'created_by' => $request->user()->id,
            ]);

            // A credit expense is a cost now and a debt until paid: it is
            // accrued today and paying it later only clears the liability.
            if (($data['payment_method'] ?? 'cash') === Expense::METHOD_CREDIT) {
                $this->ledger->accrueExpense($expense, $request->user()->id);

                return $expense;
            }

            if ($data['from_drawer'] ?? false) {
                $session = $this->sessions->activeFor($request->user());
                abort_if($session === null, 422, 'Open a cash drawer before paying an expense from it.');

                $movement = $this->cash->record(
                    $session,
                    CashMovement::TYPE_PETTY_CASH_OUT,
                    (int) $data['amount'],
                    $request->user(),
                    'expense',
                    $expense->number.($expense->paid_to ? ' — '.$expense->paid_to : ''),
                );

                $expense->update(['cash_movement_id' => $movement->id]);
            }

            // Every paid expense hits the ledger, drawer or not.
            $this->ledger->postExpense($expense, $request->user()->id);

            return $expense;
        }));

        return response()->json(['data' => ['id' => $expense->id, 'number' => $expense->number]], 201);
    }

    /**
     * Settle an unpaid (credit) expense: pick how it is paid now, optionally
     * take it out of the open drawer, and clear what it owes in the ledger.
     * Paid expenses are locked afterwards.
     */
    public function pay(Request $request, Expense $expense): JsonResponse
    {
        $data = $request->validate([
            'payment_method' => ['required', Rule::in(self::PAYMENT_METHODS)],
            'from_drawer' => ['sometimes', 'boolean'],
        ]);

        if (! ($data['from_drawer'] ?? false) && $expense->isUnpaid()) {
            $this->ledger->assertCashCovers(
                $this->ledger->cashAccountFor($data['payment_method']),
                (int) $expense->amount,
                $request->boolean('confirm_overdraw'),
                $request->user()->id,
                'expense '.$expense->number,
            );
        }

        DB::transaction(function () use ($data, $request, $expense) {
            $expense = Expense::query()
                ->lockForUpdate()
                ->findOrFail($expense->getKey());

            abort_unless($expense->isUnpaid(), 422, 'Only unpaid (credit) expenses can be paid.');

            if ($data['from_drawer'] ?? false) {
                $session = $this->sessions->activeFor($request->user());
                abort_if($session === null, 422, 'Open a cash drawer before paying an expense from it.');

                $movement = $this->cash->record(
                    $session,
                    CashMovement::TYPE_PETTY_CASH_OUT,
                    (int) $expense->amount,
                    $request->user(),
                    'expense',
                    $expense->number.($expense->paid_to ? ' — '.$expense->paid_to : ''),
                );

                $expense->cash_movement_id = $movement->id;
            }

            // The method decides which side cash leaves on, so it is set
            // before the expense is posted.
            $expense->payment_method = $data['payment_method'];
            $expense->save();

            $this->ledger->settleExpense($expense,
                $this->businessDays->businessDateFor($expense->tenant_id, $expense->branch_id)->toDateString(), $request->user()->id,);
        });

        return response()->json(['data' => ['id' => $expense->id, 'number' => $expense->number, 'status' => 'paid']]);
    }

    /** Edit an unpaid (credit) expense — the one kind not yet paid out. */
    public function update(Request $request, Expense $expense): JsonResponse
    {
        abort_unless($expense->isUnpaid(), 422, 'Only unpaid (credit) expenses can be edited.');

        $tenantId = $request->user()->tenant_id;

        $data = $request->validate([
            'expense_category_id' => ['nullable', Rule::exists('expense_categories', 'id')->where('tenant_id', $tenantId)],
            'business_date' => $this->dateRules($request),
            'amount' => ['required', 'integer', 'min:1'],
            'paid_to' => ['nullable', 'string', 'max:255'],
            'reference' => ['nullable', 'string', 'max:255'],
            'description' => ['nullable', 'string', 'max:255'],
        ], $this->dateMessages());

        $this->assertCategoryAvailable($data['expense_category_id'] ?? null);

        DB::transaction(function () use ($expense, $data, $request) {
            $this->ledger->reverseExpenseAccrual($expense, $request->user()->id, 'Edited '.$expense->number);

        $expense->update([
            'expense_category_id' => $data['expense_category_id'] ?? null,
            'business_date' => $data['business_date'] ?? $expense->business_date->toDateString(),
            'amount' => (int) $data['amount'],
            'paid_to' => $data['paid_to'] ?? null,
            'reference' => $data['reference'] ?? null,
            'description' => $data['description'] ?? null,
        ]);

            $this->ledger->accrueExpense($expense->fresh('category.account'), $request->user()->id);
        });

        return response()->json(['data' => ['id' => $expense->id, 'number' => $expense->number, 'status' => 'unpaid']]);
    }

    /** Delete an unpaid (credit) expense — its accrual is reversed with it. */
    public function destroy(Request $request, Expense $expense): JsonResponse
    {
        abort_unless($expense->isUnpaid(), 422, 'Only unpaid (credit) expenses can be deleted.');

        DB::transaction(function () use ($expense, $request) {
            $this->ledger->reverseExpenseAccrual($expense, $request->user()->id, 'Deleted '.$expense->number);
            $expense->delete();
        });

        return response()->json(null, 204);
    }

    /** An expense is dated on a day that has already come — the restaurant's own day. */
    protected function dateRules(Request $request): array
    {
        $today = CarbonImmutable::now(
            $this->businessDays->timezoneFor($request->user()->tenant_id, $request->attributes->get('branch_id'))
        )->toDateString();

        return ['nullable', 'date', 'before_or_equal:'.$today];
    }

    protected function dateMessages(): array
    {
        return ['business_date.before_or_equal' => 'An expense cannot be dated in the future.'];
    }

    /* ---- Categories ------------------------------------------------------ */

    public function categories(Request $request): JsonResponse
    {
        return response()->json([
            'data' => ExpenseCategory::with('branch')->orderBy('name')->get()->map(fn (ExpenseCategory $c) => [
                'id' => $c->id,
                'branch_id' => $c->branch_id,
                'branch' => $c->branch?->name,
                'name' => $c->name,
                'code' => $c->code,
                'bucket' => $c->bucket,
                'is_active' => (bool) $c->is_active,
            ]),
            'meta' => [
                'buckets' => ExpenseCategory::BUCKETS,
                'branch' => $this->branchContext($request),
            ],
        ]);
    }

    public function storeCategory(Request $request): JsonResponse
    {
        $data = $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'bucket' => ['required', Rule::in(ExpenseCategory::BUCKETS)],
            'is_active' => ['boolean'],
        ]);

        $category = $this->numbers->locked(
            ExpenseCategory::class,
            fn () => ExpenseCategory::create($data + [
                'branch_id' => $request->attributes->get('branch_id'),
                'code' => ExpenseCategory::nextCode(),
            ]),
        );

        return response()->json(['data' => [
            'id' => $category->id,
            'branch_id' => $category->branch_id,
            'branch' => $category->branch?->name,
            'name' => $category->name,
            'code' => $category->code,
        ]], 201);
    }

    public function updateCategory(Request $request, ExpenseCategory $category): JsonResponse
    {
        $category->update($request->validate([
            'name' => ['required', 'string', 'max:255'],
            'bucket' => ['required', Rule::in(ExpenseCategory::BUCKETS)],
            'is_active' => ['boolean'],
        ]));

        return response()->json(['data' => [
            'id' => $category->id,
            'branch_id' => $category->branch_id,
            'branch' => $category->branch?->name,
            'name' => $category->name,
            'code' => $category->code,
        ]]);
    }

    /** Model validation rules cannot apply the active branch global scope. */
    protected function assertCategoryAvailable(?int $categoryId): void
    {
        if ($categoryId === null) {
            return;
        }

        abort_unless(ExpenseCategory::query()->whereKey($categoryId)->exists(), 422,
            'That expense category is not available in the selected branch.');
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
