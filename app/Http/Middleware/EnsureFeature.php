<?php

namespace App\Http\Middleware;

use App\Models\Tenant;
use App\Services\FeatureService;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Gates a tenant route behind a plan module, e.g. `->middleware('module:kitchen')`
 * or `module:inventory,purchasing` (every one named is required). The old
 * `feature:kitchen_display` spelling still works — a flag is now just the
 * module it used to gate. Must run after `tenant.active`.
 */
class EnsureFeature
{
    public function __construct(protected FeatureService $features)
    {
    }

    public function handle(Request $request, Closure $next, string ...$modules): Response
    {
        $tenant = $request->attributes->get('tenant');
        if (! $tenant instanceof Tenant) {
            abort(403, 'No tenant context.');
        }

        foreach ($modules as $module) {
            if (! $this->features->allows($tenant, $module)) {
                $name = config('billing.legacy_flags.'.$module, $module);

                return response()->json([
                    'message' => "The '{$name}' module is not included in your plan.",
                    'error' => 'module_disabled',
                    'module' => $name,
                ], 403);
            }
        }

        return $next($request);
    }
}
