/**
 * Repainting the whole app in the restaurant's own colours.
 *
 * Every colour in the stylesheet is a CSS variable holding a bare HSL triple
 * (see resources/css/app.css), which Tailwind wraps as
 * `hsl(var(--primary) / <alpha-value>)`. So setting those variables on the root
 * element re-tints every button, badge, tab, focus ring and sidebar row at once
 * — no rebuild, no per-component overrides, and opacity modifiers like
 * `bg-primary/10` keep working because they are computed from the same triple.
 *
 * Colours are stored as #RRGGBB (what a colour picker speaks) and converted
 * here, rather than storing HSL, so the picker and the database agree.
 */

/** #RRGGBB → [hue 0-360, saturation %, lightness %]. */
export function hexToHsl(hex) {
    const m = /^#?([0-9a-f]{6})$/i.exec(String(hex || '').trim());
    if (!m) return null;

    const int = parseInt(m[1], 16);
    const r = ((int >> 16) & 255) / 255;
    const g = ((int >> 8) & 255) / 255;
    const b = (int & 255) / 255;

    const max = Math.max(r, g, b);
    const min = Math.min(r, g, b);
    const l = (max + min) / 2;
    let h = 0;
    let s = 0;

    if (max !== min) {
        const d = max - min;
        s = l > 0.5 ? d / (2 - max - min) : d / (max + min);
        if (max === r) h = ((g - b) / d + (g < b ? 6 : 0)) / 6;
        else if (max === g) h = ((b - r) / d + 2) / 6;
        else h = ((r - g) / d + 4) / 6;
    }

    return [h * 360, s * 100, l * 100];
}

const round = (n, dp = 1) => Number(n.toFixed(dp));
const triple = ([h, s, l]) => `${round(h)} ${round(s)}% ${round(l)}%`;

/** Nudge a colour's lightness, clamped, for the hover and tint variants. */
const lighten = ([h, s, l], by) => [h, s, Math.min(100, Math.max(0, l + by))];

/**
 * Text that stays readable on top of the given colour. A restaurant picking a
 * pale yellow brand colour must not end up with white-on-white buttons, so the
 * foreground flips to near-black once the background is light enough.
 */
const readableOn = ([, , l]) => (l > 62 ? '222 47% 11%' : '0 0% 100%');

/**
 * Apply a palette. Both colours are optional — passing only one leaves the
 * other as it is, which is what the live preview on the settings screen needs.
 */
export function applyTheme({ primary_color: primary, accent_color: accent } = {}) {
    const root = document.documentElement;

    const p = hexToHsl(primary);
    if (p) {
        root.style.setProperty('--primary', triple(p));
        root.style.setProperty('--primary-foreground', readableOn(p));
        // The focus ring is the primary colour by design; keeping them in step
        // is what makes a custom theme look deliberate rather than half-applied.
        root.style.setProperty('--ring', triple(p));
        root.style.setProperty('--sidebar-primary', triple(p));
        root.style.setProperty('--sidebar-primary-foreground', readableOn(p));
        // The sidebar's active row is a very pale wash of the brand colour, and
        // its text a darker version of the same hue.
        root.style.setProperty('--sidebar-accent', triple([p[0], Math.min(60, p[1]), 96]));
        root.style.setProperty('--sidebar-accent-foreground', triple(lighten(p, -10)));
        // Dark mode uses the same brand hue at a lower lightness instead of
        // falling back to a fixed purple hover colour.
        root.style.setProperty('--sidebar-accent-dark', triple([p[0], Math.max(30, Math.min(75, p[1])), 22]));
        root.style.setProperty('--sidebar-accent-foreground-dark', triple([p[0], Math.max(30, Math.min(75, p[1])), 84]));
    }

    const a = hexToHsl(accent);
    if (a) {
        root.style.setProperty('--brand', triple(a));
        root.style.setProperty('--brand-foreground', readableOn(a));
    }
}

/** Drop every override so the stylesheet's shipped palette shows through. */
export function clearTheme() {
    const root = document.documentElement;
    [
        '--primary', '--primary-foreground', '--ring',
        '--sidebar-primary', '--sidebar-primary-foreground',
        '--sidebar-accent', '--sidebar-accent-foreground',
        '--sidebar-accent-dark', '--sidebar-accent-foreground-dark',
        '--brand', '--brand-foreground',
    ].forEach((v) => root.style.removeProperty(v));
}
