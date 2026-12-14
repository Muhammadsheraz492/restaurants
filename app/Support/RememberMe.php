<?php

namespace App\Support;

use App\Models\SuperAdmin;
use App\Models\User;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\Cookie;

/**
 * "Remember me" for the token-based SPA, done the way Laravel's session
 * guard does it: the long-lived secret is the account's `remember_token`
 * column, and the browser only ever holds it inside an encrypted, httpOnly
 * cookie. Nothing long-lived sits in localStorage where a script could read
 * it, and signing out wipes the column — so every device that was
 * "remembered" forgets at once.
 *
 * The cookie names the account (`user` or `super_admin` + id) and carries the
 * token; redeeming it hands back a fresh short-lived access token.
 */
class RememberMe
{
    public const COOKIE = 'rms_remember';

    /** How long a remembered device stays signed in without logging in again. */
    public const DAYS = 30;

    /**
     * Mint a new remember token for the account and return the cookie that
     * carries it. A fresh token each time means a stolen cookie stops
     * working as soon as the real person signs in again.
     */
    public function issue(Authenticatable $account, Request $request): Cookie
    {
        $token = Str::random(60);

        $account->setRememberToken($token);
        $account->save();

        $payload = Crypt::encryptString(json_encode([
            't' => $account instanceof SuperAdmin ? 'super_admin' : 'user',
            'id' => $account->getAuthIdentifier(),
            'k' => $token,
        ]));

        return $this->cookie($payload, self::DAYS * 24 * 60, $request);
    }

    /**
     * The account the request's cookie vouches for, or null if there is no
     * cookie, it does not decrypt, or the token no longer matches the column
     * (signed out elsewhere, or the token was rotated).
     */
    public function redeem(Request $request): SuperAdmin|User|null
    {
        $raw = $request->cookie(self::COOKIE);
        if (! is_string($raw) || $raw === '') {
            return null;
        }

        try {
            $data = json_decode(Crypt::decryptString($raw), true);
        } catch (DecryptException) {
            return null;
        }

        if (! is_array($data) || empty($data['id']) || empty($data['k'])) {
            return null;
        }

        $account = match ($data['t'] ?? null) {
            'super_admin' => SuperAdmin::find($data['id']),
            'user' => User::withoutGlobalScopes()->find($data['id']),
            default => null,
        };

        $stored = $account?->getRememberToken();

        if (! $account || ! is_string($stored) || $stored === '' || ! hash_equals($stored, (string) $data['k'])) {
            return null;
        }

        return $account;
    }

    /**
     * Sign the device out for good: blank the column and expire the cookie.
     */
    public function forget(?Authenticatable $account, Request $request): Cookie
    {
        if ($account && $account->getRememberToken()) {
            $account->setRememberToken(null);
            $account->save();
        }

        return $this->cookie('', -1, $request);
    }

    protected function cookie(string $value, int $minutes, Request $request): Cookie
    {
        // httpOnly keeps it out of reach of scripts; SameSite=Lax keeps other
        // sites from sending it; secure whenever the app itself is on https.
        return cookie(self::COOKIE, $value, $minutes, '/', null, $request->isSecure(), true, false, 'lax');
    }
}
