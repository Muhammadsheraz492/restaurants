<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Security response headers (SEC-003)
    |--------------------------------------------------------------------------
    | Sent on every response by App\Http\Middleware\SecurityHeaders.
    */

    'headers' => [
        'enabled' => env('SECURITY_HEADERS_ENABLED', true),

        // Content-Security-Policy. Extra origins (space separated) for when
        // the app loads something from another host.
        'csp' => env('SECURITY_CSP_ENABLED', true),
        'csp_connect_extra' => env('SECURITY_CSP_CONNECT_EXTRA', ''),
        'csp_img_extra' => env('SECURITY_CSP_IMG_EXTRA', ''),

        // Strict-Transport-Security: only ever sent over https.
        'hsts_max_age' => (int) env('SECURITY_HSTS_MAX_AGE', 31536000),

        // The websocket the browser opens for live updates (the same values
        // the SPA is built with), allowed in the CSP's connect-src.
        'reverb' => [
            'host' => env('VITE_REVERB_HOST', env('REVERB_HOST')),
            'port' => env('VITE_REVERB_PORT', env('REVERB_PORT')),
            'scheme' => env('VITE_REVERB_SCHEME', env('REVERB_SCHEME', 'http')),
        ],
    ],

    /*
    |--------------------------------------------------------------------------
    | API rate limits (SEC-004)
    |--------------------------------------------------------------------------
    | Requests per minute on /api. Each IP address has its own allowance, and
    | each signed-in account another, so one device or one user cannot use up
    | everyone's. Every till in a restaurant often shares one public IP, so
    | the per-IP figure should cover a busy restaurant.
    */

    'rate_limits' => [
        'per_ip' => (int) env('API_RATE_LIMIT_PER_IP', 300),
        'per_user' => (int) env('API_RATE_LIMIT_PER_USER', 300),
    ],

    'fiscal_allowed_hosts' => array_values(array_filter(array_map(
        'trim',
        explode(',', (string) env('FISCAL_ALLOWED_HOSTS', 'fbr.gov.pk')),
    ))),

];