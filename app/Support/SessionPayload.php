<?php

namespace App\Support;

use App\Services\BusinessDayService;
use App\Models\Tenant;
use App\Models\User;
use App\Services\BrandingService;
use App\Services\FeatureService;
use App\Services\PosSettingsService;

/**
 * The user and tenant halves of a tenant session, as the SPA sees them.
 *
 * Built in one place because three endpoints hand them out — /login,
 * /login/remember and /v1/me — and the SPA paints its theme, sidebar and
 * lock-out banner from whichever one it got. When they drifted apart, a
 * tab opened from the remember-me cookie came up in the stock purple with
 * last plan's modules until someone pressed refresh.
 */
class SessionPayload
{
    public function __construct(
        protected FeatureService $features,
        protected BrandingService $branding,
        protected PosSettingsService $pos,
    ) {
    }

    /** @return array<string, mixed> */
    public function user(User $user): array
    {
        $isAdmin = $user->hasRole(Roles::ADMIN);
        $user->ensureCurrentBranch();
        $branches = $user->accessibleBranches();

        return [
            'id' => $user->id,
            'name' => $user->name,
            'email' => $user->email,
            'phone' => $user->phone,
            'branch_id' => $user->branch_id,
            'current_branch_id' => $user->current_branch_id,
            'branches' => $branches->map(fn ($branch) => [
                'id' => $branch->id,
                'name' => $branch->name,
                'code' => $branch->code,
                'is_active' => (bool) $branch->is_active,
                'is_main' => (bool) ($branch->is_main || strtoupper((string) $branch->code) === 'MAIN'),
            ])->values()->all(),
            'roles' => $user->getRoleNames(),
            'role_labels' => $user->getRoleNames()->map(fn (string $role) => in_array($role, Roles::all(), true) ? Roles::label($role) : $role)->values(),
            'permissions' => $isAdmin
                ? collect(Permissions::all())
                : $user->getAllPermissions()->pluck('name')->values(),
            'is_admin' => $isAdmin,
        ];
    }

    /** @return array<string, mixed> */
    public function tenant(Tenant $tenant, ?int $branchId = null): array
    {
        $subscription = $tenant->currentSubscription();
        $features = $this->features->featuresFor($tenant);

        return [
            'id' => $tenant->id,
            'name' => $tenant->name,
            'slug' => $tenant->slug,
            'status' => $tenant->status,
            'plan' => $subscription?->plan?->only(['id', 'name', 'slug']),
            'subscription_status' => $subscription?->status,
            'access' => SubscriptionPayload::access($tenant, $subscription),
            'subscription' => SubscriptionPayload::subscription($subscription),
            'features' => $features,
            'modules' => $features['modules'] ?? [],
            'branding' => $this->branding->branding($tenant->id),
            'pos' => $this->pos->forTenant($tenant->id, $branchId),
            'timezone' => app(BusinessDayService::class)->timezoneFor($tenant->id),
        ];
    }
}