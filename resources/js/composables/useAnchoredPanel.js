import { nextTick, onUnmounted, ref } from 'vue';

const GAP = 4; // between the trigger and its panel
const MARGIN = 8; // keep the panel off the viewport edge

/**
 * A dropdown panel that lives on <body> and is pinned to its trigger.
 *
 * A panel positioned inside the page cannot escape the box it is drawn in. In
 * a table it is clipped by the scroll box `.table-card` wraps around it, and
 * painted under the sticky head and foot, which carry a z-index of their own.
 * No z-index on the panel can win that: a bigger number only reorders things
 * within the same stacking context, and `overflow` clips regardless. So the
 * panel is teleported out and positioned from the trigger's rectangle instead,
 * following it while anything on the way up scrolls.
 *
 * The catch that sank the previous attempt: once teleported, the panel is no
 * longer a DOM descendant of the trigger, so a `root.contains(target)` guard
 * treats every click on the panel as a click outside and closes it before the
 * click lands. `contains()` here answers for the panel as well.
 *
 * @param {{ matchWidth?: boolean }} options  matchWidth false lets the panel
 *   size itself; the default makes it exactly as wide as its trigger.
 */
export function useAnchoredPanel(options = {}) {
    const matchWidth = options.matchWidth !== false;

    const anchor = ref(null);
    const panel = ref(null);
    const open = ref(false);
    const style = ref({ position: 'fixed', top: '0px', left: '0px' });

    async function place() {
        const trigger = anchor.value;
        if (!trigger || !open.value) return;

        const rect = trigger.getBoundingClientRect();

        // First pass pins it to the trigger so it can be measured; a panel
        // still at its default position would measure the wrong height.
        const base = {
            position: 'fixed',
            zIndex: 100,
            left: `${rect.left}px`,
            top: `${rect.bottom + GAP}px`,
            ...(matchWidth ? { width: `${rect.width}px` } : {}),
        };
        style.value = base;

        await nextTick();
        if (!panel.value || !open.value) return;

        const { offsetHeight: height, offsetWidth: width } = panel.value;
        const below = window.innerHeight - rect.bottom - GAP - MARGIN;
        const above = rect.top - GAP - MARGIN;
        // Flip up only when there is genuinely more room up there — a field
        // near the bottom of a dialog would otherwise drop its panel past the
        // edge, where it looks like nothing happened at all.
        const dropUp = height > below && above > below;

        style.value = {
            ...base,
            left: `${Math.max(MARGIN, Math.min(rect.left, window.innerWidth - width - MARGIN))}px`,
            ...(dropUp
                ? { top: `${Math.max(MARGIN, rect.top - GAP - height)}px`, maxHeight: `${above}px` }
                : { top: `${rect.bottom + GAP}px`, maxHeight: `${below}px` }),
        };
    }

    /** True for a click on the trigger or anywhere inside the panel. */
    function contains(target) {
        return Boolean(anchor.value?.contains(target) || panel.value?.contains(target));
    }

    // Capture phase: scrolling ANY ancestor moves the trigger, and a scroll on
    // an inner container does not bubble to the window.
    function reposition() {
        if (open.value) place();
    }

    function listen(on) {
        const fn = on ? window.addEventListener : window.removeEventListener;
        fn.call(window, 'scroll', reposition, true);
        fn.call(window, 'resize', reposition);
    }

    async function show() {
        open.value = true;
        listen(true);
        await place();
    }

    function hide() {
        open.value = false;
        listen(false);
    }

    function toggle() {
        return open.value ? hide() : show();
    }

    onUnmounted(() => listen(false));

    return { anchor, panel, open, style, show, hide, toggle, place, contains };
}
