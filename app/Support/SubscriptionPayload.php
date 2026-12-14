<?php

namespace App\Support;

use App\Models\Subscription;
use App\Models\SubscriptionInvoice;
use App\Models\Tenant;

/**
 * The one shape a subscription takes on the wire, whichever side is looking
 * at it — the super admin's tenant page, the tenant's own billing page, and
 * the session payload that tells the SPA how many days are left.
 */
class SubscriptionPayload
{
    /** @return array<string, mixed>|null */
    public static function subscription(?Subscription $s): ?array
    {
        if (! $s) {
            return null;
        }
        $end = $s->endsAt();

        return [
            'id' => $s->id,
            'code' => $s->code,
            'plan' => $s->plan ? ['id' => $s->plan->id, 'name' => $s->plan->name, 'slug' => $s->plan->slug] : null,
            'plan_id' => $s->plan_id,
            'status' => $s->status,
            'billing_cycle' => $s->billing_cycle,
            'price' => $s->price->paisa,
            'price_formatted' => $s->price->format(),
            'started_at' => $s->started_at?->toIso8601String(),
            'starts_at' => $s->current_period_start?->toIso8601String(),
            'ends_at' => $end?->toIso8601String(),
            'trial_ends_at' => $s->trial_ends_at?->toIso8601String(),
            'grace_ends_at' => $s->grace_ends_at?->toIso8601String(),
            'cancelled_at' => $s->cancelled_at?->toIso8601String(),
            'expired_at' => $s->expired_at?->toIso8601String(),
            'cancellation_reason' => $s->cancellation_reason,
            'is_trial_only' => $s->isTrialOnly(),
            'on_trial' => $s->onTrial(),
            'has_paid_period' => $s->hasPaidPeriod(),
            'trial_days_remaining' => $s->trialDaysRemaining(),
            'days_remaining' => $s->daysRemaining(),
            'grants_access' => $s->grantsAccess(),
            'created_at' => $s->created_at?->toIso8601String(),
        ];
    }

    /** @return array<string, mixed> */
    public static function invoice(SubscriptionInvoice $i): array
    {
        return [
            'id' => $i->id,
            'number' => $i->number,
            'subscription_id' => $i->subscription_id,
            'plan' => $i->plan?->name,
            'amount' => $i->amount->paisa,
            'amount_formatted' => $i->amount->format(),
            'status' => $i->status,
            'period_start' => $i->period_start?->toIso8601String(),
            'period_end' => $i->period_end?->toIso8601String(),
            'issued_at' => $i->issued_at?->toIso8601String(),
            'due_at' => $i->due_at?->toIso8601String(),
            'paid_at' => $i->paid_at?->toIso8601String(),
        ];
    }

    /**
     * The tenant's standing in a few words, for banners and the blocked page.
     *
     * @return array<string, mixed>
     */
    public static function access(Tenant $tenant, ?Subscription $current): array
    {
        $reason = $tenant->blockedReason();
        $warnDays = (array) config('billing.warn_days');
        $maxWarn = $warnDays ? max($warnDays) : 7;

        $daysLeft = $current?->daysRemaining();
        $endingSoon = $reason === null && $current && $daysLeft !== null && $daysLeft <= $maxWarn;

        return [
            'allowed' => $reason === null,
            'reason' => $reason,
            'message' => $reason ? \App\Http\Middleware\EnsureTenantActive::messageFor($tenant, $reason) : null,
            'status' => $tenant->status,
            'on_trial' => (bool) $current?->onTrial(),
            'in_grace' => $current?->status === Subscription::STATUS_GRACE,
            'days_left' => $daysLeft,
            'ending_soon' => $endingSoon,
            'ends_at' => $current?->endsAt()?->toIso8601String(),
            'support_email' => config('billing.support_email'),
            'support_phone' => config('billing.support_phone'),
        ];
    }
}
