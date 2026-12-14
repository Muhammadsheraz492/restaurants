<?php

namespace App\Services;

use App\Models\Subscription;
use App\Models\Tenant;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Drives tenant on/off transitions: activate, suspend (with reason),
 * reactivate, cancel, and purge-after-retention. Every transition is written
 * to the activity log and flushes the tenant's cached feature gates.
 */
class TenantLifecycleService
{
    public function __construct(protected FeatureService $features)
    {
    }

    public function activate(Tenant $tenant, $causer = null): Tenant
    {
        $tenant->update([
            'status' => Tenant::STATUS_ACTIVE,
            'suspended_at' => null,
            'suspension_reason' => null,
        ]);

        $this->log($tenant, $causer, 'tenant.activated');
        $this->features->flush($tenant->id);

        return $tenant;
    }

    public function suspend(Tenant $tenant, string $reason, $causer = null): Tenant
    {
        DB::transaction(function () use ($tenant, $reason) {
            $tenant->update([
                'status' => Tenant::STATUS_SUSPENDED,
                'suspended_at' => Carbon::now(),
                'suspension_reason' => $reason,
            ]);

            // Reflect suspension on the live subscription too.
            $tenant->subscriptions()
                ->whereIn('status', [Subscription::STATUS_TRIALING, Subscription::STATUS_ACTIVE, Subscription::STATUS_GRACE])
                ->update(['status' => Subscription::STATUS_SUSPENDED]);
        });

        $this->log($tenant, $causer, 'tenant.suspended', ['reason' => $reason]);
        $this->features->flush($tenant->id);

        return $tenant->fresh();
    }

    public function reactivate(Tenant $tenant, $causer = null): Tenant
    {
        DB::transaction(function () use ($tenant) {
            // A cancelled tenant is soft-deleted; bring it back first.
            if ($tenant->trashed()) {
                $tenant->restore();
            }

            $sub = $tenant->subscriptions()
                ->whereIn('status', [Subscription::STATUS_SUSPENDED, Subscription::STATUS_CANCELLED])
                ->latest('id')
                ->first();

            $tenant->update(['status' => Tenant::STATUS_ACTIVE, 'suspended_at' => null, 'suspension_reason' => null]);

            if ($sub) {
                $sub->update(['status' => Subscription::STATUS_ACTIVE, 'cancelled_at' => null]);
                $sub->update(['status' => $sub->fresh()->derivedStatus()]);
                app(SubscriptionService::class)->reflectOnTenant($tenant, $sub->fresh());
            } else {
                $tenant->update(['status' => Tenant::STATUS_EXPIRED]);
            }
        });

        $this->log($tenant, $causer, 'tenant.reactivated');
        $this->features->flush($tenant->id);

        return $tenant->fresh();
    }

    /**
     * Cancel the account: cancel the subscription and soft-delete the tenant.
     * The tenant is purged later by the retention job.
     */
    public function cancel(Tenant $tenant, ?string $reason = null, $causer = null): Tenant
    {
        DB::transaction(function () use ($tenant, $reason) {
            $tenant->update([
                'status' => Tenant::STATUS_CANCELLED,
                'suspension_reason' => $reason,
            ]);

            $tenant->subscriptions()
                ->where('status', '!=', Subscription::STATUS_CANCELLED)
                ->update([
                    'status' => Subscription::STATUS_CANCELLED,
                    'cancelled_at' => Carbon::now(),
                ]);

            $tenant->delete(); // soft delete
        });

        $this->log($tenant, $causer, 'tenant.cancelled', ['reason' => $reason]);
        $this->features->flush($tenant->id);

        return $tenant;
    }

    /** Permanently remove a cancelled tenant (called after retention). */
    public function purge(Tenant $tenant): void
    {
        $tenant->forceDelete();
    }

    protected function log(Tenant $tenant, $causer, string $event, array $properties = []): void
    {
        $activity = activity('tenant-lifecycle')
            ->performedOn($tenant)
            ->withProperties($properties);

        if ($causer) {
            $activity->causedBy($causer);
        }

        $activity->event($event)->log($event);
    }
}