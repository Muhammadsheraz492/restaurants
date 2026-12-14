<?php

namespace App\Services;

use App\Models\Subscription;
use App\Models\Tenant;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * What a tenant may use: the MODULES it has and the LIMITS its plan carries.
 *
 * `featuresFor` returns one flat map the API and the SPA both read:
 *
 *   modules       => ['pos', 'catalogue', 'kitchen', …]   what is switched on
 *   max_branches  => 3 | null                            limits (null = unlimited)
 *   kitchen_display => true                              the old flags, answered
 *                                                         from the modules
 *
 * Fails closed: with no live subscription there are no limits granted and
 * only core (plus explicit manual grants) are on. Cached; flushed whenever a
 * plan, subscription or module grant changes.
 */
class FeatureService
{
    protected const CACHE_VERSION = 2;

    protected int $ttl = 3600;

    /** @return array<string, mixed> */
    public function featuresFor(Tenant $tenant): array
    {
        return Cache::remember($this->cacheKey($tenant->id), $this->ttl, function () use ($tenant) {
            $subscription = $tenant->subscriptions()
                ->whereIn('status', [
                    Subscription::STATUS_TRIALING,
                    Subscription::STATUS_ACTIVE,
                    Subscription::STATUS_GRACE,
                ])
                ->latest('id')
                ->with('plan.features')
                ->first();

            $modules = app(ModuleService::class)->enabledSlugs($tenant);
            $legacy = [];
            foreach ((array) config('billing.legacy_flags') as $flag => $module) {
                $legacy[$flag] = in_array($module, $modules, true);
            }

            return $this->planMap($subscription) + $legacy + ['modules' => $modules];
        });
    }

    /** Whether the tenant has a module (or, for an old flag name, its module). */
    public function allows(Tenant $tenant, string $moduleOrFlag): bool
    {
        $features = $this->featuresFor($tenant);
        $module = config('billing.legacy_flags.'.$moduleOrFlag, $moduleOrFlag);

        return in_array($module, $features['modules'] ?? [], true);
    }

    /**
     * The numeric limit for a key, straight from the plan. Null means
     * unlimited — including a plan that never set the limit at all.
     */
    public function limit(Tenant $tenant, string $key): ?int
    {
        $value = $this->featuresFor($tenant)[$key] ?? null;

        return $value === null ? null : (int) $value;
    }

    /**
     * Refuse one more of $key when the plan's limit is reached. The message
     * names the limit so the admin knows what to change.
     *
     * @throws ValidationException
     */
    public function assertWithinLimit(Tenant $tenant, string $key, int $current, string $noun): void
    {
        $limit = $this->limit($tenant, $key);
        if ($limit === null || $current < $limit) {
            return;
        }

        throw ValidationException::withMessages([
            $key => ["Your plan allows {$limit} ".Str::plural($noun, $limit).'. Upgrade the plan to add more.'],
        ]);
    }

    /** Whether creating one more of $key stays within the tenant's limit. */
    public function withinLimit(Tenant $tenant, string $key, int $current): bool
    {
        $limit = $this->limit($tenant, $key);

        return $limit === null || $current < $limit;
    }

    public function flush(int $tenantId): void
    {
        Cache::forget($this->cacheKey($tenantId));
    }

    /** @return array<string, int|bool|null> */
    protected function planMap(?Subscription $subscription): array
    {
        if (! $subscription || ! $subscription->plan) {
            return [];
        }

        return $subscription->plan->featureMap();
    }

    protected function cacheKey(int $tenantId): string
    {
        return "tenant:{$tenantId}:features:v".self::CACHE_VERSION;
    }
}
