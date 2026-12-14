<?php

namespace App\Http\Middleware;

use App\Support\AccessCookie;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Lets the SPA authenticate with its httpOnly access cookie (SEC-008): when a
 * request carries no Authorization header, the cookie's token is put there,
 * so Sanctum and every guard see an ordinary Bearer request. Requests that
 * send their own header (API clients, the aggregator webhooks) are untouched.
 *
 * Cross-site request forgery: the cookie is only used when the request also
 * says it comes from the app (X-Requested-With: XMLHttpRequest, which every
 * SPA call sends). Another site cannot add that header without a CORS
 * preflight that is never granted with credentials, and with SameSite=Strict
 * its requests do not carry the cookie in the first place.
 */
class AccessTokenFromCookie
{
    public function __construct(protected AccessCookie $cookies)
    {
    }

    public function handle(Request $request, Closure $next): Response
    {
        if (! $request->headers->has('Authorization')
            && $request->headers->get('X-Requested-With') === 'XMLHttpRequest') {
            $name = $request->is('api/platform', 'api/platform/*') ? AccessCookie::SUPER_ADMIN : AccessCookie::USER;
            $token = $this->cookies->token($request, $name);

            if ($token !== null) {
                $request->headers->set('Authorization', 'Bearer '.$token);
            }
        }

        return $next($request);
    }
}
