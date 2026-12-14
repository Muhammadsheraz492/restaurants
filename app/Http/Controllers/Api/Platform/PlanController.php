<?php

namespace App\Http\Controllers\Api\Platform;

use App\Http\Controllers\Controller;
use App\Models\Module;
use App\Models\Plan;
use App\Models\PlanFeature;
use App\Services\ModuleService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;

/**
 * Plans: a name, a monthly and a yearly price, a trial, the modules it
 * includes and the limits it carries.
 */
class PlanController extends Controller
{
    public function index(): JsonResponse
    {
        $plans = Plan::with(['features', 'modules'])->withCount('subscriptions')->ordered()->get();

        return response()->json(['data' => $plans->map(fn (Plan $p) => $this->payload($p))]);
    }

    public function show(Plan $plan): JsonResponse
    {
        return response()->json(['data' => $this->payload($plan->load(['features', 'modules'])->loadCount('subscriptions'))]);
    }

    public function store(Request $request): JsonResponse
    {
        $data = $this->validateData($request);

        $plan = DB::transaction(function () use ($data) {
            $plan = Plan::create([
                'name' => $data['name'],
                'slug' => $data['slug'] ?? $this->uniqueSlug($data['name']),
                'description' => $data['description'] ?? null,
                'price' => $data['price'],
                'price_yearly' => $data['price_yearly'] ?? $data['price'] * 12,
                'billing_period' => 'monthly',
                'trial_days' => $data['trial_days'] ?? 0,
                'has_trial' => $data['has_trial'] ?? (($data['trial_days'] ?? 0) > 0),
                'is_active' => $data['is_active'] ?? true,
                'is_public' => $data['is_public'] ?? true,
                'is_popular' => $data['is_popular'] ?? false,
                'sort_order' => $data['sort_order'] ?? 0,
            ]);

            $this->syncLimits($plan, $data['limits'] ?? []);
            $this->syncModules($plan, $data['modules'] ?? []);

            return $plan->fresh(['features', 'modules']);
        });

        return response()->json(['data' => $this->payload($plan)], 201);
    }

    public function update(Request $request, Plan $plan): JsonResponse
    {
        $data = $this->validateData($request, $plan);

        [$plan, $touched] = DB::transaction(function () use ($data, $plan) {
            $plan->update(array_filter([
                'name' => $data['name'] ?? null,
                'slug' => $data['slug'] ?? null,
                'description' => array_key_exists('description', $data) ? ($data['description'] ?? '') : null,
                'price' => $data['price'] ?? null,
                'price_yearly' => $data['price_yearly'] ?? null,
                'trial_days' => $data['trial_days'] ?? null,
                'has_trial' => $data['has_trial'] ?? null,
                'is_active' => $data['is_active'] ?? null,
                'is_public' => $data['is_public'] ?? null,
                'is_popular' => $data['is_popular'] ?? null,
                'sort_order' => $data['sort_order'] ?? null,
            ], fn ($v) => $v !== null));

            if (array_key_exists('limits', $data)) {
                $this->syncLimits($plan, $data['limits'] ?? []);
            }
            if (array_key_exists('modules', $data)) {
                $this->syncModules($plan, $data['modules'] ?? []);
            }

            // Tenants on this plan follow it: their modules are rewritten and
            // their cached limits dropped, so the change shows on next call.
            $touched = app(ModuleService::class)->resyncPlanTenants($plan);

            return [$plan->fresh(['features', 'modules'])->loadCount('subscriptions'), $touched];
        });

        return response()->json([
            'data' => $this->payload($plan),
            'meta' => ['tenants_resynced' => $touched],
        ]);
    }

    public function destroy(Plan $plan): JsonResponse
    {
        if ($plan->subscriptions()->exists()) {
            return response()->json(['message' => 'This plan has subscriptions on it. Deactivate it instead of deleting it.'], 422);
        }
        $plan->delete();

        return response()->json(['message' => 'Plan deleted.']);
    }

