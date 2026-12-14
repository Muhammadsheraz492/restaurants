<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Cache;
use Symfony\Component\HttpFoundation\Response;

/**
 * Makes mutating requests safe to retry. When a client sends an
 * `Idempotency-Key` header on a POST/PUT/PATCH/DELETE, the first successful
 * response is cached and replayed for any subsequent request carrying the
 * same key, so a double-tapped "Pay" or a retried order does not create
 * duplicate records.
 *
 * Keys are scoped by tenant + user so they cannot collide across accounts.
 */
class Idempotency
{
    /** How long a stored response is replayable. */
    protected int $ttlSeconds = 86400; // 24h

    public function handle(Request $request, Closure $next): Response
    {
        $key = $request->header('Idempotency-Key');

        if (! $key || ! in_array($request->method(), ['POST', 'PUT', 'PATCH', 'DELETE'], true)) {
            return $next($request);
        }

        $cacheKey = $this->cacheKey($request, $key);
        $fingerprint = $this->fingerprint($request);

        // Replay a previously stored response if we have one.
        if ($stored = Cache::get($cacheKey)) {
            return $this->replay($stored, $fingerprint);
        }

        // Use a short lock so two concurrent identical requests don't both run.
        $lock = Cache::lock($cacheKey.':lock', 10);

        if (! $lock->get()) {
            return response()->json([
                'message' => 'A request with this Idempotency-Key is already in progress.',
            ], 409);
        }

        try {
            // Re-check inside the lock in case the first request just finished.
            if ($stored = Cache::get($cacheKey)) {
                return $this->replay($stored, $fingerprint);
            }

            $response = $next($request);

            // Only cache successful, text responses. A failed request is not
            // stored, so it can be corrected and retried with the same key.
            // Binary downloads (PDFs, exports, images, etc.) must not be
            // written to the database cache value column because they are
            // not safely replayable as text.
            if ($response->isSuccessful() && $this->isCacheableResponse($response)) {
                Cache::put($cacheKey, [
                    'fingerprint' => $fingerprint,
                    'status' => $response->getStatusCode(),
                    'headers' => ['Content-Type' => $response->headers->get('Content-Type', 'application/json')],
                    'body' => $response->getContent(),
                ], $this->ttlSeconds);
            }

            return $response;
        } finally {
            $lock->release();
        }
    }

    /**
     * The stored response for a repeat of the same request, or a refusal when
     * the key comes back with a different request.
     *
     * @param  array<string, mixed>  $stored
     */
    protected function replay(array $stored, string $fingerprint): Response
    {
        // Entries stored before fingerprints existed carry none; they replay.
        if (isset($stored['fingerprint']) && ! hash_equals($stored['fingerprint'], $fingerprint)) {
            return response()->json([
                'message' => 'This Idempotency-Key was already used for a different request. Send a new key for a new request.',
            ], 422);
        }

        return response($stored['body'], $stored['status'])
            ->withHeaders($stored['headers'])
            ->header('Idempotent-Replayed', 'true');
    }
    protected function fingerprint(Request $request): string
    {
        $normalise = function (mixed $value) use (&$normalise): mixed {
            if ($value instanceof UploadedFile) {
                return 'file:'.hash_file('sha256', $value->getRealPath());
            }
            if (is_array($value)) {
                if (! array_is_list($value)) {
                    ksort($value);
                }

                return array_map($normalise, $value);
            }

            return $value;
        };

        return hash('sha256', json_encode([
            strtoupper($request->method()),
            $request->fullUrl(),
            $normalise($request->all()),
        ]));
    }

    protected function isCacheableResponse(Response $response): bool
    {
        $contentType = strtolower((string) $response->headers->get('Content-Type', ''));

        return str_starts_with($contentType, 'application/json')
            || str_starts_with($contentType, 'text/');
    }

    protected function cacheKey(Request $request, string $key): string
    {
        $tenantId = optional($request->user())->tenant_id ?? 'none';
        $userId = optional($request->user())->id ?? 'guest';

        return 'idempotency:'.$tenantId.':'.$userId.':'
            .strtoupper($request->method()).':'.$request->path().':'.$key;
    }
}