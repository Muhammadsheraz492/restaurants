/**
 * Calendar dates the way the restaurant counts them: in its own timezone.
 *
 * `new Date().toISOString()` is UTC, so shortly after midnight in Pakistan it
 * still says yesterday — forms defaulted to the wrong day, and reports and
 * date pickers capped at "today" hid everything rung up after midnight. Every
 * screen asks here instead.
 *
 * The timezone is not fixed here: the server sends it with the session (set
 * once per server with APP_BUSINESS_TIMEZONE) and the auth store hands it to
 * setAppTimezone(). Until then the browser's own zone is used.
 */
let timeZone = Intl.DateTimeFormat().resolvedOptions().timeZone;
let parts = null;

/** Called with the restaurant's timezone when the session loads. */
export function setAppTimezone(zone) {
    if (!zone || zone === timeZone) return;
    try {
        // Throws on a name the browser does not know; keep the old zone then.
        new Intl.DateTimeFormat('en-US', { timeZone: zone });
        timeZone = zone;
        parts = null;
    } catch (_) {
        // ignore an unknown zone
    }
}

function formatter() {
    parts ??= new Intl.DateTimeFormat('en-US', {
        timeZone,
        year: 'numeric',
        month: '2-digit',
        day: '2-digit',
    });

    return parts;
}

/** A moment as its YYYY-MM-DD date in the restaurant's timezone. */
export function localDate(at = new Date()) {
    const p = Object.fromEntries(formatter().formatToParts(at).map(({ type, value }) => [type, value]));

    return `${p.year}-${p.month}-${p.day}`;
}

/** Today's date for the restaurant, YYYY-MM-DD. */
export function localToday() {
    return localDate();
}

/** The first of the current month. */
export function localMonthStart() {
    return `${localToday().slice(0, 7)}-01`;
}

/** The last day of the current month. */
export function localMonthEnd() {
    const [year, month] = localToday().split('-').map(Number);
    const lastDay = new Date(Date.UTC(year, month, 0)).getUTCDate();

    return `${localToday().slice(0, 7)}-${String(lastDay).padStart(2, '0')}`;
}
