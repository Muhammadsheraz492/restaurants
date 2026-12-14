import { api } from '@/lib/http';
import { newSessionMarker } from '@/lib/tokenStorage';
import { useAuthStore } from '@/stores/auth';
import { usePlatformAuthStore } from '@/stores/platformAuth';

// Set when a sign-in asked to be remembered. The remember-me cookie is
// httpOnly, so without this the page cannot tell whether there is one to
// redeem, and every signed-out visit asked (and got a 401).
const REMEMBERED_KEY = 'remembered_sign_in';

export function markRemembered(remembered) {
    try {
        if (remembered) localStorage.setItem(REMEMBERED_KEY, '1');
        else localStorage.removeItem(REMEMBERED_KEY);
    } catch (_) {
        // Storage blocked: the probe simply does not run.
    }
}

function isRemembered() {
    try {
        return localStorage.getItem(REMEMBERED_KEY) === '1';
    } catch (_) {
        return false;
    }
}

// The one in-flight or settled restore attempt for this page load.
let attempt = null;
let pending = false;

/**
 * Put a sign-in payload (from /login or /login/remember) into the right
 * store and say which area it belongs to: 'super_admin' or 'user'.
 *
 * The browser holds one account at a time: signing in to one area signs
 * the other out, and every open tab follows (lib/authSync.js).
 */
export function applySignIn(data) {
    const auth = useAuthStore();
    const platformAuth = usePlatformAuthStore();

    if (data.type === 'super_admin') {
        if (auth.token) {
            auth.setToken(null);
            auth.clearSession();
        }
        platformAuth.setToken(newSessionMarker());
        platformAuth.admin = data.admin;
        return 'super_admin';
    }

    if (platformAuth.token) {
        platformAuth.setToken(null);
        platformAuth.clearSession();
    }
    auth.setToken(newSessionMarker());
    auth.user = data.user;
    auth.tenant = data.tenant;
    auth.paint();
    return 'user';
}

/**
 * Try to sign in from the "remember me" cookie. Resolves to the area
 * ('super_admin' | 'user') on success, or null when there is no usable
 * cookie.
 *
 * The result is remembered for the page load — the cookie either works or
 * it does not, and asking on every navigation would only add round trips.
 * Pass `force` when the token has actually expired and a new one is needed;
 * several requests failing at once still share the one attempt in flight.
 */
export function restoreRememberedSession({ force = false } = {}) {
    if (!isRemembered()) return Promise.resolve(null);

    if (!attempt || (force && !pending)) {
        pending = true;
        attempt = api
            .post('/login/remember', null, { skipAuthRedirect: true, toast: false })
            .then(({ data }) => applySignIn(data))
            .catch((error) => {
                // The cookie is gone or expired: stop asking. A busy server
                // (429), a server error or no connection says nothing about the
                // cookie, so the device stays remembered and the next page
                // load tries again.
                const status = error?.response?.status;
                if (status === 401 || status === 419 || status === 422) {
                    markRemembered(false);
                } else {
                    attempt = null;
                }

                return null;
            })
            .finally(() => {
                pending = false;
            });
    }
    return attempt;
}

/** Let the next restore try again — after a sign-in set a new cookie, or a sign-out. */
export function resetRememberedSession() {
    attempt = null;
}
