<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Vite;
use Symfony\Component\HttpFoundation\Response;

class SecurityHeaders
{
    public function handle(Request $request, Closure $next): Response
    {
        $response = $next($request);

        // Kept apart from the security switch below: hiding the site from
        // search engines must not depend on the other headers being on.
        if (! config('app.search_indexing')) {
            $response->headers->set('X-Robots-Tag', 'noindex, nofollow');
        }

        if (! config('security.headers.enabled')) {
            return $response;
        }

        $headers = $response->headers;

        if (config('security.headers.csp') && ! $request->is('horizon', 'horizon/*')) {
            $headers->set('Content-Security-Policy', $this->contentSecurityPolicy());
        }

        if ($request->isSecure()) {
            $headers->set('Strict-Transport-Security', 'max-age='.config('security.headers.hsts_max_age').'; includeSubDomains');
        }

        $headers->set('Referrer-Policy', 'strict-origin-when-cross-origin');
        $headers->set('Permissions-Policy', 'camera=(), microphone=(), geolocation=(), payment=(), usb=(), serial=(), bluetooth=()');
        $headers->set('X-Content-Type-Options', 'nosniff');

        return $response;
    }

    protected function contentSecurityPolicy(): string
    {
        $connect = ["'self'", ...$this->reverbOrigins(), ...$this->extra('security.headers.csp_connect_extra')];
        $script = ["'self'"];
        $style = ["'self'", "'unsafe-inline'", 'https://fonts.bunny.net'];

        // `npm run dev`: the page loads its code from the Vite dev server.
        if (Vite::isRunningHot()) {
            $dev = rtrim((string) file_get_contents(public_path('hot')));
            $script[] = $dev;
            $style[] = $dev;
            $connect[] = $dev;
            $connect[] = preg_replace('#^http#', 'ws', $dev);
        }

        $directives = [
            'default-src' => ["'self'"],
            'script-src' => $script,
            'style-src' => $style,
            'font-src' => ["'self'", 'data:', 'https://fonts.bunny.net'],
            'img-src' => ["'self'", 'data:', 'blob:', ...$this->extra('security.headers.csp_img_extra')],
            'connect-src' => $connect,
            'frame-src' => ["'self'", 'blob:'],
            'frame-ancestors' => ["'self'"],
            'object-src' => ["'none'"],
            'base-uri' => ["'self'"],
            'form-action' => ["'self'"],
        ];

        return collect($directives)
            ->map(fn (array $sources, string $name) => $name.' '.implode(' ', array_unique($sources)))
            ->implode('; ');
    }

    /** The websocket address the browser connects to for live updates. */
    protected function reverbOrigins(): array
    {
        $host = config('security.headers.reverb.host');
        if (! $host) {
            return [];
        }

        $secure = config('security.headers.reverb.scheme') === 'https';
        $port = config('security.headers.reverb.port');
        $origin = ($secure ? 'wss://' : 'ws://').$host.($port ? ':'.$port : '');

        return [$origin];
    }

    /** @return list<string> */
    protected function extra(string $key): array
    {
        return array_values(array_filter(preg_split('/\s+/', (string) config($key)) ?: []));
    }
}