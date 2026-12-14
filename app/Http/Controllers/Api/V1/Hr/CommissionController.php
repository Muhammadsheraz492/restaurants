<?php

namespace App\Http\Controllers\Api\V1\Hr;

use App\Http\Controllers\Concerns\PagedIndex;
use App\Http\Controllers\Controller;
use App\Models\Commission;
use App\Services\CommissionService;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use RuntimeException;
use App\Support\Roles;

/**
 * The commission ledger: what staff have earned per delivery, order or shift.
 * Rows are written by CommissionService as those events happen — this screen
 * only reads them, and deletes one that should not have counted.
 */
class CommissionController extends Controller
{
    use PagedIndex;

    public function __construct(protected CommissionService $commissions)
    {
    }

    public function index(Request $request): JsonResponse
    {
        $request->validate([
            'employee_id' => ['nullable', 'integer'],
            'status' => ['nullable', Rule::in([Commission::STATUS_PENDING, Commission::STATUS_PAID])],
            'basis' => ['nullable', Rule::in(array_keys(Commission::basisLabels()))],
            'from' => ['nullable', 'date'],
            'to' => ['nullable', 'date'],
            'branch_id' => ['nullable', 'integer'],
        ]);

        [$from, $to] = $this->period($request);
        $branchId = $request->query('branch_id', $request->attributes->get('branch_id'));
        $branchId = $branchId !== null ? (int) $branchId : null;

        $filtered = fn () => Commission::query()
            ->whereBetween('period_date', [$from, $to])
            ->when($request->integer('employee_id'), fn ($q, $id) => $q->where('employee_id', $id))
            ->when($request->query('status'), fn ($q, $s) => $q->where('status', $s))
            ->when($request->query('basis'), fn ($q, $b) => $q->where('basis', $b))
            ->when($branchId !== null, fn ($q) => $q->where(function ($branch) use ($branchId) {
                $branch->where('branch_id', $branchId)->orWhereNull('branch_id');
            }));

        [$rows, $pagination] = $this->pageOf($request, $filtered()
            ->with(['employee:id,first_name,last_name', 'branch:id,name', 'commissionable'])
            ->orderByDesc('period_date')
            ->orderByDesc('id'), 500, [
                'period_date' => 'period_date',
                'basis' => 'basis',
                'basis_amount' => 'basis_amount',
                'amount' => 'amount',
                'status' => 'status',
            ]);
        $totals = $filtered()
            ->selectRaw('COUNT(*) as entries, COALESCE(SUM(amount), 0) as total')
            ->selectRaw('COALESCE(SUM(CASE WHEN status = ? THEN amount ELSE 0 END), 0) as pending', [Commission::STATUS_PENDING])
            ->selectRaw('COALESCE(SUM(CASE WHEN status = ? THEN amount ELSE 0 END), 0) as paid', [Commission::STATUS_PAID])
            ->toBase()
            ->first();

        return response()->json([
            'data' => $rows->map(fn (Commission $c) => $this->payload($c))->all(),
            'meta' => [
                'from' => $from,
                'to' => $to,
                'basis_labels' => Commission::basisLabels(),
                'branch' => $this->branchContext($request),
                'totals' => [
                    'entries' => (int) $totals->entries,
                    'total' => (int) $totals->total,
                    'pending' => (int) $totals->pending,
                    'paid' => (int) $totals->paid,
                ],
                'pagination' => $pagination,
            ],
        ]);
    }

    /**
     * One row per employee for the period — what the index shows. The entries
     * themselves live on the employee's own page.
     */
    public function summary(Request $request): JsonResponse
    {
        $request->validate([
            'from' => ['nullable', 'date'],
            'to' => ['nullable', 'date'],
            'branch_id' => ['nullable', 'integer'],
        ]);

        [$from, $to] = $this->period($request);

        $branchId = $request->query('branch_id', $request->attributes->get('branch_id'));
        $branchId = $branchId !== null ? (int) $branchId : null;

        $rows = Commission::with(['employee:id,first_name,last_name,position,branch_id', 'branch:id,name'])
            ->whereBetween('period_date', [$from, $to])
            ->when($branchId !== null, fn ($q) => $q->where(function ($branch) use ($branchId) {
                $branch->where('branch_id', $branchId)->orWhereNull('branch_id');
            }))
            ->get()
            // The same employee can earn in two branches. Keep those rows
            // separate in an all-branches view so one branch does not hide the
            // other behind the first row's label.
            ->groupBy(fn (Commission $commission) => $commission->employee_id.':'.($commission->branch_id ?? 'shared'))
            ->map(fn (Collection $rows, $employeeId) => [
                'row_key' => (string) $employeeId,
                'employee_id' => (int) $employeeId,
                'employee' => $rows->first()->employee?->name,
                'position' => $rows->first()->employee?->position,
                'branch' => $rows->first()->branch?->name,
                // Someone can earn on more than one rule, so name them all.
                'bases' => $rows->pluck('basis')->unique()->values()
                    ->map(fn ($b) => Commission::basisLabels()[$b] ?? $b)->all(),
                'entries' => $rows->count(),
                'pending' => (int) $rows->where('status', Commission::STATUS_PENDING)->sum('amount'),
                'paid' => (int) $rows->where('status', Commission::STATUS_PAID)->sum('amount'),
                'total' => (int) $rows->sum('amount'),
                'last_earned' => optional($rows->max('period_date'))->toDateString(),
            ])
            ->sortByDesc('total')
            ->values();

        return response()->json([
            'data' => $rows->all(),
            'meta' => [
                'from' => $from,
                'to' => $to,
                'totals' => [
                    'employees' => $rows->count(),
                    'entries' => (int) $rows->sum('entries'),
                    'total' => (int) $rows->sum('total'),
                    'pending' => (int) $rows->sum('pending'),
                    'paid' => (int) $rows->sum('paid'),
                ],
                'branch' => $this->branchContext($request),
            ],
        ]);
    }

    /** Delete an unpaid row. It is kept for audit, hidden, not destroyed. */
    public function destroy(Commission $commission): JsonResponse
    {
        try {
            $this->commissions->remove($commission);
        } catch (RuntimeException $e) {
            abort(422, $e->getMessage());
        }

        return response()->json(['message' => 'Commission deleted.']);
    }

    /** Default to the current month when no range is asked for. */
    protected function period(Request $request): array
    {
        $to = CarbonImmutable::parse($request->query('to', now()->endOfMonth()->toDateString()));
        $from = CarbonImmutable::parse($request->query('from', $to->startOfMonth()->toDateString()));

        return [$from->toDateString(), $to->toDateString()];
    }

    protected function payload(Commission $c): array
    {
        return [
            'id' => $c->id,
            'employee_id' => $c->employee_id,
            'employee' => $c->employee?->name,
            'basis' => $c->basis,
            'basis_label' => Commission::basisLabels()[$c->basis] ?? $c->basis,
            'rate_type' => $c->rate_type,
            'rate_applied' => (int) $c->rate_applied,
            'basis_amount' => (int) $c->basis_amount,
            'amount' => (int) $c->amount,
            'status' => $c->status,
            'period_date' => optional($c->period_date)->toDateString(),
            'branch_id' => $c->branch_id,
            'branch' => $c->branch?->name,
            'payroll_line_id' => $c->payroll_line_id,
            'notes' => $c->notes,
            'reference' => $c->commissionable?->number
                ?? $c->commissionable?->order_number
                ?? null,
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
