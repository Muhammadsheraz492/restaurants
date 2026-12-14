<?php

/*
|--------------------------------------------------------------------------
| Cross-Origin Resource Sharing (CORS)
|--------------------------------------------------------------------------
|
| SEC-006: the SPA is served from APP_URL, so the API only answers browsers on
| that origin. Without this file Laravel's default allowed every origin ('*').
| Extra browser origins (a separate admin domain, a staging front end) go in
| CORS_ALLOWED_ORIGINS, comma separated. Server-to-server callers such as the
| delivery-aggregator webhooks are not affected: CORS only applies in browsers.
|
*/

$origin = static function (?string $url): ?string {
    $parts = parse_url(trim((string) $url));
    if (empty($parts['scheme']) || empty($parts['host'])) {
        return null;
    }

    return $parts['scheme'].'://'.$parts['host'].(isset($parts['port']) ? ':'.$parts['port'] : '');
};

$origins = array_merge(
    [env('APP_URL')],
    explode(',', (string) env('CORS_ALLOWED_ORIGINS', '')),
);

return [

    'paths' => ['api/*', 'sanctum/csrf-cookie'],

    'allowed_methods' => ['GET', 'POST', 'PUT', 'PATCH', 'DELETE', 'OPTIONS'],

    'allowed_origins' => array_values(array_unique(array_filter(array_map($origin, $origins)))),

    'allowed_origins_patterns' => [],

    'allowed_headers' => [
        'Accept',
        'Authorization',
        'Content-Type',
        'X-Requested-With',
        'X-XSRF-TOKEN',
        'X-Toast',
        'Idempotency-Key',
    ],

    'exposed_headers' => ['Retry-After', 'X-RateLimit-Limit', 'X-RateLimit-Remaining', 'X-Toast-Type', 'X-Toast-Message', 'Content-Disposition'],

    'max_age' => 3600,

    // The login lives in an httpOnly cookie (SEC-008) and the SPA is same-origin,
    // so cross-origin requests never need credentials.
    'supports_credentials' => false,

];
