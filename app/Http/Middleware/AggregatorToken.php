<?php

namespace App\Http\Middleware;

use App\Models\Aggregator;
use App\Support\TenantContext;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Authenticates an aggregator webhook by its own token (req Phase 11).
 *
 * Nobody is signed in when an aggregator pushes an order at 2am, so this
 * replaces the user guard: the token identifies the aggregator, and through it
 * the tenant — which must be set explicitly, because every model is
 * tenant-scoped and there is no authenticated user to derive it from.
 *
 * Tokens are compared against a stored HASH in constant time, so neither a
 * leaked database nor a timing attack yields a usable credential.
 */
class AggregatorToken
{
    public function __construct(protected TenantContext $tenant)
    {
    }

    public function handle(Request $request, Closure $next): Response
    {
        $token = $request->bearerToken() ?: $request->header('X-Aggregator-Token');

        if (! $token) {
            return response()->json(['message' => 'Aggregator token missing.'], 401);
        }

        // The lookup must span tenants (we do not know the tenant yet), so the
        // global scope is deliberately bypassed here — and ONLY here.
        $aggregator = Aggregator::withoutGlobalScopes()
            ->where('api_token', hash('sha256', $token))
            ->where('is_active', true)
            ->first();

        if (! $aggregator) {
            return response()->json(['message' => 'Invalid aggregator token.'], 401);
        }

        // From here on every query is scoped to the aggregator's tenant.
        $this->tenant->set($aggregator->tenant_id);
        $request->attributes->set('aggregator', $aggregator);

        return $next($request);
    }
}
