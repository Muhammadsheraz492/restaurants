<?php

namespace App\Http\Controllers\Api\V1\Hr;

use App\Http\Controllers\Concerns\PagedIndex;
use App\Http\Controllers\Controller;
use App\Models\Advance;
use App\Models\Employee;
use App\Services\AdvanceService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use RuntimeException;
use App\Support\Roles;

/**
 * Advances and loans: money handed out now and taken back from later payslips.
 *
 * An advance comes out of the next payslip in one go; a loan is spread over
 * instalments. Payroll does the recovering — this screen issues them, records
 * a repayment made in cash, and writes one off.
 */
class AdvanceController extends Controller
{
    use PagedIndex;

    public function __construct(protected AdvanceService $advances)
    {
    }

    public function index(Request $request): JsonResponse
    {
        $request->validate([
            'employee_id' => ['nullable', 'integer'],
            'kind' => ['nullable', Rule::in(array_keys(Advance::kindLabels()))],
            'status' => ['nullable', Rule::in([
                Advance::STATUS_OUTSTANDING, Advance::STATUS_RECOVERED, Advance::STATUS_WRITTEN_OFF,
            ])],
            'q' => ['nullable', 'string', 'max:100'],
            'branch_id' => ['nullable', 'integer'],
        ]);

        $branchId = $request->query('branch_id', $request->attributes->get('branch_id'));
        $branchId = $branchId !== null ? (int) $branchId : null;

        $filtered = fn () => Advance::query()
            ->when($request->integer('employee_id'), fn ($q, $id) => $q->where('employee_id', $id))
            ->when($request->query('kind'), fn ($q, $k) => $q->where('kind', $k))
            ->when($request->query('status'), fn ($q, $s) => $q->where('status', $s))
            ->when($request->query('q'), fn ($q, $search) => $q->whereHas(
                'employee',
                fn ($e) => $e->whereRaw("CONCAT(first_name, ' ', last_name) like ?", ["%{$search}%"]),
            ))
            ->when($branchId !== null, fn ($q) => $q->where(function ($branch) use ($branchId) {
                $branch->where('branch_id', $branchId)->orWhereNull('branch_id');
            }));

        $outstanding = "CASE WHEN status = '".Advance::STATUS_WRITTEN_OFF."' THEN 0 ELSE GREATEST(0, amount - recovered_amount) END";

        [$rows, $pagination] = $this->pageOf($request, $filtered()
            ->with(['employee:id,first_name,last_name,position', 'branch:id,name'])
            ->orderByDesc('advanced_on')
            ->orderByDesc('id'), 500, [
                'reference' => 'id',
                'employee' => "(SELECT CONCAT(first_name, ' ', last_name) FROM employees WHERE employees.id = advances.employee_id)",
                'kind' => 'kind',
                'amount' => 'amount',
                'recovered_amount' => 'recovered_amount',
                'outstanding' => $outstanding,
                'status' => 'status',
            ]);
        $totals = $filtered()
            ->selectRaw('COUNT(*) as entries, COALESCE(SUM(amount), 0) as issued, COALESCE(SUM(recovered_amount), 0) as recovered')
            ->selectRaw("COALESCE(SUM({$outstanding}), 0) as outstanding, COUNT(DISTINCT employee_id) as people")
            ->toBase()
            ->first();

        return response()->json([
            'data' => $rows->map(fn (Advance $a) => $this->payload($a))->all(),
            'meta' => [
                'kinds' => Advance::kindLabels(),
                'recovery_types' => Advance::recoveryLabels(),
                'totals' => [
                    'entries' => (int) $totals->entries,
                    'issued' => (int) $totals->issued,
                    'recovered' => (int) $totals->recovered,
                    'outstanding' => (int) $totals->outstanding,
                    'people' => (int) $totals->people,
                ],
                'pagination' => $pagination,
                'branch' => $this->branchContext($request),
            ],
        ]);
    }

    public function show(Advance $advance): JsonResponse
    {
        return response()->json(['data' => $this->payload($advance->load('employee'), true)]);
    }

