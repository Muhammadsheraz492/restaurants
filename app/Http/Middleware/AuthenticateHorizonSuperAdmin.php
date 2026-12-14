<?php

namespace App\Http\Middleware;

use App\Models\SuperAdmin;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\RateLimiter;
use Symfony\Component\HttpFoundation\Response;

/**
 * Only a platform super admin may open Horizon (SEC-001). Horizon is a plain
 * web page, outside the SPA's /api cookie, so the browser asks for the super
 * admin's email and password itself (HTTP Basic, over https) and sends them
 * with every Horizon request. Wrong guesses are limited per IP. Restaurant
 * users, disabled admins and anyone without credentials are refused.
 */
class AuthenticateHorizonSuperAdmin
{
    protected const MAX_ATTEMPTS = 5;

    protected const DECAY_SECONDS = 60;

    public function handle(Request $request, Closure $next): Response
    {
        $key = 'horizon-login:'.$request->ip();

        if (RateLimiter::tooManyAttempts($key, self::MAX_ATTEMPTS)) {
            return response('Too many attempts. Try again in '.RateLimiter::availableIn($key).' seconds.', 429)
                ->header('Retry-After', (string) RateLimiter::availableIn($key));
        }

        $email = (string) $request->getUser();
        $password = (string) $request->getPassword();
        $admin = $email !== '' ? SuperAdmin::where('email', $email)->first() : null;

        if (! $admin || ! $admin->is_active || ! Hash::check($password, $admin->password)) {
            if ($email !== '') {
                RateLimiter::hit($key, self::DECAY_SECONDS);
            }

            return response('Super admin sign-in required.', 401)
                ->header('WWW-Authenticate', 'Basic realm="Horizon", charset="UTF-8"');
        }

        RateLimiter::clear($key);
        $request->attributes->set('horizon_admin', $admin);

        return $next($request);
    }
}