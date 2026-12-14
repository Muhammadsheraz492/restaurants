/**
 * Paper colours for printed reports. Printed pages ignore dark mode, so these
 * are fixed hex values (the light theme), and only the brand colour comes from
 * the tenant's Appearance settings. The tints are mixed exactly the way
 * ReportPdfRenderer::blendColor() mixes them, so the browser print and the
 * server PDF render the same colours.
 */
export const DEFAULT_PRINT_PRIMARY = '#F2542D';

function rgb(hex) {
    const m = /^#?([0-9a-f]{6})$/i.exec(String(hex || '').trim());
    if (!m) return null;
    const int = parseInt(m[1], 16);
    return [(int >> 16) & 255, (int >> 8) & 255, int & 255];
}

const toHex = (channels) => `#${channels.map((value) => value.toString(16).padStart(2, '0')).join('').toUpperCase()}`;

/** Mix `hex` towards white by `amount` (0-1). */
export function blendWithWhite(hex, amount) {
    const channels = rgb(hex) || rgb(DEFAULT_PRINT_PRIMARY);
    return toHex(channels.map((value) => Math.round(value + (255 - value) * amount)));
}

/** Dark or white text, whichever reads on `hex`. */
export function contrastOn(hex) {
    const [r, g, b] = rgb(hex) || rgb(DEFAULT_PRINT_PRIMARY);
    return (r * 299 + g * 587 + b * 114) / 1000 > 160 ? '#111827' : '#FFFFFF';
}

/** CSS custom properties consumed by the components in components/print. */
export function printThemeVars(primaryColor) {
    const primary = rgb(primaryColor) ? String(primaryColor).toUpperCase() : DEFAULT_PRINT_PRIMARY;

    return {
        '--rp-primary': primary,
        '--rp-primary-foreground': contrastOn(primary),
        '--rp-primary-light': blendWithWhite(primary, 0.88),
        '--rp-primary-lighter': blendWithWhite(primary, 0.95),
    };
}
