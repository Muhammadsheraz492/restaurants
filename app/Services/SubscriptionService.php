<?php

namespace App\Services;

use App\Models\Plan;
use App\Models\PlanChange;
use App\Models\Subscription;
use App\Models\SubscriptionInvoice;
use App\Models\Tenant;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use RuntimeException;

/**
 * Grants, renews and ends tenant subscriptions.
 *
 * Every grant is a NEW subscription row and the previous one is marked
 * cancelled ("replaced"), so the tenant's page shows the whole history and
 * the newest row is always the one in force. Trial and paid are independent:
 * the plan supplies the trial LENGTH, the admin decides whether a trial is
 * granted, whether a paid period is, or both back to back.
 *
 * Platform code runs with no tenant context, so tenant_id is always explicit.
 */
class SubscriptionService
{
    public function __construct(
        protected FeatureService $features,
        protected ModuleService $modules,
    ) {
    }

    /**
     * Start a new subscription on a plan.
     *
     * @param  array{
     *     billing_cycle?: string,   monthly | yearly | custom
     *     with_trial?: bool,        grant the plan's trial days first
     *     with_paid?: bool,         grant a paid period (after the trial if any)
     *     starts_at?: string|null,  custom cycle: when the paid period starts
     *     ends_at?: string|null,    custom cycle: when it ends
     *     reason?: string|null,
     * }  $opts
     */
    public function assignPlan(Tenant $tenant, Plan $plan, array $opts = [], ?int $changedBy = null): Subscription
    {
        $cycle = $opts['billing_cycle'] ?? Subscription::CYCLE_MONTHLY;
        if (! in_array($cycle, Subscription::cycles(), true)) {
            throw new RuntimeException('Unknown billing cycle.');
        }

        $withTrial = (bool) ($opts['with_trial'] ?? false) && $plan->has_trial && $plan->trial_days > 0;
        $withPaid = (bool) ($opts['with_paid'] ?? true);
        if (! $withTrial && ! $withPaid) {
            throw new RuntimeException('A subscription needs a trial, a paid period, or both.');
        }

        return DB::transaction(function () use ($tenant, $plan, $opts, $cycle, $withTrial, $withPaid, $changedBy) {
            $now = Carbon::now();
            $previous = $tenant->currentSubscription();

            $startsAt = $cycle === Subscription::CYCLE_CUSTOM && ! empty($opts['starts_at'])
                ? Carbon::parse($opts['starts_at'])->startOfDay()
                : $now->copy();

            $trialEndsAt = $withTrial ? $startsAt->copy()->addDays($plan->trial_days) : null;

            if (! $withPaid) {
                // Trial only: the trial end IS the end.
                $periodEnd = $trialEndsAt->copy();
                $price = 0;
            } else {
                // The paid cycle runs from the end of the trial when there is one.
                $paidFrom = $trialEndsAt?->copy() ?? $startsAt->copy();
                $periodEnd = $cycle === Subscription::CYCLE_CUSTOM
                    ? Carbon::parse($opts['ends_at'] ?? '')->endOfDay()
                    : $this->periodEnd($paidFrom, $cycle);
                $price = $cycle === Subscription::CYCLE_CUSTOM
                    ? (int) ($opts['price'] ?? $plan->price->paisa)
                    : $plan->priceFor($cycle)->paisa;
            }

            if ($periodEnd->lessThanOrEqualTo($startsAt)) {
                throw new RuntimeException('The subscription would end before it starts.');
            }

            // The previous one is history now.
            if ($previous) {
                $previous->update([
                    'status' => Subscription::STATUS_CANCELLED,
                    'cancelled_at' => $now,
                    'cancellation_reason' => $previous->cancellation_reason ?? 'Replaced by a new subscription',
                ]);
            }

            $subscription = $tenant->subscriptions()->create([
                'tenant_id' => $tenant->id,
                'plan_id' => $plan->id,
                'status' => $withTrial ? Subscription::STATUS_TRIALING : Subscription::STATUS_ACTIVE,
                'billing_cycle' => $cycle,
                'price' => $price,
                'started_at' => $startsAt,
                'trial_ends_at' => $trialEndsAt,
                'current_period_start' => $startsAt,
                'current_period_end' => $periodEnd,
                'grace_ends_at' => null,
                'created_by' => $changedBy,
            ]);

            PlanChange::create([
                'tenant_id' => $tenant->id,
                'subscription_id' => $subscription->id,
                'from_plan_id' => $previous?->plan_id,
                'to_plan_id' => $plan->id,
                'changed_by' => $changedBy,
                'reason' => $opts['reason'] ?? null,
                'effective_at' => $now,
            ]);

            // One invoice per paid period, whatever it was sold at — a free
            // plan still has a record of the period it covers.
            if ($withPaid) {
                $this->issueInvoice($tenant, $subscription, $plan, $trialEndsAt ?? $startsAt, $periodEnd, $price);
            }

            $this->modules->syncForPlan($tenant, $plan, $subscription);
            $this->reflectOnTenant($tenant, $subscription);

            return $subscription->fresh('plan');
        });
    }

