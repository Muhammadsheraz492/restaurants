<?php

namespace App\Http\Controllers\Api\V1\Customers;

use App\Services\BusinessDayService;
use App\Http\Controllers\Controller;
use App\Models\CustomerPayment;
use App\Services\CustomerAccountService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use RuntimeException;

/**
 * Money IN from customers — the mirror of SupplierPaymentController.
 *
 * A tab is one running balance rather than a pile of invoices, so a receipt goes
 * against the balance rather than a named bill; anything taken past what is owed
 * is held as a deposit and eaten by the next meal. See CustomerAccountService.
 */
class CustomerPaymentController extends Controller
{
    public function __construct(protected CustomerAccountService $accounts)
    {
    }

    public function index(Request $request): JsonResponse
    {
        $query = CustomerPayment::with([
            'customer:id,name,code,phone',
            'branch:id,name',
        ])->latest('id');

        if ($customer = $request->query('customer_id')) {
            $query->where('customer_id', $customer);
        }
        if ($method = $request->query('method')) {
            $query->where('method', $method);
        }
        if ($from = $request->query('from')) {
            $query->whereDate('received_at', '>=', $from);
        }
        if ($to = $request->query('to')) {
            $query->whereDate('received_at', '<=', $to);
        }
        if ($search = $request->query('q')) {
            $query->where(fn ($q) => $q->where('number', 'like', "%{$search}%")
                ->orWhere('reference', 'like', "%{$search}%")
                ->orWhere('cheque_number', 'like', "%{$search}%"));
        }

        $rows = $query->limit(300)->get();
        $posted = $rows->whereNull('reversed_at');

        return response()->json([
            'data' => $rows->map(fn (CustomerPayment $p) => $this->payload($p)),
            'meta' => [
                'kpis' => [
                    'count' => $posted->count(),
                    'total' => (int) $posted->sum('amount'),
                    'bank' => (int) $posted->whereIn('method', [CustomerPayment::METHOD_BANK, CustomerPayment::METHOD_CHEQUE])->sum('amount'),
                    'cash' => (int) $posted->where('method', CustomerPayment::METHOD_CASH)->sum('amount'),
                ],
                'methods' => CustomerPayment::METHODS,
            ],
        ]);
    }

    public function store(Request $request): JsonResponse
    {
        $tenantId = $request->user()->tenant_id;

        $data = $request->validate([
            'customer_id' => ['required', Rule::exists('customers', 'id')->where('tenant_id', $tenantId)],
            'amount' => ['required', 'integer', 'min:1'],
            'received_at' => ['nullable', 'date'],
            'method' => ['nullable', Rule::in(CustomerPayment::METHODS)],
            'reference' => ['nullable', 'string', 'max:255'],
            'bank_name' => ['nullable', 'string', 'max:255'],
            'cheque_number' => ['nullable', 'string', 'max:100'],
            'cheque_date' => ['nullable', 'date'],
            'notes' => ['nullable', 'string', 'max:255'],
        ]);

        try {
            $payment = $this->accounts->receive($data + [
                'branch_id' => $request->attributes->get('branch_id'),
                'created_by' => $request->user()->id,
            ]);
        } catch (RuntimeException $e) {
            abort(422, $e->getMessage());
        }

        return response()->json(['data' => $this->payload($payment)], 201);
    }

    /** The cheque bounced, or it was keyed against the wrong customer. */
    public function reverse(Request $request, CustomerPayment $customerPayment): JsonResponse
    {
        $data = $request->validate(['reason' => ['nullable', 'string', 'max:255']]);

        try {
            $this->accounts->reverse($customerPayment, $request->user()->id, $data['reason'] ?? null);
        } catch (RuntimeException $e) {
            abort(422, $e->getMessage());
        }

        return response()->json(['data' => $this->payload($customerPayment->fresh(['customer', 'branch']))]);
    }

    protected function payload(CustomerPayment $p): array
    {
        return [
            'id' => $p->id,
            'number' => $p->number,
            'customer_id' => $p->customer_id,
            'customer' => $p->customer?->name,
            'customer_code' => $p->customer?->code,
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
