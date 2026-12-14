<?php

namespace App\Services;

use App\Models\Module;
use App\Models\Plan;
use App\Models\Subscription;
use App\Models\Tenant;
use App\Models\TenantModule;
use Illuminate\Support\Collection;

/**
 * Which modules a tenant has. They follow the plan: rewritten every time a
 * subscription starts. The active plan is authoritative; explicit manual
 * grants are also retained. Core modules are always on.
 */
class ModuleService
{
    public function __construct(protected FeatureService $features)
    {
    }

    /** Rewrite the tenant's modules to match a plan. */
    public function syncForPlan(Tenant $tenant, Plan $plan, ?Subscription $subscription = null): void
    {
        $plan->loadMissing('modules');
        $this->sync($tenant, Module::whereIn('slug', $plan->moduleSlugs())->pluck('id'), $subscription);
    }

    /**
     * A plan's modules changed: every tenant currently on it follows suit.
     * Returns how many tenants were touched.
     */
    public function resyncPlanTenants(Plan $plan): int
    {
        $plan->load('modules');
        $count = 0;

        Subscription::withoutGlobalScopes()
            ->where('plan_id', $plan->id)
            ->where('status', '!=', Subscription::STATUS_CANCELLED)
            ->orderBy('id')
            ->each(function (Subscription $sub) use ($plan, &$count) {
                $tenant = Tenant::withTrashed()->find($sub->tenant_id);
                // Only the subscription in force decides the modules.
                if (! $tenant || $tenant->currentSubscription()?->id !== $sub->id) {
                    return;
                }
                $this->syncForPlan($tenant, $plan, $sub);
                $count++;
            });

        return $count;
    }

    /**
     * Every active module. For a tenant that has never been sold a plan —
     * the provisioning default, a test fixture — so it is not stuck with
     * the core modules alone.
     */
    public function grantAll(Tenant $tenant): void
    {
        $this->sync($tenant, Module::active()->pluck('id'), null);
    }

    /** @param  Collection<int, int>  $wanted */
    protected function sync(Tenant $tenant, Collection $wanted, ?Subscription $subscription): void
    {
        TenantModule::where('tenant_id', $tenant->id)
            ->whereNotIn('module_id', $wanted)
            ->update(['is_enabled' => false, 'subscription_id' => $subscription?->id]);

        foreach ($wanted as $moduleId) {
            TenantModule::updateOrCreate(
                ['tenant_id' => $tenant->id, 'module_id' => $moduleId],
                ['subscription_id' => $subscription?->id, 'is_enabled' => true, 'source' => TenantModule::SOURCE_PLAN, 'expires_at' => null],
            );
        }

        $this->features->flush($tenant->id);
    }

    /**
     * The slugs a tenant may use right now. Core modules are always in.
     *
     * @return array<int, string>
     */
    public function enabledSlugs(Tenant $tenant): array
    {
        $core = Module::where('is_core', true)->where('is_active', true)->pluck('slug');

        $subscription = $tenant->currentSubscription();
        $plan = $subscription?->grantsAccess() ? $subscription->plan : null;
        $planModules = collect();
        if ($plan) {
            $plan->loadMissing('modules');
            $planModules = Module::active()
                ->whereIn('slug', $plan->moduleSlugs())
                ->pluck('slug');
        } elseif (! $subscription) {
            $planModules = TenantModule::where('tenant_id', $tenant->id)
                ->where('source', TenantModule::SOURCE_PLAN)
                ->where('is_enabled', true)
                ->where(fn ($q) => $q->whereNull('expires_at')->orWhere('expires_at', '>', now()))
                ->with('module')
                ->get()
                ->filter(fn (TenantModule $m) => $m->module?->is_active)
                ->map(fn (TenantModule $m) => $m->module->slug);
        }

        $manual = TenantModule::where('tenant_id', $tenant->id)
            ->where('source', TenantModule::SOURCE_MANUAL)
            ->where('is_enabled', true)
            ->where(fn ($q) => $q->whereNull('expires_at')->orWhere('expires_at', '>', now()))
            ->with('module')
            ->get()
            ->filter(fn (TenantModule $m) => $m->module?->is_active)
            ->map(fn (TenantModule $m) => $m->module->slug);

        return $core->merge($planModules)->merge($manual)->unique()->values()->all();
    }

    /**
     * Every active module with whether this tenant has it, for the tenant's
     * page and the tenant's own subscription screen.
     *
     * @return Collection<int, array<string, mixed>>
     */
    public function statusFor(Tenant $tenant): Collection
    {
        $enabled = $this->enabledSlugs($tenant);

        return Module::active()->ordered()->get()->map(fn (Module $m) => [
            'id' => $m->id,
            'slug' => $m->slug,
            'name' => $m->name,
            'description' => $m->description,
            'icon' => $m->icon,
            'is_core' => $m->is_core,
            'enabled' => in_array($m->slug, $enabled, true),
        ]);
    }
}
