<?php

namespace App\Http\Middleware;

use App\Models\Tenant;
use App\Support\TenantContext;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * For tenant (/api/v1/*) routes: resolves the tenant from the authenticated
 * user, sets the tenant context (so global scopes bind), and blocks the
 * request when the user or tenant is not in good standing.
 *
 * `tenant.resolve` (mode "resolve") does only the first half: the handful of
 * routes a locked-out tenant may still call — who am I, sign out, and the
 * billing page that tells them why — run under that.
 *
 * Must run after `auth:user`.
 */
class EnsureTenantActive
{
    public function __construct(protected TenantContext $context)
    {
    }

    public function handle(Request $request, Closure $next, string $mode = 'gate'): Response
    {
        $user = $request->user();
        if (! $user || ! $user->tenant_id) {
            abort(403, 'No tenant associated with this account.');
        }
        if (! $user->is_active) {
            abort(403, 'Your account has been disabled.');
        }

        // Tenant model is not tenant-scoped, so this is a direct lookup. A
        // cancelled tenant is soft-deleted; it still resolves so the person
        // can be told, and signed out, rather than met with "not found".
        $tenant = Tenant::withTrashed()->find($user->tenant_id);
        if (! $tenant) {
            abort(403, 'Tenant not found.');
        }

        // Bind the tenant for the rest of the request lifecycle.
        $this->context->set($tenant->id);
        $request->attributes->set('tenant', $tenant);

        if ($mode === 'gate' && ($reason = $tenant->blockedReason()) !== null) {
            return response()->json([
                'message' => self::messageFor($tenant, $reason),
                'status' => $tenant->status,
                'reason' => $reason,
                'error' => 'tenant_blocked',
            ], 403);
        }

        return $next($request);
    }

    public static function messageFor(Tenant $tenant, string $reason): string
    {
        return match ($reason) {
            'suspended' => 'This account is suspended.'.($tenant->suspension_reason ? ' Reason: '.$tenant->suspension_reason : ''),
            'cancelled' => 'This account has been cancelled.',
            'expired' => $tenant->trial_ends_at && $tenant->currentSubscription()?->isTrialOnly()
                ? 'The free trial has ended. Subscribe to keep using the system.'
                : 'The subscription has expired. Renew to keep using the system.',
            default => 'This account is not active.',
        };
    }
}