    public function store(Request $request): JsonResponse
    {
        $data = $request->validate([
            'employee_id' => ['required', 'integer', Rule::exists('employees', 'id')->where('tenant_id', $request->user()->tenant_id)],
            'kind' => ['required', Rule::in(array_keys(Advance::kindLabels()))],
            'recovery_type' => ['required', Rule::in(array_keys(Advance::recoveryLabels()))],
            'amount' => ['required', 'integer', 'min:1'],
            'installments_total' => ['nullable', 'integer', 'min:1', 'max:60'],
            'advanced_on' => ['required', 'date'],
            'starts_on' => ['nullable', 'date', 'after_or_equal:advanced_on'],
            'reason' => ['nullable', 'string', 'max:255'],
            'payment_method' => ['nullable', Rule::in(['cash', 'bank', 'cheque'])],
        ]);

        $branchId = $request->attributes->get('branch_id');
        abort_unless($branchId, 422, 'Select a specific branch before issuing an advance or loan.');

        $employee = Employee::findOrFail($data['employee_id']);
        $ledger = app(\App\Services\LedgerService::class);
        $ledger->assertCashCovers(
            $ledger->cashAccountFor($data['payment_method'] ?? null),
            (int) $data['amount'],
            $request->boolean('confirm_overdraw'),
            $request->user()->id,
            'employee advance',
        );

        try {
            $advance = $this->advances->issue($employee, $data + [
                'branch_id' => (int) $branchId,'created_by' => $request->user()->id,]);
        } catch (RuntimeException $e) {
            abort(422, $e->getMessage());
        }

        return response()->json([
            'data' => $this->payload($advance->load(['employee', 'branch'])),
            'message' => Advance::kindLabels()[$advance->kind].' recorded.',
        ], 201);
    }

    /** They handed money back outside payroll. */
    public function repay(Request $request, Advance $advance): JsonResponse
    {
        $data = $request->validate([
            'amount' => ['required', 'integer', 'min:1'],
            'note' => ['nullable', 'string', 'max:255'],
        ]);

        try {
            $applied = $this->advances->repay($advance, $data['amount'], $data['note'] ?? null);
        } catch (RuntimeException $e) {
            abort(422, $e->getMessage());
        }

        return response()->json([
            'data' => $this->payload($advance->fresh()->load('employee'), true),
            'message' => 'Repayment recorded.',
            'meta' => ['applied' => $applied],
        ]);
    }

    public function writeOff(Request $request, Advance $advance): JsonResponse
    {
        $data = $request->validate(['note' => ['nullable', 'string', 'max:255']]);

        try {
            $advance = $this->advances->writeOff($advance, $data['note'] ?? null);
        } catch (RuntimeException $e) {
            abort(422, $e->getMessage());
        }

        return response()->json([
            'data' => $this->payload($advance->load('employee'), true),
            'message' => 'Written off — it will not be recovered.',
        ]);
    }

    public function destroy(Request $request, Advance $advance): JsonResponse
    {
        try {
            $journalReference = $this->advances->delete($advance, $request->user()->id);
        } catch (RuntimeException $e) {
            abort(422, $e->getMessage());
        }

        return response()->json(['message' => $journalReference ? 'Deleted and journal reversed.' : 'Deleted.',
            'meta' => ['journal_reference' => $journalReference],
        ]);
    }

    /** @return array<string, mixed> */
    protected function payload(Advance $a, bool $full = false): array
    {
        $data = [
            'id' => $a->id,
            'reference' => $a->reference,
            'employee_id' => $a->employee_id,
            'employee' => $a->employee?->name,
            'kind' => $a->kind,
            'kind_label' => Advance::kindLabels()[$a->kind] ?? $a->kind,
            'recovery_type' => $a->recovery_type,
            'recovery_label' => Advance::recoveryLabels()[$a->recovery_type] ?? $a->recovery_type,
            'amount' => (int) $a->amount,
            'recovered_amount' => (int) $a->recovered_amount,
            'outstanding' => $a->outstanding(),
            'installment_amount' => (int) $a->installment_amount,
            'installments_total' => (int) $a->installments_total,
            'installments_left' => (int) $a->installments_left,
            'advanced_on' => optional($a->advanced_on)->toDateString(),
            'starts_on' => optional($a->starts_on)->toDateString(),
            'has_started' => $a->hasStarted(),
            'next_deduction' => $a->dueFrom(),
            'status' => $a->status,
            'from_payroll' => (bool) $a->payroll_run_id,
            'reason' => $a->reason,
            'branch_id' => $a->branch_id,
            'branch' => $a->branch?->name,
        ];

        if (! $full) {
            return $data;
        }

        return $data + [
            // Newest first: what somebody opening the row wants to see.
            'history' => array_reverse((array) ($a->deduction_history ?? [])),
        ];
    }

    /** @return array{id:int|null,name:string,code:string|null,is_all:bool} */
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