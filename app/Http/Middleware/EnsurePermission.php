<?php

namespace App\Http\Middleware;

use App\Support\Permissions;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Gates a tenant route on one or more catalogue permissions.
 *
 *   Route::get(...)->middleware('perm:catalogue.taxes.view');
 *   Route::post(...)->middleware('perm:pos.register.create');
 *
 * Several permissions separated by `|` pass if the user holds ANY of them,
 * which is how a screen that is reachable from two places is gated:
 *
 *   ->middleware('perm:pos.register.view|tables.plan.view')
 *
 * Must run after `auth:user` and `tenant.active` — the tenant context has to be
 * set before roles resolve, because roles are tenant-owned.
 *
 * Tenant admins bypass every check (see AppServiceProvider's Gate::before), so
 * an owner can never be locked out of their own restaurant.
 */
class EnsurePermission
{
    public function handle(Request $request, Closure $next, string ...$permissions): Response
    {
        $user = $request->user();

        if (! $user) {
            abort(401);
        }

        $wanted = collect($permissions)
            ->flatMap(fn (string $p) => explode('|', $p))
            ->map(fn (string $p) => trim($p))
            ->filter()
            ->values();

        // A typo in a route definition must fail loudly in development rather
        // than quietly granting access.
        $unknown = $wanted->reject(fn (string $p) => Permissions::exists($p));

        if ($unknown->isNotEmpty() && ! app()->isProduction()) {
            abort(500, 'Unknown permission(s) on this route: '.$unknown->implode(', '));
        }

        if ($wanted->isEmpty() || $wanted->contains(fn (string $p) => $user->can($p))) {
            return $next($request);
        }

        abort(403, 'You do not have permission to do that.');
    }
}
