/*
 * Keyboard behaviour for every dialog in the app (UI-001), and the dialog
 * role screen readers need to announce it (UI-004).
 *
 * Most screens draw their own dialogs — a full-screen layer, a dimmed
 * backdrop and a card — rather than one shared component, so this adds the
 * standard dialog behaviour to all of them from one place:
 *
 *  - focus moves into a dialog when it opens (its [autofocus] field, else
 *    its first field), and back to what was focused when it closes;
 *  - Tab and Shift+Tab stay inside the top dialog;
 *  - Esc closes the top dialog the way clicking its backdrop does. A dialog
 *    whose backdrop does not close it (a mandatory step) stays open.
 *
 * PosDialog already closes itself on Esc, so for it only the focus handling
 * applies. A dropdown that uses Esc to close itself marks the key handled
 * (preventDefault) and the dialog stays open.
 */

const FOCUSABLE = [
    'a[href]',
    'button:not([disabled])',
    'input:not([disabled]):not([type="hidden"])',
    'select:not([disabled])',
    'textarea:not([disabled])',
    '[tabindex]:not([tabindex="-1"])',
].join(',');

const FIELD = 'input:not([disabled]):not([type="hidden"]):not([type="checkbox"]):not([type="radio"]), select:not([disabled]), textarea:not([disabled])';

const isVisible = (el) => !!el && el.getClientRects().length > 0;

const hasDimClass = (el) => /(^|\s)bg-(black|slate-950)\//.test(el.className || '');

/** The backdrop a click closes the dialog through: a dimmed child layer, or the dimmed layer itself. */
function backdropOf(layer) {
    for (const child of layer.children) {
        if (
            child.classList.contains('pos-dialog-backdrop')
            || (child.classList.contains('inset-0') && hasDimClass(child))
        ) {
            return child;
        }
    }

    return hasDimClass(layer) ? layer : null;
}

/** Every open dialog layer: full screen, dimmed, with something to interact with. */
function openDialogs() {
    return [...document.querySelectorAll('.fixed.inset-0')].filter(
        (el) => isVisible(el) && backdropOf(el) && el.querySelector(FOCUSABLE),
    );
}

const zOf = (el) => Number.parseInt(getComputedStyle(el).zIndex, 10) || 0;

/** The dialog on top: highest stacking level, the later one on a tie. */
function topDialog() {
    const dialogs = openDialogs();
    let top = null;
    for (const el of dialogs) {
        if (!top || zOf(el) >= zOf(top)) top = el;
    }

    return top;
}

const focusablesIn = (el) => [...el.querySelectorAll(FOCUSABLE)].filter(isVisible);

function focusInto(dialog) {
    if (dialog.contains(document.activeElement)) return;
    const target = dialog.querySelector('[autofocus]')
        || [...dialog.querySelectorAll(FIELD)].find(isVisible)
        || focusablesIn(dialog)[0];
    target?.focus({ preventScroll: true });
}

let titleSeq = 0;
function announce(dialog) {
    const ROLE = '[role="dialog"],[role="alertdialog"]';
    if (dialog.matches(ROLE) || dialog.querySelector(ROLE)) return;

    dialog.setAttribute('role', 'dialog');
    dialog.setAttribute('aria-modal', 'true');

    const heading = dialog.querySelector('h1, h2, h3');
    if (heading && !dialog.hasAttribute('aria-labelledby') && !dialog.hasAttribute('aria-label')) {
        if (!heading.id) heading.id = `dialog-title-${++titleSeq}`;
        dialog.setAttribute('aria-labelledby', heading.id);
    }
}

export function installModalKeyboard() {
    // Which dialogs are open, and what had focus before each opened.
    let open = new Map();
    let scheduled = false;

    function sync() {
        scheduled = false;
        const now = new Set(openDialogs());

        for (const [dialog, opener] of open) {
            if (!now.has(dialog)) {
                open.delete(dialog);
                // Back to where the user was, if it is still on the page.
                if (opener && document.contains(opener) && !topDialog()) opener.focus({ preventScroll: true });
            }
        }

        for (const dialog of now) {
            if (!open.has(dialog)) {
                open.set(dialog, document.activeElement instanceof HTMLElement ? document.activeElement : null);
                announce(dialog);
                if (dialog === topDialog()) focusInto(dialog);
            }
        }
    }

    // Dialogs appear and disappear with Vue's rendering; look once per frame.
    new MutationObserver(() => {
        if (!scheduled) {
            scheduled = true;
            requestAnimationFrame(sync);
        }
    }).observe(document.body, { childList: true, subtree: true });

    // On window, so a field or dropdown inside the dialog has had its say first.
    window.addEventListener('keydown', (e) => {
        if (e.key !== 'Escape' && e.key !== 'Tab') return;
        const dialog = topDialog();
        if (!dialog) return;

        if (e.key === 'Tab') {
            const items = focusablesIn(dialog);
            if (!items.length) return;
            const first = items[0];
            const last = items[items.length - 1];
            const inside = dialog.contains(document.activeElement);
            if (!inside || (e.shiftKey && document.activeElement === first)) {
                e.preventDefault();
                (e.shiftKey ? last : first).focus();
            } else if (!e.shiftKey && document.activeElement === last) {
                e.preventDefault();
                first.focus();
            }

            return;
        }

        // Esc: PosDialog handles its own; a dropdown that took the key keeps it.
        if (e.defaultPrevented) return;
        const backdrop = backdropOf(dialog);
        if (!backdrop || backdrop.classList.contains('pos-dialog-backdrop')) return;
        e.preventDefault();
        backdrop.click();
    });
}
