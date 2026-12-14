<?php

namespace App\Support;

use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Crypt;
use Symfony\Component\HttpFoundation\Cookie;

/**
 * The SPA's access token, held in an httpOnly cookie instead of localStorage
 * (SEC-008). Page JavaScript can never read it, so a script injected into the
 * page cannot steal the session. The token is encrypted inside the cookie,
 * only sent to /api, never cross-site (SameSite=Strict), and secure whenever
 * the app is on https. AccessTokenFromCookie turns it back into the usual
 * Bearer header, so Sanctum and every guard work unchanged.
 *
 * Tenant users and super admins have separate cookies; the browser holds one
 * account at a time, so signing in to one area clears the other.
 */
class AccessCookie
{
    public const USER = 'rms_access';

    public const SUPER_ADMIN = 'rms_platform_access';

    /** The cookie that carries a freshly minted token for the given area. */
    public function issue(string $name, string $plainToken, \DateTimeInterface $expiresAt, Request $request): Cookie
    {
        $minutes = max(1, (int) ceil((($expiresAt->getTimestamp()) - time()) / 60));

        return $this->cookie($name, Crypt::encryptString($plainToken), $minutes, $request);
    }

    /** An expired cookie that removes the given area's token from the browser. */
    public function forget(string $name, Request $request): Cookie
    {
        return $this->cookie($name, '', -1, $request);
    }

    /** The token the request's cookie carries, or null. */
    public function token(Request $request, string $name): ?string
    {
        $raw = $request->cookie($name);
        if (! is_string($raw) || $raw === '') {
            return null;
        }

        try {
            return Crypt::decryptString($raw);
        } catch (DecryptException) {
            return null;
        }
    }

    protected function cookie(string $name, string $value, int $minutes, Request $request): Cookie
    {
        return cookie($name, $value, $minutes, '/api', null, $request->isSecure(), true, false, 'strict');
    }
}
