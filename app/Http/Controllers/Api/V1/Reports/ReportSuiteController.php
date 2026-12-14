<?php

namespace App\Http\Controllers\Api\V1\Reports;

use App\Services\BusinessDayService;
use App\Http\Controllers\Controller;
use App\Models\Branch;
use App\Models\RegisterSession;
use App\Models\User;
use App\Services\ReportSuiteService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * The Phase 10 report suite: one endpoint per report, all sharing the same
 * filters (branch + business-date range) and the same envelope, plus a CSV
 * export of any of them.
 *
 * CSV rather than a binary .xlsx: Excel opens it natively, it streams without
 * holding a workbook in memory, and it adds no dependency. If a true .xlsx is
 * needed later it can be layered on top of the same builders.
 */
class ReportSuiteController extends Controller
{
    public function __construct(protected ReportSuiteService $suite)
    {
    }

    /** What reports exist, and which branches can filter them. */
    public function index(): JsonResponse
    {
        $user = request()->user();
        $branchIds = $user->accessibleBranchIds();
        $users = User::where('is_active', true)
            ->when($branchIds !== null, function ($query) use ($branchIds) {
                $query->where(function ($visible) use ($branchIds) {
                    $visible->whereIn('branch_id', $branchIds->all())
                        ->orWhereHas('branches', fn ($branches) => $branches->whereIn('branches.id', $branchIds->all()));
                });
            })
            ->orderBy('name')
            ->get(['id', 'name']);

        return response()->json([
            'data' => collect(ReportSuiteService::catalogue())
                ->map(fn ($meta, $key) => ['key' => $key] + $meta)
                ->values(),
            'meta' => [
                'branches' => $user->accessibleBranches()->map->only(['id', 'name'])->values()->all(),
                'users' => $users->all(),
                'shift_statuses' => RegisterSession::statuses(),
            ],
        ]);
    }

    /** Run one report, or stream it as CSV with ?export=csv. */
    public function show(Request $request, string $report): JsonResponse|StreamedResponse
    {
        abort_unless(array_key_exists($report, ReportSuiteService::catalogue()), 404, 'Unknown report.');

        $filters = $this->filters($request);
        $result = $this->suite->run($report, $filters);

        if ($request->query('export') === 'csv') {
            // Reading a report on screen and carrying it out of the building
            // are separate permissions; the route only gates the former.
            abort_unless($request->user()->can('reports.suite.export'), 403,
                'You do not have permission to export reports.');

            return $this->csv($report, $result, $filters);
        }

        return response()->json([
            'data' => $result['rows'],
            'meta' => [
                'report' => $report,
                'label' => ReportSuiteService::catalogue()[$report]['label'],
                'columns' => $result['columns'],
                'totals' => $result['totals'],
                'kpis' => $result['kpis'] ?? [],
                'filters' => $filters,
                'branch' => $this->branchMeta($request),
            ],
        ]);
    }

    protected function branchMeta(Request $request): array
    {
        $branch = $request->attributes->get('branch');

        return [
            'id' => $branch?->id,
            'name' => $branch?->name
                ?? ($request->user()->hasRole(\App\Support\Roles::ADMIN)
                    ? 'All branches'
                    : 'All assigned branches'),
        ];
    }

    /** @return array{from:string, to:string, branch_id:int|null, cashier_id:int|null, waiter_id:int|null, status:string|null} */
    protected function filters(Request $request): array
    {
        $data = $request->validate([
            'from' => ['sometimes', 'date'],
            'to' => ['sometimes', 'date'],
            'branch_id' => ['sometimes', 'nullable', 'integer'],
            'cashier_id' => ['sometimes', 'nullable', 'integer'],
            'waiter_id' => ['sometimes', 'nullable', 'integer'],
            'status' => ['sometimes', 'nullable', 'string', 'in:pending,open,awaiting_close,closed'],
        ]);

        return [
            'from' => $data['from'] ?? now()->startOfMonth()->toDateString(),
            'to' => $data['to'] ?? BusinessDayService::today(),
            'branch_id' => $data['branch_id'] ?? null,
            'cashier_id' => $data['cashier_id'] ?? null,
            'waiter_id' => $data['waiter_id'] ?? null,
            'status' => $data['status'] ?? null,
        ];
    }

    /**
     * Stream the result as CSV. Money is written in rupees with two decimals so
     * a spreadsheet sums it correctly — paisa integers would be off by 100.
     */
    protected function csv(string $report, array $result, array $filters): StreamedResponse
    {
        $filename = sprintf('%s_%s_to_%s.csv', $report, $filters['from'], $filters['to']);

        return response()->streamDownload(function () use ($result) {
            $out = fopen('php://output', 'w');

            // BOM so Excel reads UTF-8 (and Rs symbols) correctly.
            fwrite($out, "\xEF\xBB\xBF");

            fputcsv($out, array_map([$this, 'cell'], array_column($result['columns'], 'label')));

            foreach ($result['rows'] as $row) {
                fputcsv($out, array_map(
                    fn ($column) => $this->cell($this->formatted($row[$column['key']] ?? '', $column['format'] ?? null)),
                    $result['columns'],
                ));
            }

            if (! empty($result['totals'])) {
                $formats = array_column($result['columns'], 'format', 'key');
                fputcsv($out, []);
                fputcsv($out, ['Totals']);
                foreach ($result['totals'] as $key => $value) {
                    if (is_array($value)) {
                        continue;
                    }
                    $format = $formats[$key] ?? (str_ends_with((string) $key, '_pct') ? 'percent' : null);
                    fputcsv($out, [$this->cell($key), $this->cell($this->formatted($value, $format))]);
                }
            }

            fclose($out);
        }, $filename, [
            'Content-Type' => 'text/csv; charset=UTF-8',
        ]);
    }

    protected function formatted(mixed $value, ?string $format): mixed
    {
        if (is_array($value)) {
            return json_encode($value);
        }

        if ($value === null || $value === '' || ! is_numeric($value)) {
            return $value ?? '';
        }

        return match ($format) {
            'money' => number_format($value / 100, 2, '.', ''),
            'percent' => rtrim(rtrim(number_format((float) $value, 2, '.', ''), '0'), '.').'%',
            default => $value,
        };
    }

    protected function cell(mixed $value): mixed
    {
        if (! is_string($value) || $value === '' || is_numeric($value)) {
            return $value;
        }

        return in_array($value[0], ['=', '+', '-', '@', "\t", "\r"], true) ? "'".$value : $value;
    }
}
