<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\Tenant;
use App\Models\User;
use App\Services\PermissionService;
use App\Support\AccessCookie;
use App\Support\RememberMe;
use App\Support\SessionPayload;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\Password;
use Illuminate\Validation\ValidationException;

/**
 * Tenant user authentication for /api/v1. Because email is unique per tenant
 * (not globally), the login payload must identify the tenant by slug.
 */
class AuthController extends Controller
{
    public function __construct(
        protected SessionPayload $payload,
        protected PermissionService $permissions,
    )
    {
    }

    public function login(Request $request): JsonResponse
    {
        // Keep existing tenants in step with newly split permission screens
        // before their session payload is built.
        $this->permissions->ensureCatalogue();

        $data = $request->validate([
            'email' => ['required', 'email'],
            'password' => ['required', 'string'],
        ]);

        // Email is unique per tenant, not globally, so there may be more than
        // one user with this email across tenants. Resolve by matching the
        // password (and an active account) to pick the right one.
        $candidates = User::withoutGlobalScopes()
            ->where('email', $data['email'])
            ->get();

        $user = $candidates->first(fn (User $u) => Hash::check($data['password'], $u->password));

        if (! $user) {
            throw ValidationException::withMessages([
                'email' => ['These credentials do not match our records.'],
            ]);
        }

        if (! $user->is_active) {
            throw ValidationException::withMessages([
                'email' => ['This account has been disabled.'],
            ]);
        }

        // Tenant::find excludes soft-deleted (cancelled) tenants.
        $tenant = Tenant::find($user->tenant_id);

        if (! $tenant) {
            throw ValidationException::withMessages([
                'email' => ['This account is no longer available.'],
            ]);
        }

        // A suspended or expired tenant still signs in: the session payload's
        // `access` block sends the SPA to the page that says why, and what to
        // do about it, rather than a bare "suspended" under the email box.
        $token = $user->createToken('pos')->plainTextToken;
        $userPayload = $this->payload->user($user);

        return response()->json([
            'token' => $token,
            'user' => $userPayload,
            'tenant' => $this->payload->tenant($tenant, $user->current_branch_id),
        ]);
    }

    public function me(Request $request): JsonResponse
    {
        $this->permissions->ensureCatalogue();

        $user = $request->user();
        $tenant = $request->attributes->get('tenant')
            ?? Tenant::withTrashed()->findOrFail($user->tenant_id);

        $userPayload = $this->payload->user($user);

        return response()->json([
            'user' => $userPayload,
            'tenant' => $this->payload->tenant($tenant, $user->current_branch_id),
        ]);
    }

    /**
     * Change your own password (Settings › Password). The current password
     * is required so a walked-away-from terminal cannot be used to lock the
     * real owner out. Every OTHER session is signed out; this one stays.
     */
    public function updatePassword(Request $request): JsonResponse
    {
        $data = $request->validate([
            'current_password' => ['required', 'string', 'current_password:user'],
            'password' => ['required', 'string', 'confirmed', Password::defaults(), 'different:current_password'],
        ]);

        $user = $request->user();
        $user->forceFill(['password' => $data['password']])->save();

        $user->tokens()->where('id', '!=', $user->currentAccessToken()->id)->delete();

        return response()->json(['message' => 'Your password has been updated.']);
    }

    public function updateProfile(Request $request): JsonResponse
    {
        $user = $request->user();

        $data = $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'email' => [
                'required',
                'string',
                'lowercase',
                'email',
                'max:255',
                Rule::unique(User::class, 'email')
                    ->where(fn ($query) => $query->where('tenant_id', $user->tenant_id))
                    ->ignore($user->id),
            ],
        ]);

        $user->fill($data)->save();

        return response()->json([
            'message' => 'Your profile has been updated.',
            'user' => $this->payload->user($user->fresh()),
        ]);
    }

    public function logout(Request $request, RememberMe $rememberMe): JsonResponse
    {
        $user = $request->user();
        $user?->currentAccessToken()?->delete();

        // Signing out also forgets the device: the remember token on the
        // account is blanked and the cookie expired.
        return response()
            ->json(['message' => 'Logged out.'])
            ->withCookie($rememberMe->forget($user, $request))
            ->withCookie(app(AccessCookie::class)->forget(AccessCookie::USER, $request));
    }
}