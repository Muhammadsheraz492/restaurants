<?php

namespace App\Http\Controllers\Api\Platform;

use App\Http\Controllers\Controller;
use App\Models\Plan;
use App\Models\Subscription;
use App\Models\SubscriptionInvoice;
use App\Models\Tenant;
use App\Support\Money;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Carbon;

class MetricController extends Controller
{
    public function index(): JsonResponse
    {
        $byStatus = Tenant::effectiveStatusCounts();

        $outstanding = SubscriptionInvoice::whereIn('status', [
            SubscriptionInvoice::STATUS_PENDING,
            SubscriptionInvoice::STATUS_OVERDUE,
        ])->sum('amount');

        return response()->json([
            'data' => [
                'tenants' => [
                    'total' => $byStatus['total'],
                    'active' => $byStatus['active'],
                    'trial' => $byStatus['trial'],
                    'expired' => $byStatus['expired'],
                    'suspended' => $byStatus['suspended'],
                    'cancelled' => $byStatus['cancelled'],
                    'new_this_month' => Tenant::where('created_at', '>=', Carbon::now()->startOfMonth())->count(),
                ],
                'plans' => Plan::count(),
                'mrr' => $this->mrr(),
                'mrr_formatted' => Money::fromPaisa($this->mrr())->format(),
                'outstanding_invoices' => (int) $outstanding,
                'outstanding_invoices_formatted' => Money::fromPaisa((int) $outstanding)->format(),
            ],
        ]);
    }

    /** Monthly recurring revenue in paisa: what each live subscription was sold at, per month. */
    protected function mrr(): int
    {
        $subs = Subscription::whereIn('status', [
            Subscription::STATUS_ACTIVE,
            Subscription::STATUS_GRACE,
        ])->get();

        $total = 0;
        foreach ($subs as $sub) {
            $price = $sub->price->paisa;
            $total += match ($sub->billing_cycle) {
                Subscription::CYCLE_YEARLY => intdiv($price, 12),
                Subscription::CYCLE_CUSTOM => $this->perMonth($sub, $price),
                default => $price,
            };
        }

        return $total;
    }

    /** A custom period spread evenly over the months it covers. */
    protected function perMonth(Subscription $sub, int $price): int
    {
        $start = $sub->current_period_start;
        $end = $sub->current_period_end;
        if (! $start || ! $end || $end->lessThanOrEqualTo($start)) {
            return $price;
        }
        $months = max(1, (int) round($start->floatDiffInMonths($end)));

        return intdiv($price, $months);
    }
}