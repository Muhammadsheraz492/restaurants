<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\SuperAdmin;
use App\Models\Tenant;
use App\Models\User;
use App\Support\AccessCookie;
use App\Support\RememberMe;
use App\Support\SessionPayload;
use App\Support\TenantContext;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * Single sign-in for the whole app. One email/password form handles both
 * platform super admins and tenant users; the response `type` tells the SPA
 * which area to enter. Super admins are checked first, then tenant users.
 *
 * Brute force is contained here rather than by the route-level throttle so
 * the lockout is keyed on the EMAIL being attacked (plus the caller's IP)
 * and the message tells the person how long to wait. A cashier who fat-
 * fingers their password five times is locked out for a minute, not the
 * whole restaurant.
 *
 * "Remember me" does not lengthen the access token. The access token always
 * lasts a working day and lives only in the tab's sessionStorage; remembering
 * a device stores a separate token on the account (see App\Support\RememberMe)
 * that the SPA redeems for a new access token when it opens without one.
 */
class AuthController extends Controller
{
    /** Failed attempts allowed per email+IP before the lockout kicks in. */
    public const MAX_ATTEMPTS = 5;

    /** How long a lockout lasts, in seconds. */
    public const DECAY_SECONDS = 60;

    /** Access-token lifetime. */
    public const SESSION_HOURS = 24;

    public function __construct(
        protected SessionPayload $payload,
        protected TenantContext $context,
        protected RememberMe $rememberMe,
        protected AccessCookie $accessCookie,
    ) {
    }

    public function login(Request $request): JsonResponse
    {
        $data = $request->validate([
            'email' => ['required', 'email'],
            'password' => ['required', 'string'],
            'remember' => ['sometimes', 'boolean'],
        ]);

        $remember = (bool) ($data['remember'] ?? false);

        $this->ensureIsNotRateLimited($request);

        // 1) Platform super admin?
        $admin = SuperAdmin::where('email', $data['email'])->first();
        if ($admin && Hash::check($data['password'], $admin->password)) {
            if (! $admin->is_active) {
                throw ValidationException::withMessages(['email' => ['This account has been disabled.']]);
            }

            RateLimiter::clear($this->throttleKey($request));

            return $this->signIn($admin, $request, $remember);
        }

        // 2) Tenant user? Email is unique per tenant, so match by password
        // across any tenants sharing this email.
        $candidates = User::withoutGlobalScopes()->where('email', $data['email'])->get();
        $user = $candidates->first(fn (User $u) => Hash::check($data['password'], $u->password));

        if (! $user) {
            RateLimiter::hit($this->throttleKey($request), self::DECAY_SECONDS);

            throw ValidationException::withMessages([
                'email' => ['These credentials do not match our records.'],
            ]);
        }

        $this->ensureUserMaySignIn($user);

        RateLimiter::clear($this->throttleKey($request));

        return $this->signIn($user, $request, $remember);
    }

    /**
     * Redeem the "remember me" cookie for a fresh access token. The SPA calls
     * this when it opens with no token in the tab — a new browser session on
     * a remembered device. A cookie that no longer matches (signed out, token
     * rotated, account gone) is cleared so the browser stops presenting it.
     */
    public function remember(Request $request): JsonResponse
    {
        $account = $this->rememberMe->redeem($request);

        if ($account instanceof User) {
            try {
                $this->ensureUserMaySignIn($account);
            } catch (ValidationException) {
                $account = null;
            }
        } elseif ($account instanceof SuperAdmin && ! $account->is_active) {
            $account = null;
        }

        if (! $account) {
            return response()
                ->json(['message' => 'Not remembered.'], 401)
                ->withCookie($this->rememberMe->forget(null, $request));
        }

        // Keep the device remembered without minting a new remember token —
        // that only happens on a real sign-in.
        return $this->signIn($account, $request, false);
    }

    /**
     * Build the sign-in response for an account that has passed every check.
     * Mints the access token and, when asked, the remember cookie.
     */
    protected function signIn(SuperAdmin|User $account, Request $request, bool $remember): JsonResponse
    {
        $expiresAt = now()->addHours(self::SESSION_HOURS);

        if ($account instanceof SuperAdmin) {
            $token = $account->createToken('platform', ['*'], $expiresAt)->plainTextToken;
            $response = response()->json([
                'type' => 'super_admin',
                'expires_at' => $expiresAt->toIso8601String(),
                'admin' => [
                    'id' => $account->id,
                    'name' => $account->name,
                    'email' => $account->email,
                ],
            ])
                ->withCookie($this->accessCookie->issue(AccessCookie::SUPER_ADMIN, $token, $expiresAt, $request))
                ->withCookie($this->accessCookie->forget(AccessCookie::USER, $request));
        } else {
            $tenant = Tenant::find($account->tenant_id);

            // Roles are tenant-owned, so they only resolve inside a tenant
            // context. Login sits OUTSIDE the `tenant.active` middleware —
            // nobody is authenticated yet when it runs — so it has to
            // establish the context itself. Without this the payload comes
            // back with no roles and no permissions, and the SPA lands the
            // user on the no-access screen with an empty sidebar.
            $this->context->set($tenant->id);
            $userPayload = $this->payload->user($account);

            $token = $account->createToken('pos', ['*'], $expiresAt)->plainTextToken;
            $response = response()->json([
                'type' => 'user',
                'expires_at' => $expiresAt->toIso8601String(),
                'user' => $userPayload,
                'tenant' => $this->payload->tenant($tenant, $account->current_branch_id),
            ])
                ->withCookie($this->accessCookie->issue(AccessCookie::USER, $token, $expiresAt, $request))
                ->withCookie($this->accessCookie->forget(AccessCookie::SUPER_ADMIN, $request));
        }

        if ($remember) {
            $response->withCookie($this->rememberMe->issue($account, $request));
        }

        return $response;
    }

    /**
     * A user with the right password can still be turned away: switched off
     * by their admin, or their restaurant cancelled or suspended.
     */
    protected function ensureUserMaySignIn(User $user): void
    {
        if (! $user->is_active) {
            throw ValidationException::withMessages(['email' => ['This account has been disabled.']]);
        }

        $tenant = Tenant::find($user->tenant_id); // excludes soft-deleted (cancelled)
        if (! $tenant) {
            throw ValidationException::withMessages(['email' => ['This account is no longer available.']]);
        }
        if ($tenant->isSuspended()) {
            throw ValidationException::withMessages(['email' => ['This account is suspended.']]);
        }
    }

    /**
     * Refuse the attempt outright once the email+IP pair has burnt through
     * its allowance. The message carries the wait so the SPA can show it as
     * is — nobody should have to guess whether to keep trying.
     */
    protected function ensureIsNotRateLimited(Request $request): void
    {
        $key = $this->throttleKey($request);

        if (! RateLimiter::tooManyAttempts($key, self::MAX_ATTEMPTS)) {
            return;
        }

        $seconds = RateLimiter::availableIn($key);

        throw ValidationException::withMessages([
            'email' => [
                "Too many sign-in attempts. This account is temporarily locked — please try again in {$seconds} seconds.",
            ],
        ])->status(429);
    }

    protected function throttleKey(Request $request): string
    {
        return 'login:'.Str::lower(Str::transliterate((string) $request->input('email'))).'|'.$request->ip();
    }
}