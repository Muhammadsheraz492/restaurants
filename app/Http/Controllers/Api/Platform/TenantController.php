<?php

namespace App\Http\Controllers\Api\Platform;

use App\Http\Controllers\Controller;
use App\Models\Module;
use App\Models\Plan;
use App\Models\Subscription;
use App\Models\Tenant;
use App\Services\FeatureService;
use App\Services\ModuleService;
use App\Services\SubscriptionService;
use App\Services\TenantLifecycleService;
use App\Services\TenantProvisioningService;
use App\Support\SubscriptionPayload;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\Password;
use RuntimeException;

class TenantController extends Controller
{
    public function __construct(
        protected TenantProvisioningService $provisioning,
        protected TenantLifecycleService $lifecycle,
        protected SubscriptionService $subscriptions,
        protected FeatureService $features,
        protected ModuleService $modules,
    ) {
    }

    public function index(Request $request): JsonResponse
    {
        $query = Tenant::query()
            ->withTrashed()
            ->withCount(['users', 'branches'])
            ->latest('id');

        if ($search = $request->query('search')) {
            $query->where(function ($q) use ($search) {
                $q->where('name', 'like', "%{$search}%")->orWhere('slug', 'like', "%{$search}%");
            });
        }
        if ($status = $request->query('status')) {
            $query->inEffectiveStatus($status);
        }
        if ($planId = $request->query('plan_id')) {
            $query->whereHas('subscriptions', fn ($q) => $q->where('plan_id', $planId)->where('status', '!=', Subscription::STATUS_CANCELLED));
        }

        $tenants = $query->paginate((int) $request->query('per_page', 20));

        // One query for every listed tenant's current subscription: rows come
        // oldest first and keyBy keeps the last one seen, i.e. the newest.
        $ids = collect($tenants->items())->pluck('id');
        $current = Subscription::withoutGlobalScopes()
            ->whereIn('tenant_id', $ids)
            ->where('status', '!=', Subscription::STATUS_CANCELLED)
            ->with('plan')
            ->orderBy('id')
            ->get()
            ->keyBy('tenant_id');


        return response()->json([
            'data' => collect($tenants->items())->map(fn (Tenant $t) => $this->listPayload($t, $current->get($t->id))),
            'meta' => [
                'current_page' => $tenants->currentPage(),
                'last_page' => $tenants->lastPage(),
                'per_page' => $tenants->perPage(),
                'total' => $tenants->total(),
                'counts' => Tenant::effectiveStatusCounts(),
            ],
        ]);
    }

    public function show(string $id): JsonResponse
    {
        $tenant = $this->resolve($id);

        return response()->json(['data' => $this->detailPayload($tenant)]);
    }

