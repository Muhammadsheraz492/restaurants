/**
 * Remembers the "N per page" a viewer picked for a list, per screen, so a
 * refresh (or coming back later) doesn't drop them back to the default.
 *
 * Stored in localStorage rather than the URL: it is a display preference,
 * not part of what the list is showing, and a screen with two tables needs
 * two independent values.
 */
const PREFIX = 'rm:per-page:';

export function loadPageSize(scope, fallback, allowed = null) {
    if (!scope) return fallback;
    try {
        const value = Number(localStorage.getItem(PREFIX + scope));
        if (!Number.isInteger(value) || value <= 0 || value > 500) return fallback;
        if (allowed && !allowed.includes(value)) return fallback;

        return value;
    } catch {
        return fallback;
    }
}

export function savePageSize(scope, value, fallback) {
    if (!scope) return;
    try {
        if (!value || value === fallback) localStorage.removeItem(PREFIX + scope);
        else localStorage.setItem(PREFIX + scope, String(value));
    } catch {
        // Private mode or storage full: the choice just won't survive a reload.
    }
}
