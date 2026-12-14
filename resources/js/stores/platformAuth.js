import { defineStore } from 'pinia';
import { platformApi } from '@/lib/http';
import { getToken, newSessionMarker, setToken as storeToken } from '@/lib/tokenStorage';
import { markRemembered, resetRememberedSession } from '@/lib/session';
import { toast } from 'vue-sonner';

const TOKEN_KEY = 'platform_session';

/**
 * Platform super-admin session (/api/platform).
 */
export const usePlatformAuthStore = defineStore('platformAuth', {
    state: () => ({
        token: getToken(TOKEN_KEY),
        admin: null,
        loading: false,
    }),

    getters: {
        isAuthenticated: (state) => !!state.token,
    },

    actions: {
        setToken(token) {
            this.token = token;
            storeToken(TOKEN_KEY, token);
        },

        async login({ email, password }) {
            this.loading = true;
            try {
                const { data } = await platformApi.post('/platform/login', { email, password });
                this.setToken(newSessionMarker());
                this.admin = data.admin;
                return data;
            } finally {
                this.loading = false;
            }
        },

        async fetchMe() {
            if (!this.token) return null;
            const { data } = await platformApi.get('/platform/me');
            this.admin = data.admin;
            return data;
        },

        async logout() {
            try {
                if (this.token) await platformApi.post('/platform/logout');
            } catch (_) {
                // ignore
            } finally {
                this.setToken(null);
                this.clearSession();
                // Signing out forgets the device too.
                markRemembered(false);
                toast.success('Logged out.', { id: 'logged-out' });
            }
        },

        /** Forget the signed-in admin — on sign-out here or in another tab. */
        clearSession() {
            this.token = null;
            this.admin = null;
            resetRememberedSession();
        },
    },
});
