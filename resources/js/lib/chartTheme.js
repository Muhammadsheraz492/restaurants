import { onMounted, onUnmounted, ref } from 'vue';

/**
 * Chart colours that follow the appearance settings.
 *
 * The stylesheet keeps every colour as a bare HSL triple in a CSS variable
 * (see resources/css/app.css and lib/theme.js), and a tenant's own palette is
 * written onto <html> at sign-in. Charts cannot use those variables directly —
 * a canvas needs real colour strings — so this reads the triples back off the
 * root element and hands out `hsl()` strings. A chart drawn from here is the
 * same purple, green or orange as the buttons around it, and repaints itself
 * when the theme changes, with nothing for the user to pick.
 */

/** `--primary` → "hsl(246 57% 56%)", or with an alpha. */
export function themeColor(name, alpha = 1) {
    const triple = getComputedStyle(document.documentElement).getPropertyValue(`--${name}`).trim();
    if (!triple) return alpha < 1 ? `rgba(100, 100, 100, ${alpha})` : '#666';

    return alpha < 1 ? `hsl(${triple} / ${alpha})` : `hsl(${triple})`;
}

/** The set a chart usually wants, read fresh each call. */
export function chartPalette() {
    return {
        primary: themeColor('primary'),
        primarySoft: themeColor('primary', 0.15),
        brand: themeColor('brand'),
        foreground: themeColor('foreground'),
        muted: themeColor('muted-foreground'),
        grid: themeColor('border', 0.6),
        card: themeColor('card'),
        success: '#10b981',
        warning: '#f59e0b',
        danger: themeColor('destructive'),
        info: '#0ea5e9',
    };
}

/** Distinct series colours: the theme's two colours first, then fixed ones. */
export function seriesColors() {
    const p = chartPalette();

    return [p.primary, p.brand, p.info, p.success, p.warning, p.danger, '#8b5cf6', '#64748b'];
}

/**
 * A counter that ticks whenever the theme is repainted (lib/theme.js writes
 * inline styles onto <html>), so a chart can watch it and redraw.
 */
export function useThemeVersion() {
    const version = ref(0);
    let observer = null;

    onMounted(() => {
        observer = new MutationObserver(() => {
            version.value++;
        });
        observer.observe(document.documentElement, { attributes: true, attributeFilter: ['style', 'class'] });
    });

    onUnmounted(() => observer?.disconnect());

    return version;
}