    public function renew(Tenant $tenant, ?string $cycle = null, ?int $changedBy = null): Subscription
    {
        $current = $tenant->currentSubscription();
        if (! $current || ! $current->plan) {
            throw new RuntimeException('There is no subscription to renew — grant a new one.');
        }
        $plan = $current->plan;
        $cycle = $cycle ?? ($current->billing_cycle === Subscription::CYCLE_CUSTOM ? Subscription::CYCLE_MONTHLY : $current->billing_cycle);

        return DB::transaction(function () use ($tenant, $current, $plan, $cycle, $changedBy) {
            $now = Carbon::now();
            $end = $current->endsAt();
            $from = ($end && $end->isFuture() && $current->grantsAccess()) ? $end->copy() : $now->copy();
            $periodEnd = $this->periodEnd($from, $cycle);
            $price = $plan->priceFor($cycle)->paisa;

            $current->update([
                'status' => Subscription::STATUS_CANCELLED,
                'cancelled_at' => $now,
                'cancellation_reason' => 'Renewed',
            ]);

            $subscription = $tenant->subscriptions()->create([
                'tenant_id' => $tenant->id,
                'plan_id' => $plan->id,
                'status' => Subscription::STATUS_ACTIVE,
                'billing_cycle' => $cycle,
                'price' => $price,
                'started_at' => $current->started_at ?? $from,
                'trial_ends_at' => null,
                'current_period_start' => $from,
                'current_period_end' => $periodEnd,
                'grace_ends_at' => null,
                'created_by' => $changedBy,
            ]);

            PlanChange::create([
                'tenant_id' => $tenant->id,
                'subscription_id' => $subscription->id,
                'from_plan_id' => $plan->id,
                'to_plan_id' => $plan->id,
                'changed_by' => $changedBy,
                'reason' => 'Renewal',
                'effective_at' => $now,
            ]);

            // A renewal is always a paid period, so it is always invoiced.
            $this->issueInvoice($tenant, $subscription, $plan, $from, $periodEnd, $price);

            $this->modules->syncForPlan($tenant, $plan, $subscription);
            $this->reflectOnTenant($tenant, $subscription);

            return $subscription->fresh('plan');
        });
    }

    /** Give a trial (or an expired trial) more days. */
    public function extendTrial(Tenant $tenant, int $days, ?int $changedBy = null): Subscription
    {
        $current = $tenant->currentSubscription();
        if (! $current) {
            throw new RuntimeException('There is no subscription to extend.');
        }
        if ($days < 1) {
            throw new RuntimeException('Extend by at least one day.');
        }

        return DB::transaction(function () use ($tenant, $current, $days, $changedBy) {
            $now = Carbon::now();
            $base = $current->trial_ends_at && $current->trial_ends_at->isFuture() ? $current->trial_ends_at : $now;
            $trialEndsAt = $base->copy()->addDays($days);

            $attrs = ['trial_ends_at' => $trialEndsAt, 'status' => Subscription::STATUS_TRIALING, 'grace_ends_at' => null, 'expired_at' => null];
            if ($current->isTrialOnly() || ! $current->current_period_end) {
                $attrs['current_period_end'] = $trialEndsAt;
            } elseif ($current->current_period_end->lessThan($trialEndsAt)) {
                $attrs['current_period_end'] = $trialEndsAt;
            }
            $current->update($attrs);

            PlanChange::create([
                'tenant_id' => $tenant->id,
                'subscription_id' => $current->id,
                'from_plan_id' => $current->plan_id,
                'to_plan_id' => $current->plan_id,
                'changed_by' => $changedBy,
                'reason' => "Trial extended by {$days} day(s)",
                'effective_at' => $now,
            ]);

            $this->reflectOnTenant($tenant, $current->fresh());

            return $current->fresh('plan');
        });
    }

    /** End the current subscription now. The tenant is locked out. */
    public function cancel(Tenant $tenant, ?string $reason = null, ?int $changedBy = null): ?Subscription
    {
        $current = $tenant->currentSubscription();
        if (! $current) {
            return null;
        }

        return DB::transaction(function () use ($tenant, $current, $reason, $changedBy) {
            $now = Carbon::now();
            $current->update([
                'status' => Subscription::STATUS_EXPIRED,
                'expired_at' => $now,
                'current_period_end' => $now,
                'trial_ends_at' => $current->trial_ends_at?->min($now),
                'grace_ends_at' => null,
                'cancellation_reason' => $reason,
            ]);
            PlanChange::create([
                'tenant_id' => $tenant->id,
                'subscription_id' => $current->id,
                'from_plan_id' => $current->plan_id,
                'to_plan_id' => null,
                'changed_by' => $changedBy,
                'reason' => $reason ?: 'Subscription ended by a super admin',
                'effective_at' => $now,
            ]);
            $this->reflectOnTenant($tenant, $current->fresh());

            return $current->fresh('plan');
        });
    }

