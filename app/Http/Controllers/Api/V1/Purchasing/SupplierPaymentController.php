<?php

namespace App\Http\Controllers\Api\V1\Purchasing;

use App\Services\BusinessDayService;
use App\Exceptions\NeedsConfirmationException;
use App\Http\Controllers\Controller;
use App\Models\Supplier;
use App\Models\SupplierPayment;
use App\Services\LedgerService;
use App\Services\SupplierPaymentService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use RuntimeException;

/**
 * Money out to suppliers. Buying is always on credit, so a payment goes against
 * the supplier's running balance rather than a named invoice — anything paid
 * past what is owed is held as an advance. See SupplierPaymentService.
 */
class SupplierPaymentController extends Controller
{
    public function __construct(
        protected SupplierPaymentService $payments,
        protected LedgerService $ledger,
    ) {
    }

    public function index(Request $request): JsonResponse
    {
        $query = SupplierPayment::with([
            'supplier:id,name,code',
            'branch:id,name',
        ])->latest('id');

        if ($supplier = $request->query('supplier_id')) {
            $query->where('supplier_id', $supplier);
        }
        if ($method = $request->query('method')) {
            $query->where('method', $method);
        }
        if ($from = $request->query('from')) {
            $query->whereDate('paid_at', '>=', $from);
        }
        if ($to = $request->query('to')) {
            $query->whereDate('paid_at', '<=', $to);
        }
        if ($search = $request->query('q')) {
            $query->where(fn ($q) => $q->where('number', 'like', "%{$search}%")
                ->orWhere('reference', 'like', "%{$search}%")
                ->orWhere('cheque_number', 'like', "%{$search}%"));
        }

        $rows = $query->limit(300)->get();
        $posted = $rows->whereNull('reversed_at');

        return response()->json([
            'data' => $rows->map(fn (SupplierPayment $p) => $this->payload($p)),
            'meta' => [
                'kpis' => [
                    'count' => $posted->count(),
                    'total' => (int) $posted->sum('amount'),
                    'bank' => (int) $posted->whereIn('method', [SupplierPayment::METHOD_BANK, SupplierPayment::METHOD_CHEQUE])->sum('amount'),
                    'cash' => (int) $posted->where('method', SupplierPayment::METHOD_CASH)->sum('amount'),
                ],
                'methods' => SupplierPayment::METHODS,
            ],
        ]);
    }

    public function store(Request $request): JsonResponse
    {
        $tenantId = $request->user()->tenant_id;

        $data = $request->validate([
            'supplier_id' => ['required', Rule::exists('suppliers', 'id')->where('tenant_id', $tenantId)],
            'amount' => ['required', 'integer', 'min:1'],
            'paid_at' => ['nullable', 'date'],
            'method' => ['nullable', Rule::in(SupplierPayment::METHODS)],
            'reference' => ['nullable', 'string', 'max:255'],
            'bank_name' => ['nullable', 'string', 'max:255'],
            'cheque_number' => ['nullable', 'string', 'max:100'],
            'cheque_date' => ['nullable', 'date'],
            'notes' => ['nullable', 'string', 'max:255'],
        ]);

        $owed = max(0, (int) Supplier::findOrFail($data['supplier_id'])->current_balance);
        $cashAccount = $this->ledger->cashAccountFor($data['method'] ?? SupplierPayment::METHOD_CASH);
        if ((int) $data['amount'] > $owed && ! $request->boolean('confirm_overpay')) {
            // Everything that needs saying goes in ONE question: an overpayment
            // that also runs Cash in Hand short used to ask twice in a row.
            $cash = $cashAccount === LedgerService::ACC_CASH ? $this->ledger->cashInHand() : null;
            $short = $cash !== null && (int) $data['amount'] > $cash;

            throw new NeedsConfirmationException(
                sprintf(
                    'This supplier is owed Rs %s. Paying Rs %s leaves Rs %s with them as an advance.',
                    number_format($owed / 100, 2),
                    number_format((int) $data['amount'] / 100, 2),
                    number_format(((int) $data['amount'] - $owed) / 100, 2),
                ).($short ? sprintf(
                    "\n\nCash in Hand also holds only Rs %s, which does not cover it.",
                    number_format($cash / 100, 2),
                ) : ''),
                'supplier_overpayment',
                'confirm_overpay',
                // The one "go ahead" answers both questions, so the screen sends
                // the cash confirmation along with it; the cash check itself
                // still needs its own flag and is never skipped silently.
                ['owed' => $owed, 'amount' => (int) $data['amount']] + ($short ? ['also_confirm' => ['confirm_overdraw']] : []),
            );
        }

        $this->ledger->assertCashCovers(
            $cashAccount,
            (int) $data['amount'],
            $request->boolean('confirm_overdraw'),
            $request->user()->id,
            'supplier payment',
        );

        try {
            $payment = $this->payments->pay($data + [
                'branch_id' => $request->attributes->get('branch_id'),
                'created_by' => $request->user()->id,
            ]);
        } catch (RuntimeException $e) {
            abort(422, $e->getMessage());
        }

        return response()->json(['data' => $this->payload($payment)], 201);
    }

    /** The cheque bounced, or it was keyed against the wrong supplier. */
    public function reverse(Request $request, SupplierPayment $supplierPayment): JsonResponse
    {
        $data = $request->validate(['reason' => ['nullable', 'string', 'max:255']]);

        try {
            $this->payments->reverse($supplierPayment, $request->user()->id, $data['reason'] ?? null);
        } catch (RuntimeException $e) {
            abort(422, $e->getMessage());
        }

        return response()->json(['data' => $this->payload($supplierPayment->fresh(['supplier', 'branch']))]);
    }

    protected function payload(SupplierPayment $p): array
    {
        return [
            'id' => $p->id,
            'number' => $p->number,
            'supplier_id' => $p->supplier_id,
            'supplier' => $p->supplier?->name,
            'branch_id' => $p->branch_id,
            'branch' => $p->branch?->name,
            'paid_at' => optional($p->paid_at)->toDateString(),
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
