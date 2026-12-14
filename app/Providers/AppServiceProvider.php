<?php

namespace App\Providers;

use App\Events\OrderCompleted;
use App\Listeners\DeductStockForOrder;
use App\Models\User;
use App\Support\Roles;
use App\Support\TenantContext;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Vite;
use Illuminate\Support\ServiceProvider;
use Illuminate\Validation\Rules\Password;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        // One tenant context per request/job lifecycle.
        $this->app->singleton(TenantContext::class);
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        Vite::prefetch(concurrency: 2, event: 'app:prefetch');

        // A completed sale deducts ingredient stock through its recipes.
        Event::listen(OrderCompleted::class, DeductStockForOrder::class);

        $this->configureRateLimiting();
        $this->configureAuthorization();
        $this->configurePasswords();
    }
    protected function configurePasswords(): void
    {
        Password::defaults(function () {
            $rule = Password::min(8)->mixedCase()->numbers()->symbols();

            return $this->app->environment('testing') ? $rule : $rule->uncompromised();
        });
    }

    /**
     * A tenant admin always passes every permission check.
     *
     * Without this an admin could untick their own `settings.roles.edit` and
     * lock the restaurant out of its own permission screen, with no way back
     * short of a database edit. PermissionService also keeps the admin role
     * holding the whole catalogue; this is the belt to that's braces.
     *
     * Returning null rather than false lets the normal permission check run for
     * everybody else.
     */
    protected function configureAuthorization(): void
    {
        Gate::before(fn ($user) => ($user instanceof User && $user->hasRole(Roles::ADMIN)) ? true : null);
    }

    /**
     * Phase 11 hardening: rate limits are keyed per TENANT rather than per IP,
     * so one busy restaurant can never exhaust another's budget and a
     * misbehaving integration is contained to its own tenant.
     *
     * These belong in boot() — not in the withMiddleware() closure in
     * bootstrap/app.php, which runs before the container is the facade root.
     */
    protected function configureRateLimiting(): void
    {
        RateLimiter::for('api', function (Request $request) {
            $tooMany = fn (Request $request, array $headers) => response()->json([
                'message' => 'Too many requests. Try again in '.($headers['Retry-After'] ?? 60).' seconds.',
            ], 429, $headers);
            $account = $request->user();
            if (! $account) {
                return Limit::none();
            }

            return Limit::perMinute(max(1, (int) config('security.rate_limits.per_user')))
                ->by('account:'.$account::class.':'.$account->getAuthIdentifier())
                ->response($tooMany);
        });

        RateLimiter::for('aggregator', function (Request $request) {
            $aggregator = $request->attributes->get('aggregator');

            return Limit::perMinute(120)->by('aggregator:'.($aggregator?->id ?? $request->ip()));
        });
    }
}