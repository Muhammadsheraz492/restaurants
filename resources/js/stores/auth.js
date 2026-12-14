import { defineStore } from 'pinia';
import { applyTheme, clearTheme } from '@/lib/theme';
import { api } from '@/lib/http';
import { getToken, newSessionMarker, setToken as storeToken } from '@/lib/tokenStorage';
import { markRemembered, resetRememberedSession } from '@/lib/session';
import { setBrand } from '@/lib/pageMeta';
import { setAppTimezone } from '@/lib/dates';
import { toast } from 'vue-sonner';

const TOKEN_KEY = 'pos_session';

/**
 * Tenant user session (/api/v1). Holds the token, the current user with their
 * roles/permissions, and the tenant. The token is kept in localStorage and
 * shared by every tab (see lib/tokenStorage, lib/authSync); a remembered
 * device gets a new one from the remember-me cookie on the next visit
 * (lib/session.js).
 *
 * Permission names match App\Support\Permissions on the server exactly —
 * `{module}.{ability}`, e.g. `pos.register.create`. The sidebar, the router
 * guard and the screens themselves all ask this store the same question the
 * API's `perm:` middleware asks, so the UI never offers a button the request
 * behind it would refuse.
 */
export const useAuthStore = defineStore('auth', {
    state: () => ({
        token: getToken(TOKEN_KEY),
        user: null,
        tenant: null,
        loading: false,
    }),

    getters: {
        isAuthenticated: (state) => !!state.token,
        roles: (state) => state.user?.roles || [],
        permissions: (state) => state.user?.permissions || [],
        branches: (state) => state.user?.branches || [],
        currentBranch: (state) => {
            if (!state.user) return null;

            const currentId = Object.prototype.hasOwnProperty.call(state.user, 'current_branch_id')
                ? state.user.current_branch_id
                : state.user.branch_id ?? null;

            return (state.user.branches || []).find((branch) => branch.id === currentId) || null;
        },
        hasRole: (state) => (role) => (state.user?.roles || []).includes(role),

        /** A tenant admin passes everything, mirroring the server's Gate::before. */
        isAdmin: (state) => !!state.user?.is_admin || (state.user?.roles || []).includes('admin'),

        can: (state) => (permission) => {
            if (!permission) return true;
            if (state.user?.is_admin || (state.user?.roles || []).includes('admin')) return true;
            return (state.user?.permissions || []).includes(permission);
        },

        /**
         * True if the user holds ANY of the given permissions. Accepts an array
         * or a `a|b` string, matching the `perm:` middleware's own syntax.
         */
        canAny: (state) => (permissions) => {
            if (!permissions) return true;
            if (state.user?.is_admin || (state.user?.roles || []).includes('admin')) return true;

            const wanted = Array.isArray(permissions) ? permissions : String(permissions).split('|');
            const held = state.user?.permissions || [];

            return wanted.some((p) => held.includes(p.trim()));
        },

        /* ---- Subscription ------------------------------------------------ */

        /** The plan modules the tenant has. Core ones are always in. */
        modules: (state) => state.tenant?.modules || [],

        /** Whether a plan module (or null, meaning core) is available. */
        hasModule: (state) => (slug) => !slug || (state.tenant?.modules || []).includes(slug),

        /** Standing of the tenant: allowed, reason, days left. */
        access: (state) => state.tenant?.access || { allowed: true },

        /** Locked out — expired, suspended or cancelled. */
        isBlocked: (state) => state.tenant?.access ? !state.tenant.access.allowed : false,
    },

    actions: {
        setToken(token) {
            this.token = token;
            storeToken(TOKEN_KEY, token);
        },

        async login({ email, password }) {
            this.loading = true;
            try {
                const { data } = await api.post('/v1/login', { email, password });
                this.setToken(newSessionMarker());
                this.user = data.user;
                this.tenant = data.tenant;
                this.paint();
                return data;
            } finally {
                this.loading = false;
            }
        },

        async fetchMe() {
            if (!this.token) return null;
            const { data } = await api.get('/v1/me');
            this.user = data.user;
            this.tenant = data.tenant;
            this.paint();
            return data;
        },

        /**
         * Repaint the app in this tenant's colours. Called on login and on every
         * session restore, so a hard refresh never flashes the stock purple.
         */
        paint() {
            if (this.tenant?.branding) applyTheme(this.tenant.branding);
            // The tab reads "… · Demo Restaurant"; the icon stays the app's.
            setBrand(this.tenant?.branding?.business_name || this.tenant?.name);
            // Every "today" on the screens is the restaurant's own date.
            setAppTimezone(this.tenant?.timezone);
        },

        async logout() {
            try {
                if (this.token) await api.post('/v1/logout');
            } catch (_) {
                // ignore network/expired-token errors on logout
            } finally {
                this.setToken(null);
                this.clearSession();
                // Signing out forgets the device too.
                markRemembered(false);
                toast.success('Logged out.', { id: 'logged-out' });
            }
        },

        /**
         * Forget everything this tab knows about the signed-in user. Used on
         * sign-out here and when another tab signs out (lib/authSync.js).
         */
        clearSession() {
            this.token = null;
            this.user = null;
            this.tenant = null;
            resetRememberedSession();
            // Back to the shipped palette — the next person to sign in on
            // this machine may belong to a different restaurant.
            clearTheme();
            setBrand(null);
        },
    },
});
