import { toast } from 'vue-sonner';
import { getToken } from '@/lib/tokenStorage';
import { useAuthStore } from '@/stores/auth';
import { usePlatformAuthStore } from '@/stores/platformAuth';

/**
 * Keeps every open tab on the one session the browser holds. The session
 * markers (not the tokens, which are httpOnly cookies) live in localStorage,
 * and a `storage` event reaches every other tab when one of them signs in
 * or out:
 *
 * - signed out elsewhere → this tab drops its session and shows the login
 *   screen (one "Logged out." toast, never one per failed request);
 * - signed in elsewhere → a tab on the login screen opens the app; a tab
 *   signed in as someone else reloads as the new account, so two accounts
 *   are never open side by side;
 * - the same account's token refreshed → picked up silently.
 */
const AREAS = {
    pos_session: {
        store: useAuthStore,
        other: 'platform_session',
        meta: 'requiresAuth',
        home: 'dashboard',
        account: (store) => store.user?.id,
    },
    platform_session: {
        store: usePlatformAuthStore,
        other: 'pos_session',
        meta: 'requiresPlatformAuth',
        home: 'platform.dashboard',
        account: (store) => store.admin?.id,
    },
};

export function startAuthSync(router) {
    window.addEventListener('storage', async (event) => {
        const area = AREAS[event.key];
        if (!area || event.storageArea !== localStorage) return;

        const store = area.store();
        const token = event.newValue || null;
        if (store.token === token) return;

        const route = router.currentRoute.value;
        const inArea = route.matched.some((r) => r.meta[area.meta]);

        if (!token) {
            store.clearSession();

            // Signed in to the other area in the same move — its own event
            // takes this tab there.
            if (getToken(area.other)) return;

            if (inArea) {
                toast.success('Logged out.', { id: 'logged-out' });
                router.replace({ name: 'login' });
            }
            return;
        }

        const before = area.account(store);
        store.token = token;

        if (!before) {
            // Was on the login screen (or the other area): the guard loads
            // the account on the way in.
            if (inArea) store.fetchMe().catch(() => {});
            else router.replace(route.query.redirect || { name: area.home });
            return;
        }

        // Same area, new token: either this account's token was refreshed, or
        // another account signed in. Only the latter needs a fresh start.
        try {
            await store.fetchMe();
        } catch (_) {
            return; // the 401 handling in lib/http takes it from here
        }
        if (area.account(store) !== before) {
            window.location.assign(router.resolve({ name: area.home }).href);
        }
    });
}
