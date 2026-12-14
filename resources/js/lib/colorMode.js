import { computed, ref } from 'vue';

const STORAGE_KEY = 'restaurant-pos-color-mode';
const VALID_MODES = new Set(['light', 'dark', 'system']);

const mode = ref('system');
let initialized = false;

function readStoredMode() {
    if (typeof window === 'undefined') return 'system';

    try {
        const stored = window.localStorage.getItem(STORAGE_KEY);
        return VALID_MODES.has(stored) ? stored : 'system';
    } catch (_) {
        return 'system';
    }
}

function systemPrefersDark() {
    return typeof window !== 'undefined'
        && typeof window.matchMedia === 'function'
        && window.matchMedia('(prefers-color-scheme: dark)').matches;
}

function paint(modeValue) {
    if (typeof document === 'undefined') return;

    const dark = modeValue === 'dark' || (modeValue === 'system' && systemPrefersDark());
    document.documentElement.classList.toggle('dark', dark);
    document.documentElement.style.colorScheme = dark ? 'dark' : 'light';
}

export function setColorMode(value) {
    const next = VALID_MODES.has(value) ? value : 'system';
    mode.value = next;
    paint(next);

    if (typeof window !== 'undefined') {
        try {
            window.localStorage.setItem(STORAGE_KEY, next);
        } catch (_) {
            // Private browsing or a blocked storage API should not break the UI.
        }
    }
}

export function toggleColorMode() {
    setColorMode(mode.value === 'dark' ? 'light' : 'dark');
}

export function initializeColorMode() {
    if (initialized || typeof window === 'undefined') return;

    initialized = true;
    setColorMode(readStoredMode());

    window.addEventListener('storage', (event) => {
        if (event.key !== STORAGE_KEY) return;
        setColorMode(VALID_MODES.has(event.newValue) ? event.newValue : 'system');
    });

    const media = window.matchMedia?.('(prefers-color-scheme: dark)');
    media?.addEventListener?.('change', () => {
        if (mode.value === 'system') paint('system');
    });
}

export function useColorMode() {
    return {
        mode,
        isDark: computed(() => mode.value === 'dark'),
        setColorMode,
        toggleColorMode,
    };
}
