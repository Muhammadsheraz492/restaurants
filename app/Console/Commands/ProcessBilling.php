<?php

namespace App\Console\Commands;

use App\Models\Subscription;
use App\Models\SubscriptionInvoice;
use App\Models\Tenant;
use App\Services\SubscriptionService;
use App\Services\TenantLifecycleService;
use Illuminate\Console\Command;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Log;

/**
 * Nightly billing lifecycle:
 *  - a trial that has ended becomes active (a paid period follows) or, for a
 *    trial-only subscription, runs into grace and then expires,
 *  - a paid period that has ended runs into grace and then expires,
 *  - an expired subscription locks the tenant out until it is renewed,
 *  - tenants a few days from the end are warned,
 *  - overdue invoices are flagged,
 *  - cancelled tenants past the retention window are purged.
 */
class ProcessBilling extends Command
{
    protected $signature = 'billing:process {--dry-run : Report actions without applying them}';

    protected $description = 'Advance subscription/tenant billing states (trials, grace, expiry, retention)';

    public function handle(TenantLifecycleService $lifecycle, SubscriptionService $subscriptions): int
    {
        $now = Carbon::now();
        $dry = (bool) $this->option('dry-run');
        $moved = ['active' => 0, 'grace' => 0, 'expired' => 0];
        $warned = 0;
        $invoicesFlagged = 0;
        $purged = 0;

        // 1) Move every live subscription along its dates.
        Subscription::withoutGlobalScopes()
            ->whereIn('status', [Subscription::STATUS_TRIALING, Subscription::STATUS_ACTIVE, Subscription::STATUS_GRACE])
            ->orderBy('id')
            ->each(function (Subscription $sub) use ($now, $dry, $subscriptions, &$moved, &$warned) {
                $before = $sub->status;
                $next = $dry ? $this->peek($sub, $now) : $subscriptions->advance($sub, $now);

                if ($next !== null) {
                    $moved[$next] = ($moved[$next] ?? 0) + 1;
                    $this->line(sprintf('  #%d tenant %d: %s -> %s', $sub->id, $sub->tenant_id, $before, $next));
                    Log::info('Subscription advanced', ['subscription_id' => $sub->id, 'tenant_id' => $sub->tenant_id, 'from' => $before, 'to' => $next]);

                    return;
                }

                // Still running: warn when the end is a few days off.
                $deadline = $sub->status === Subscription::STATUS_TRIALING ? $sub->trial_ends_at : $sub->endsAt();
                if (! $deadline) {
                    return;
                }
                $daysLeft = (int) ceil($now->floatDiffInDays($deadline, false));
                if (in_array($daysLeft, (array) config('billing.warn_days'), true)) {
                    $warned++;
                    $this->line(sprintf('  #%d tenant %d: %d day(s) left on %s', $sub->id, $sub->tenant_id, $daysLeft, $sub->status));
                    Log::info('Subscription ending soon', ['subscription_id' => $sub->id, 'tenant_id' => $sub->tenant_id, 'days_left' => $daysLeft]);
                }
            });

        // 2) Pending invoices past due -> overdue.
        $overdueInvoices = SubscriptionInvoice::withoutGlobalScopes()
            ->where('status', SubscriptionInvoice::STATUS_PENDING)
            ->whereNotNull('due_at')
            ->where('due_at', '<', $now)
            ->get();
        foreach ($overdueInvoices as $invoice) {
            $invoicesFlagged++;
            if (! $dry) {
                $invoice->update(['status' => SubscriptionInvoice::STATUS_OVERDUE]);
            }
        }

        // 3) Purge cancelled tenants past retention.
        $retentionCutoff = $now->copy()->subDays((int) config('billing.retention_days'));
        $toPurge = Tenant::onlyTrashed()->where('deleted_at', '<', $retentionCutoff)->get();
        foreach ($toPurge as $tenant) {
            $purged++;
            if (! $dry) {
                $lifecycle->purge($tenant);
            }
        }

        $this->info(($dry ? '[dry-run] ' : '').sprintf(
            'Trial->active: %d | ->grace: %d | ->expired: %d | Warned: %d | Invoices overdue: %d | Purged: %d',
            $moved['active'], $moved['grace'], $moved['expired'], $warned, $invoicesFlagged, $purged
        ));

        return self::SUCCESS;
    }

    /** What advance() would do, without doing it. */
    protected function peek(Subscription $sub, Carbon $now): ?string
    {
        $graceDays = (int) config('billing.grace_days');
        if ($sub->status === Subscription::STATUS_TRIALING && $sub->trial_ends_at?->lessThan($now)) {
            return $sub->hasPaidPeriod() && $sub->current_period_end->greaterThan($now)
                ? Subscription::STATUS_ACTIVE
                : ($graceDays > 0 ? Subscription::STATUS_GRACE : Subscription::STATUS_EXPIRED);
        }
        if ($sub->status === Subscription::STATUS_ACTIVE && $sub->current_period_end?->lessThan($now)) {
            return $graceDays > 0 ? Subscription::STATUS_GRACE : Subscription::STATUS_EXPIRED;
        }
        if ($sub->status === Subscription::STATUS_GRACE && $sub->grace_ends_at?->lessThan($now)) {
            return Subscription::STATUS_EXPIRED;
        }

        return null;
    }
}
