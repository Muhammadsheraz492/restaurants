<?php

use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        api: __DIR__.'/../routes/api.php',
        commands: __DIR__.'/../routes/console.php',
        channels: __DIR__.'/../routes/channels.php',
        health: '/up',
    )
    ->withMiddleware(function (Middleware $middleware) {
        $middleware->alias([
            'tenant.active' => \App\Http\Middleware\EnsureTenantActive::class,
            'tenant.resolve' => \App\Http\Middleware\EnsureTenantActive::class.':resolve',
            'idempotency' => \App\Http\Middleware\Idempotency::class,
            'report.dates' => \App\Http\Middleware\ValidReportDates::class,
            'module' => \App\Http\Middleware\EnsureFeature::class,
            'feature' => \App\Http\Middleware\EnsureFeature::class,
            'branch.context' => \App\Http\Middleware\EnsureBranchContext::class,
            // Per-screen permissions, e.g. `perm:catalogue.taxes.edit`.
            'perm' => \App\Http\Middleware\EnsurePermission::class,
            'costs' => \App\Http\Middleware\HideCosts::class,
            // Phase 11: aggregator webhooks authenticate by their own token,
            // not a user session.
            'aggregator.token' => \App\Http\Middleware\AggregatorToken::class,
        ]);
        $middleware->appendToGroup('api', [
            \App\Http\Middleware\ApiToastResponse::class,
        ]);
        $middleware->throttleApi('api');
        $middleware->append(\App\Http\Middleware\SecurityHeaders::class);
        $middleware->prependToGroup('api', [
            \App\Http\Middleware\ThrottleApiByIp::class,
            \App\Http\Middleware\AccessTokenFromCookie::class,
        ]);
        $middleware->prependToPriorityList(
            before: \Illuminate\Contracts\Auth\Middleware\AuthenticatesRequests::class,
            prepend: \App\Http\Middleware\AccessTokenFromCookie::class,
        );

        $middleware->prependToPriorityList(
            before: \Illuminate\Routing\Middleware\SubstituteBindings::class,
            prepend: \App\Http\Middleware\EnsureTenantActive::class,
        );

        // NOTE: rate limiters are defined in AppServiceProvider::boot(), NOT
        // here. This closure runs while the application is still being built,
        // before the container is bound as the facade root, so calling a facade
        // at this point fails with "A facade root has not been set."
    })
    ->withExceptions(function (Exceptions $exceptions) {
        $exceptions->render(fn (\App\Exceptions\UnitConversionException $e, \Illuminate\Http\Request $request) => $request->expectsJson()
            ? response()->json(['message' => $e->getMessage()], 422)
            : null);
        // Allowed, but only once someone has looked: the screen asks, then
        // resends with the `confirm` field set (cash shortfall, overpayment…).
        $exceptions->render(fn (\App\Exceptions\NeedsConfirmationException $e, \Illuminate\Http\Request $request) => $request->expectsJson()
            ? response()->json([
                'message' => $e->getMessage(),
                'code' => $e->reason,
                'confirm' => $e->confirmField,
            ] + $e->details, 422)
            : null);

        // API callers must never receive Laravel's debug page or a database
        // stack trace. A deadlock is retryable and gets a conflict response;
        // every other unexpected JSON error gets a safe generic message.
        $exceptions->render(function (\Throwable $e, \Illuminate\Http\Request $request) {
            if (! $request->expectsJson()) {
                return null;
            }

            $message = strtolower($e->getMessage());
            $isDeadlock = $e instanceof \Illuminate\Database\QueryException
                && (str_contains($message, 'deadlock')
                    || str_contains($message, 'lock wait timeout')
                    || in_array((string) $e->getCode(), ['1213', '1205', '40001'], true));

            if ($isDeadlock) {
                return response()->json([
                    'message' => 'Another transaction is in progress. Please retry.',
                ], 409);
            }

            if ($e instanceof \Illuminate\Http\Exceptions\HttpResponseException
                || $e instanceof \Illuminate\Validation\ValidationException
                || $e instanceof \Illuminate\Auth\AuthenticationException
                || $e instanceof \Illuminate\Auth\Access\AuthorizationException
                || $e instanceof \Illuminate\Database\Eloquent\ModelNotFoundException) {
                return null;
            }

            $status = method_exists($e, 'getStatusCode') ? (int) $e->getStatusCode() : 500;
            if ($status > 0 && $status < 500) {
                return null;
            }

            return response()->json([
                'message' => 'The server could not complete that request. Please try again.',
            ], 500);
        });
    })->create();