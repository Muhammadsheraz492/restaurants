<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Jobs\SendPasswordResetLink;
use App\Models\SuperAdmin;
use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;
use Illuminate\Validation\Rules\Password;
use Illuminate\Validation\ValidationException;

/**
 * "Forgot password" for the unified sign-in.
 *
 * Laravel's password broker is bypassed on purpose: it assumes an email maps
 * to exactly one account, but here an email is unique per TENANT, and the
 * same address may also belong to a platform super admin. So one link is sent
 * to the address, and redeeming it sets a new password on every account that
 * shares it — whoever reads that mailbox owns those accounts anyway, and the
 * sign-in screen already lets them pick between tenants by password.
 *
 * The response to a reset request is identical whether or not the address is
 * known, and it takes the same time (the real work runs on the queue),
 * so the endpoint cannot be used to enumerate customers.
 */
class PasswordResetController extends Controller
{
    /** How long a reset link stays valid, in minutes. */
    public const EXPIRES_MINUTES = 60;

    /** Reset requests allowed per email per hour before they are dropped. */
    public const MAX_REQUESTS = 3;

    public function forgot(Request $request): JsonResponse
    {
        $data = $request->validate([
            'email' => ['required', 'email'],
        ]);

        // SEC-007: the lookup, token and mail run on the queue for every
        // address, so a registered email answers exactly as fast as an unknown
        // one and the response time no longer reveals which emails exist.
        SendPasswordResetLink::dispatch(Str::lower($data['email']));

        return response()->json(['message' => 'If an account exists for that email, a reset link is on its way.']);
    }

    public function reset(Request $request): JsonResponse
    {
        $data = $request->validate([
            'email' => ['required', 'email'],
            'token' => ['required', 'string'],
            'password' => ['required', 'string', 'confirmed', Password::defaults()],
        ]);

        $email = Str::lower($data['email']);

        $record = DB::table('password_reset_tokens')->where('email', $email)->first();

        $valid = $record
            && Hash::check($data['token'], $record->token)
            && $record->created_at
            && now()->diffInMinutes($record->created_at, true) < self::EXPIRES_MINUTES;

        if (! $valid) {
            throw ValidationException::withMessages([
                'token' => ['This password reset link is invalid or has expired. Please request a new one.'],
            ]);
        }

        $accounts = self::accountsFor($email);

        foreach ($accounts as $account) {
            $account->forceFill(['password' => $data['password']])->save();
            // Anyone holding an old token for this account is signed out —
            // that is the point of changing a password.
            $account->tokens()->delete();
        }

        DB::table('password_reset_tokens')->where('email', $email)->delete();
        RateLimiter::clear('password-reset:'.$email);

        return response()->json(['message' => 'Your password has been reset. You can now sign in with it.']);
    }

    /**
     * Every account — platform and tenant — that signs in with this address.
     * Case-insensitive so the address the person typed on the sign-in screen
     * and the one stored on their record always meet.
     *
     * @return list<SuperAdmin|User>
     */
    public static function accountsFor(string $email): array
    {
        $admins = SuperAdmin::whereRaw('LOWER(email) = ?', [$email])->where('is_active', true)->get();

        $users = User::withoutGlobalScopes()
            ->whereRaw('LOWER(email) = ?', [$email])
            ->where('is_active', true)
            ->get();

        return $admins->concat($users)->all();
    }
}