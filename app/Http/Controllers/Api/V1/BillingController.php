<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\Subscription;
use App\Models\Tenant;
use App\Services\ModuleService;
use App\Support\SubscriptionPayload;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * The tenant's own view of its subscription: the plan, how long is left,
 * which modules it has, and its invoices. Reachable even when the
 * subscription has run out — it is the page that says so.
 */
class BillingController extends Controller
{
    public function __construct(protected ModuleService $modules)
    {
    }

    public function show(Request $request): JsonResponse
    {
        /** @var Tenant $tenant */
        $tenant = $request->attributes->get('tenant');
        $current = $tenant->currentSubscription();
        $plan = $current?->plan;

        return response()->json([
            'data' => [
                'tenant' => ['id' => $tenant->id, 'name' => $tenant->name, 'status' => $tenant->status],
                'access' => SubscriptionPayload::access($tenant, $current),
                'subscription' => SubscriptionPayload::subscription($current),
                'plan' => $plan ? [
                    'id' => $plan->id,
                    'name' => $plan->name,
                    'description' => $plan->description,
                    'price_formatted' => $plan->price->format(),
                    'price_yearly_formatted' => $plan->price_yearly->format(),
                    'limits' => $plan->featureMap(),
                ] : null,
                'modules' => $this->modules->statusFor($tenant)->values(),
                'history' => $tenant->subscriptions()->with('plan')->latest('id')->get()
                    ->map(fn (Subscription $s) => SubscriptionPayload::subscription($s))->values(),
                'invoices' => $tenant->invoices()->with('plan')->latest('id')->get()
                    ->map(fn ($inv) => SubscriptionPayload::invoice($inv))->values(),
                'support_email' => config('billing.support_email'),
                'support_phone' => config('billing.support_phone'),
            ],
        ]);
    }
}
