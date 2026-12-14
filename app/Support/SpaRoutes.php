<?php

namespace App\Support;

use Illuminate\Support\Facades\Cache;

/**
 * Which paths are real screens of the single-page app (GEN-005).
 *
 * Every page is served by one Blade view and routed in the browser, so the
 * server used to answer 200 for any path at all, including ones the app then
 * showed as "page not found". The screen list lives in the Vue router
 * (resources/js/router/index.js); it is read from there, so the two can never
 * disagree, and cached until that file changes.
 *
 * The router is two levels deep: top-level routes ("/app", "/platform") and
 * their children, whose paths are relative. When the file cannot be read,
 * every path is treated as a screen — the old behaviour — rather than the
 * whole app being served as a 404.
 */
class SpaRoutes
{
    public const ROUTER = 'resources/js/router/index.js';

    public static function isScreen(string $path): bool
    {
        $patterns = self::patterns();
        if ($patterns === null) {
            return true;
        }

        $path = '/'.trim($path, '/');
        foreach ($patterns as $pattern) {
            if (preg_match($pattern, $path)) {
                return true;
            }
        }

        return false;
    }

    /** @return list<string>|null */
    public static function patterns(): ?array
    {
        $file = base_path(self::ROUTER);
        if (! is_file($file)) {
            return null;
        }

        return Cache::rememberForever('spa-routes:'.filemtime($file), fn () => self::parse((string) file_get_contents($file)));
    }

    /** @return list<string> */
    public static function parse(string $source): array
    {
        preg_match_all("/^( *)(path|alias): '([^']*)'/m", $source, $matches, PREG_SET_ORDER);

        $patterns = [];
        $parent = '';
        $topIndent = null;

        foreach ($matches as [, $indent, $key, $path]) {
            $depth = strlen($indent);
            $topIndent ??= $depth;

            if (str_starts_with($path, '/')) {
                // A top-level route (or its alias): children below are under it.
                if ($key === 'path' && $depth === $topIndent) {
                    $parent = rtrim($path, '/');
                }
                $full = $path;
            } else {
                $full = $parent.($path === '' ? '' : '/'.$path);
            }

            // The router's own catch-all is the "page not found" screen.
            if (str_contains($full, ':pathMatch')) {
                continue;
            }

            $patterns[] = self::toRegex($full === '' ? '/' : $full);
        }

        return array_values(array_unique($patterns));
    }

    /**
     * "/app/hr/payroll/:id(\\d+)" becomes "#^/app/hr/payroll/(\d+)/?$#". Router
     * paths hold only letters, digits, dashes and slashes besides their params.
     */
    protected static function toRegex(string $path): string
    {
        $regex = preg_replace_callback(
            '/:(\w+)(?:\(((?:\\\\.|[^)])*)\))?/',
            fn (array $m) => '('.(($m[2] ?? '') !== '' ? str_replace('\\\\', '\\', $m[2]) : '[^/]+').')',
            $path,
        );

        return '#^'.rtrim($regex, '/').'/?$#';
    }
}
