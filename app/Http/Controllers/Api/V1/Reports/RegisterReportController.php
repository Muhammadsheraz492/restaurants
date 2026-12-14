<?php

namespace App\Http\Controllers\Api\V1\Reports;

use App\Services\BusinessDayService;
use App\Http\Controllers\Controller;
use App\Models\RegisterSession;
use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Phase 4 register reports. Cash variance by cashier aggregates the immutable
 * close figures (expected vs counted) of CLOSED sessions over a business-date
 * range, so a supervisor can see who is consistently short or over.
 */
class RegisterReportController extends Controller
{
    /** @return array{0: string, 1: string} inclusive [from, to] business dates */
    protected function range(Request $request): array
    {
        return [
            $request->query('from', BusinessDayService::today()),
            $request->query('to', BusinessDayService::today()),
        ];
    }

    public function cashVarianceByCashier(Request $request): JsonResponse
    {
        [$from, $to] = $this->range($request);

        $rows = RegisterSession::where('status', RegisterSession::STATUS_CLOSED)
            ->whereBetween('business_date', [$from, $to])
            ->selectRaw('cashier_id,
                COUNT(*) as sessions,
                SUM(opening_float) as opening_float,
                SUM(expected_cash) as expected,
                SUM(counted_cash) as counted,
                SUM(variance) as variance,
                SUM(CASE WHEN variance < 0 THEN 1 ELSE 0 END) as short_count,
                SUM(CASE WHEN variance > 0 THEN 1 ELSE 0 END) as over_count')
            ->groupBy('cashier_id')
            ->get();

        $names = User::pluck('name', 'id');

        return response()->json([
            'data' => $rows->map(fn ($r) => [
                'cashier_id' => $r->cashier_id,
                'cashier' => $names[$r->cashier_id] ?? 'Unknown',
                'sessions' => (int) $r->sessions,
                'opening_float' => (int) $r->opening_float,
                'expected' => (int) $r->expected,
                'counted' => (int) $r->counted,
                'variance' => (int) $r->variance,
                'short_count' => (int) $r->short_count,
                'over_count' => (int) $r->over_count,
            ]),
        ]);
    }
}