    /**
     * Provision a restaurant on a plan: its first subscription is a trial, a
     * paid period, or the trial with the paid period following it. A tenant
     * is never created without a plan.
     */
    public function store(Request $request): JsonResponse
    {
        $data = $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'slug' => ['sometimes', 'nullable', 'string', 'max:255', 'unique:tenants,slug'],
            'admin_name' => ['sometimes', 'string', 'max:255'],
            'admin_email' => ['required', 'email'],
            'admin_password' => ['required', 'string', Password::defaults()],
            'plan_id' => ['required', 'exists:plans,id'],
            'billing_cycle' => ['sometimes', Rule::in([Subscription::CYCLE_MONTHLY, Subscription::CYCLE_YEARLY])],
            'with_trial' => ['sometimes', 'boolean'],
            'with_paid' => ['sometimes', 'boolean'],
        ]);

        $plan = Plan::findOrFail($data['plan_id']);
        $withTrial = $data['with_trial'] ?? $plan->has_trial;
        $withPaid = $data['with_paid'] ?? ! $withTrial;
        if (! $withTrial && ! $withPaid) {
            return response()->json(['message' => 'A subscription needs a trial, a paid period, or both.'], 422);
        }

        try {
            return DB::transaction(function () use ($data, $plan, $withTrial, $withPaid, $request) {
                $tenant = $this->provisioning->provision([
                    'name' => $data['name'],
                    'slug' => $data['slug'] ?? null,
                    'trial_days' => $withTrial ? $plan->trial_days : 0,
                    'admin_name' => $data['admin_name'] ?? 'Administrator',
                    'admin_email' => $data['admin_email'],
                    'admin_password' => $data['admin_password'],
                ]);

                $this->subscriptions->assignPlan($tenant, $plan, [
                    'billing_cycle' => $data['billing_cycle'] ?? Subscription::CYCLE_MONTHLY,
                    'with_trial' => $withTrial,
                    'with_paid' => $withPaid,
                    'reason' => 'Initial plan on provisioning',
                ], $request->user()->id);

                return response()->json(['data' => $this->detailPayload($tenant->fresh())], 201);
            });
        } catch (RuntimeException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }
    }

    public function update(string $id, Request $request): JsonResponse
    {
        $tenant = $this->resolve($id);
        $data = $request->validate([
            'name' => ['sometimes', 'string', 'max:255'],
            'slug' => ['sometimes', 'string', 'max:255', 'unique:tenants,slug,'.$tenant->id],
        ]);
        $tenant->update($data);

        return response()->json(['data' => $this->detailPayload($tenant->fresh())]);
    }

    public function activate(string $id, Request $request): JsonResponse
    {
        $tenant = $this->lifecycle->activate($this->resolve($id), $request->user());

        return response()->json(['data' => $this->detailPayload($tenant->fresh())]);
    }

    public function suspend(string $id, Request $request): JsonResponse
    {
        $data = $request->validate(['reason' => ['required', 'string', 'max:500']]);
        $tenant = $this->lifecycle->suspend($this->resolve($id), $data['reason'], $request->user());

        return response()->json(['data' => $this->detailPayload($tenant)]);
    }

    public function reactivate(string $id, Request $request): JsonResponse
    {
        $tenant = $this->lifecycle->reactivate($this->resolve($id), $request->user());

        return response()->json(['data' => $this->detailPayload($tenant)]);
    }

    public function cancel(string $id, Request $request): JsonResponse
    {
        $data = $request->validate(['reason' => ['sometimes', 'nullable', 'string', 'max:500']]);
        $tenant = $this->lifecycle->cancel($this->resolve($id), $data['reason'] ?? null, $request->user());

        return response()->json(['data' => $this->detailPayload($tenant)]);
    }

    /** Permanently delete a cancelled tenant (skip waiting for retention). */
    public function destroy(string $id): JsonResponse
    {
        $tenant = $this->resolve($id);

        if (! $tenant->trashed()) {
            return response()->json([
                'message' => 'Cancel the tenant before permanently deleting it.',
            ], 422);
        }

        $this->lifecycle->purge($tenant);

        return response()->json(['message' => 'Tenant permanently deleted.']);
    }

    protected function resolve(string $id): Tenant
    {
        return Tenant::withTrashed()->findOrFail($id);
    }

    protected function listPayload(Tenant $tenant, ?Subscription $subscription = null): array
    {
        $subscription = $subscription ?? $tenant->currentSubscription();

        return [
            'id' => $tenant->id,
            'name' => $tenant->name,
            'slug' => $tenant->slug,
            'status' => $tenant->effectiveStatus(),
            'trial_ends_at' => $tenant->trial_ends_at?->toIso8601String(),
            'suspended_at' => $tenant->suspended_at?->toIso8601String(),
            'users_count' => $tenant->users_count,
            'branches_count' => $tenant->branches_count,
            'is_deleted' => $tenant->trashed(),
            'created_at' => $tenant->created_at?->toIso8601String(),
            'plan' => $subscription?->plan ? ['id' => $subscription->plan->id, 'name' => $subscription->plan->name] : null,
            'subscription_status' => $subscription?->status,
            'billing_cycle' => $subscription?->billing_cycle,
            'ends_at' => $subscription?->endsAt()?->toIso8601String(),
            'days_remaining' => $subscription?->daysRemaining(),
        ];
    }

    protected function detailPayload(Tenant $tenant): array
    {
        $tenant->loadCount(['users', 'branches']);
        $current = $tenant->currentSubscription();

        return array_merge($this->listPayload($tenant, $current), [
            'suspension_reason' => $tenant->suspension_reason,
            'access' => SubscriptionPayload::access($tenant, $current),
            'subscription' => SubscriptionPayload::subscription($current),
            'subscriptions' => $tenant->subscriptions()->with('plan')->latest('id')->get()
                ->map(fn (Subscription $s) => SubscriptionPayload::subscription($s))->values(),
            'modules' => $this->modules->statusFor($tenant)->values(),
            'features' => $this->features->featuresFor($tenant),
            'users' => $tenant->users()->latest('id')->limit(10)->get(['id', 'name', 'email', 'is_active', 'created_at'])
                ->map(fn ($u) => ['id' => $u->id, 'name' => $u->name, 'email' => $u->email, 'is_active' => (bool) $u->is_active, 'created_at' => $u->created_at?->toIso8601String()]),
            'branches' => $tenant->branches()->get(['id', 'name', 'code', 'is_active'])
                ->map(fn ($b) => ['id' => $b->id, 'name' => $b->name, 'code' => $b->code, 'is_active' => (bool) $b->is_active]),
            'recent_invoices' => $tenant->invoices()->with('plan')->latest('id')->limit(10)->get()
                ->map(fn ($inv) => SubscriptionPayload::invoice($inv)),
        ]);
    }
}