    public function advance(Subscription $subscription, ?Carbon $now = null): ?string
    {
        $now = $now ?? Carbon::now();
        if (! $subscription->grantsAccess()) {
            return null;
        }
        $graceDays = (int) config('billing.grace_days');
        $tenant = Tenant::withTrashed()->find($subscription->tenant_id);

        $next = null;
        if ($subscription->status === Subscription::STATUS_TRIALING && $subscription->trial_ends_at?->lessThan($now)) {
            $next = $subscription->hasPaidPeriod() && $subscription->current_period_end->greaterThan($now)
                ? Subscription::STATUS_ACTIVE
                : ($graceDays > 0 ? Subscription::STATUS_GRACE : Subscription::STATUS_EXPIRED);
        } elseif ($subscription->status === Subscription::STATUS_ACTIVE && $subscription->current_period_end?->lessThan($now)) {
            $next = $graceDays > 0 ? Subscription::STATUS_GRACE : Subscription::STATUS_EXPIRED;
        } elseif ($subscription->status === Subscription::STATUS_GRACE && $subscription->grace_ends_at?->lessThan($now)) {
            $next = Subscription::STATUS_EXPIRED;
        }

        if ($next === null) {
            return null;
        }

        $subscription->update([
            'status' => $next,
            'grace_ends_at' => $next === Subscription::STATUS_GRACE ? $now->copy()->addDays($graceDays) : $subscription->grace_ends_at,
            'expired_at' => $next === Subscription::STATUS_EXPIRED ? $now : null,
        ]);
        if ($tenant) {
            $this->reflectOnTenant($tenant, $subscription->fresh());
        }

        return $next;
    }

    /**
     * The record of what a paid period was sold for. Granting a subscription
     * IS the payment being taken (a super admin only grants one once the money
     * is in), so the invoice is issued already paid.
     */
    public function issueInvoice(Tenant $tenant, Subscription $subscription, Plan $plan, Carbon $periodStart, Carbon $periodEnd, ?int $amount = null): SubscriptionInvoice
    {
        $now = Carbon::now();

        return SubscriptionInvoice::create([
            'tenant_id' => $tenant->id,
            'subscription_id' => $subscription->id,
            'plan_id' => $plan->id,
            'number' => $this->invoiceNumber($tenant),
            'amount' => $amount ?? $plan->price->paisa,
            'status' => SubscriptionInvoice::STATUS_PAID,
            'period_start' => $periodStart,
            'period_end' => $periodEnd,
            'issued_at' => $now,
            'due_at' => $now,
            'paid_at' => $now,
        ]);
    }

    public function reflectOnTenant(Tenant $tenant, Subscription $subscription): void
    {
        if (in_array($tenant->status, [Tenant::STATUS_SUSPENDED, Tenant::STATUS_CANCELLED], true)
            && in_array($subscription->status, [Subscription::STATUS_SUSPENDED, Subscription::STATUS_CANCELLED], true)) {
            return;
        }

        $status = match ($subscription->status) {
            Subscription::STATUS_TRIALING => Tenant::STATUS_TRIAL,
            Subscription::STATUS_ACTIVE, Subscription::STATUS_GRACE => Tenant::STATUS_ACTIVE,
            Subscription::STATUS_EXPIRED => Tenant::STATUS_EXPIRED,
            Subscription::STATUS_SUSPENDED => Tenant::STATUS_SUSPENDED,
            default => $tenant->status,
        };

        $tenant->update([
            'status' => $status,
            'trial_ends_at' => $subscription->trial_ends_at,
            'suspended_at' => $status === Tenant::STATUS_SUSPENDED ? ($tenant->suspended_at ?? Carbon::now()) : null,
            'suspension_reason' => $status === Tenant::STATUS_SUSPENDED ? $tenant->suspension_reason : null,
        ]);

        $this->features->flush($tenant->id);
    }

    public function periodEnd(Carbon $from, string $cycle): Carbon
    {
        return match ($cycle) {
            Subscription::CYCLE_YEARLY, 'yearly', 'annual' => $from->copy()->addYear(),
            default => $from->copy()->addMonthNoOverflow(),
        };
    }

    protected function invoiceNumber(Tenant $tenant): string
    {
        return sprintf('INV-%d-%s-%s', $tenant->id, Carbon::now()->format('Ymd'), Str::upper(Str::random(4)));
    }
}