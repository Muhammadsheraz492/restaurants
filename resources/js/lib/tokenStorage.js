/**
 * The access token itself is an httpOnly cookie the server sets at sign-in
 * (SEC-008): page JavaScript can never read it, so an injected script cannot
 * steal the session. What lives in localStorage is only a session MARKER — a
 * random id per sign-in, worthless to anyone who reads it — so every tab
 * still shares one session: a new tab opens signed in, signing out in one tab
 * signs out all of them, and only one account is signed in at a time (see
 * lib/authSync.js). "Remember me" is a separate httpOnly cookie, redeemed for
 * a fresh access cookie when the app opens signed out (see lib/session.js).
 */

// Where the old builds kept the real token. Removed on first load, so no
// readable token is left behind in the browser.
const LEGACY_TOKEN_KEYS = ['pos_token', 'platform_token'];
try {
    LEGACY_TOKEN_KEYS.forEach((key) => localStorage.removeItem(key));
} catch (_) {
}

export function getToken(key) {
    try {
        return localStorage.getItem(key) || null;
    } catch (_) {
        return null;
    }
}

export function setToken(key, token) {
    try {
        if (token) {
            localStorage.setItem(key, token);
        } else {
            localStorage.removeItem(key);
        }
    } catch (_) {
        // Storage can be unavailable (private mode, blocked site data); the
        // in-memory store still holds the marker for this page load.
    }
}

export function clearToken(key) {
    setToken(key, null);
}

export function newSessionMarker() {
    if (globalThis.crypto?.randomUUID) return globalThis.crypto.randomUUID();

    return `${Date.now()}-${Math.random().toString(36).slice(2)}`;
}