    protected function validateData(Request $request, ?Plan $plan = null): array
    {
        $required = $plan ? 'sometimes' : 'required';

        return $request->validate([
            'name' => [$required, 'string', 'max:255'],
            'slug' => ['sometimes', 'nullable', 'string', 'max:255', Rule::unique('plans', 'slug')->ignore($plan?->id)],
            'description' => ['sometimes', 'nullable', 'string'],
            'price' => [$required, 'integer', 'min:0'], // monthly, paisa
            'price_yearly' => ['sometimes', 'integer', 'min:0'], // paisa
            'trial_days' => ['sometimes', 'integer', 'min:0', 'max:365'],
            'has_trial' => ['sometimes', 'boolean'],
            'is_active' => ['sometimes', 'boolean'],
            'is_public' => ['sometimes', 'boolean'],
            'is_popular' => ['sometimes', 'boolean'],
            'sort_order' => ['sometimes', 'integer', 'min:0', 'max:99999'],
            'modules' => ['sometimes', 'array'],
            'modules.*' => ['string', Rule::exists('modules', 'slug')],
            // Every plan states its own ceilings. Null means unlimited.
            'limits' => [$required, 'array'],
            'limits.max_branches' => ['present', 'nullable', 'integer', 'min:1'],
            'limits.max_users' => ['present', 'nullable', 'integer', 'min:1'],
            'limits.max_terminals' => ['present', 'nullable', 'integer', 'min:1'],
        ], [
            // PLT-002: a limit below 1 is refused, never quietly changed.
            'limits.*.min' => 'The :attribute limit must be at least 1. For no limit, switch on Unlimited.',
        ], [
            'limits.max_branches' => 'branches',
            'limits.max_users' => 'users',
            'limits.max_terminals' => 'terminals',
        ]);
    }

    protected function syncLimits(Plan $plan, array $limits): void
    {
        $plan->features()->delete();
        foreach ((array) config('billing.limits') as $key) {
            if (! array_key_exists($key, $limits)) {
                continue;
            }
            $plan->features()->create([
                'key' => $key,
                'type' => PlanFeature::TYPE_LIMIT,
                'value' => $limits[$key] === null ? null : (string) (int) $limits[$key],
            ]);
        }
    }

    /** Core modules are implied; only the optional ones are stored. */
    protected function syncModules(Plan $plan, array $slugs): void
    {
        $ids = Module::whereIn('slug', $slugs)->where('is_core', false)->pluck('id');
        $plan->modules()->sync($ids);
    }

    protected function payload(Plan $plan): array
    {
        $limits = [];
        foreach ((array) config('billing.limits') as $key) {
            // Absent on an old plan reads as unlimited, the same as the gate.
            $limits[$key] = $plan->featureMap()[$key] ?? null;
        }

        return [
            'id' => $plan->id,
            'name' => $plan->name,
            'slug' => $plan->slug,
            'description' => $plan->description,
            'price' => $plan->price->paisa,
            'price_formatted' => $plan->price->format(),
            'price_yearly' => $plan->price_yearly->paisa,
            'price_yearly_formatted' => $plan->price_yearly->format(),
            'trial_days' => $plan->trial_days,
            'has_trial' => $plan->has_trial,
            'is_active' => $plan->is_active,
            'is_public' => $plan->is_public,
            'is_popular' => $plan->is_popular,
            'sort_order' => $plan->sort_order,
            'subscriptions_count' => $plan->subscriptions_count ?? null,
            'limits' => $limits,
            'modules' => $plan->modules->pluck('slug')->values(),
            'module_slugs' => $plan->moduleSlugs(),
        ];
    }

    protected function uniqueSlug(string $name): string
    {
        $base = Str::slug($name) ?: 'plan';
        $slug = $base;
        $i = 1;
        while (Plan::where('slug', $slug)->exists()) {
            $slug = $base.'-'.(++$i);
        }

        return $slug;
    }
}
