<?php

namespace App\Http\Controllers\Api\Platform;

use App\Http\Controllers\Controller;
use App\Models\Plan;
use App\Models\Subscription;
use App\Models\SubscriptionInvoice;
use App\Models\Tenant;
use App\Services\SubscriptionService;
use App\Support\SubscriptionPayload;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use RuntimeException;

class SubscriptionController extends Controller
{
    public function __construct(protected SubscriptionService $subscriptions)
    {
    }

    /**
     * Grant a new subscription: a plan, a cycle, and whether it starts with
     * the plan's trial, a paid period, or both. The tenant's previous
     * subscription becomes history.
     */
    public function assign(string $tenantId, Request $request): JsonResponse
    {
        $data = $request->validate([
            'plan_id' => ['required', 'exists:plans,id'],
            'billing_cycle' => ['sometimes', Rule::in(Subscription::cycles())],
            'with_trial' => ['sometimes', 'boolean'],
            'with_paid' => ['sometimes', 'boolean'],
            'starts_at' => ['sometimes', 'nullable', 'date'],
            'ends_at' => ['sometimes', 'nullable', 'date', 'after:starts_at'],
            'price' => ['sometimes', 'nullable', 'integer', 'min:0'],
            'reason' => ['sometimes', 'nullable', 'string', 'max:500'],
        ]);
        if (($data['billing_cycle'] ?? null) === Subscription::CYCLE_CUSTOM && empty($data['ends_at'])) {
            return response()->json(['message' => 'A custom period needs an end date.', 'errors' => ['ends_at' => ['Pick an end date.']]], 422);
        }

        $tenant = Tenant::withTrashed()->findOrFail($tenantId);
        $plan = Plan::findOrFail($data['plan_id']);

        try {
            $subscription = $this->subscriptions->assignPlan($tenant, $plan, [
                'billing_cycle' => $data['billing_cycle'] ?? Subscription::CYCLE_MONTHLY,
                'with_trial' => $data['with_trial'] ?? false,
                'with_paid' => $data['with_paid'] ?? true,
                'starts_at' => $data['starts_at'] ?? null,
                'ends_at' => $data['ends_at'] ?? null,
                'price' => $data['price'] ?? null,
                'reason' => $data['reason'] ?? 'New subscription',
            ], $request->user()->id);
        } catch (RuntimeException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }

        return response()->json(['data' => SubscriptionPayload::subscription($subscription)], 201);
    }

    /** Same plan, a fresh paid period, starting where the current one ends. */
    public function renew(string $tenantId, Request $request): JsonResponse
    {
        $data = $request->validate([
            'billing_cycle' => ['sometimes', 'nullable', Rule::in([Subscription::CYCLE_MONTHLY, Subscription::CYCLE_YEARLY])],
        ]);
        $tenant = Tenant::withTrashed()->findOrFail($tenantId);

        try {
            $subscription = $this->subscriptions->renew($tenant, $data['billing_cycle'] ?? null, $request->user()->id);
        } catch (RuntimeException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }

        return response()->json(['data' => SubscriptionPayload::subscription($subscription)], 201);
    }

    public function extendTrial(string $tenantId, Request $request): JsonResponse
    {
        $data = $request->validate(['days' => ['required', 'integer', 'min:1', 'max:365']]);
        $tenant = Tenant::withTrashed()->findOrFail($tenantId);

        try {
            $subscription = $this->subscriptions->extendTrial($tenant, (int) $data['days'], $request->user()->id);
        } catch (RuntimeException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }

        return response()->json(['data' => SubscriptionPayload::subscription($subscription)]);
    }

    /** End the current subscription now; the tenant is locked out. */
    public function end(string $tenantId, Request $request): JsonResponse
    {
        $data = $request->validate(['reason' => ['sometimes', 'nullable', 'string', 'max:500']]);
        $tenant = Tenant::withTrashed()->findOrFail($tenantId);
        $subscription = $this->subscriptions->cancel($tenant, $data['reason'] ?? null, $request->user()->id);

        return response()->json(['data' => SubscriptionPayload::subscription($subscription)]);
    }

    public function invoices(string $tenantId): JsonResponse
    {
        $tenant = Tenant::withTrashed()->findOrFail($tenantId);
        $invoices = $tenant->invoices()->with('plan')->latest('id')->get()->map(fn (SubscriptionInvoice $inv) => SubscriptionPayload::invoice($inv));

        return response()->json(['data' => $invoices]);
    }
}
