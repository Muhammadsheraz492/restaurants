<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Symfony\Component\HttpFoundation\Response;

class ThrottleApiByIp
{
    protected const DECAY_SECONDS = 60;

    public function handle(Request $request, Closure $next): Response
    {
        $max = max(1, (int) config('security.rate_limits.per_ip'));
        $key = 'api-ip:'.$request->ip();

        if (RateLimiter::tooManyAttempts($key, $max)) {
            $retryAfter = RateLimiter::availableIn($key);

            return response()->json([
                'message' => "Too many requests. Try again in {$retryAfter} seconds.",
            ], 429, [
                'Retry-After' => $retryAfter,
                'X-RateLimit-Limit' => $max,
                'X-RateLimit-Remaining' => 0,
            ]);
        }

        RateLimiter::hit($key, self::DECAY_SECONDS);

        $response = $next($request);
        $response->headers->set('X-RateLimit-Limit', (string) $max);
        $response->headers->set('X-RateLimit-Remaining', (string) max(0, $max - RateLimiter::attempts($key)));

        return $response;
    }
}