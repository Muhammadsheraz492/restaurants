import { askConfirm } from '@/lib/confirm';
import axios from 'axios';
import { clearToken, getToken } from '@/lib/tokenStorage';
import { toast } from 'vue-sonner';

function showToast(payload, fallbackType = 'error') {
    const serverToast = payload?.toast;
    const message = serverToast?.message || payload?.message;
    if (!message || typeof message !== 'string') return;

    // The same message fired by several requests at once (a burst of
    // failures, a screen refreshing itself) shows as one toast, not a stack.
    const type = serverToast?.type || fallbackType;
    const options = { id: `${type}:${message}` };
    if (type === 'success') toast.success(message, options);
    else if (type === 'warning') toast.warning(message, options);
    else if (type === 'info') toast.info(message, options);
    else toast.error(message, options);
}

function firstValidationMessage(payload) {
    const errors = payload?.errors;
    if (!errors || typeof errors !== 'object') return null;

    for (const value of Object.values(errors)) {
        if (Array.isArray(value) && value[0]) return value[0];
        if (typeof value === 'string' && value) return value;
    }

    return null;
}

function newIdempotencyKey() {
    if (globalThis.crypto?.randomUUID) return globalThis.crypto.randomUUID();

    return String(Date.now()) + '-' + Math.random().toString(36).slice(2);
}

/**
 * Builds an axios instance for one auth area (tenant or platform). Each area
 * signs in with its own httpOnly access cookie; localStorage holds only a
 * session marker, shared by every tab.
 *
 * - Request interceptor notes which sign-in the request was sent under.
 * - Response interceptor handles a 401: if the device was "remembered", the
 *   cookie is redeemed for a fresh token and the request is retried once;
 *   otherwise the token is cleared and the SPA bounces to login. A 401 never
 *   toasts: being signed out is shown by landing on the login screen.
 */
export function createHttp({ tokenKey, loginPath, onUnauthorized, onBlocked }) {
    const instance = axios.create({
        baseURL: '/api',
        headers: {
            Accept: 'application/json',
            'X-Requested-With': 'XMLHttpRequest',
        },
    });

    instance.interceptors.request.use((config) => {
        // No Authorization header: the browser sends the httpOnly access
        // cookie by itself (SEC-008), and X-Requested-With (set above) is what
        // lets the server accept it. The marker only tells requests apart
        // across a sign-in, for the 401 handling below.
        config._token = getToken(tokenKey);

        const method = String(config.method || 'get').toLowerCase();
        if (
            ['post', 'put', 'patch', 'delete'].includes(method)
            && !config.headers['Idempotency-Key']
            && !config.headers['idempotency-key']
        ) {
            config.headers['Idempotency-Key'] = newIdempotencyKey();
        }

        if (config.toast === false) {
            config.headers['X-Toast'] = '0';
        } else if (['post', 'put', 'patch', 'delete'].includes(method)) {
            config.headers['X-Toast'] = '1';
        }

        return config;
    });

    instance.interceptors.response.use(
        (response) => {
            const headerMessage = response.headers?.['x-toast-message'];
            if (response.data?.toast) {
                showToast(response.data, 'success');
            } else if (headerMessage) {
                showToast({ toast: { type: response.headers?.['x-toast-type'] || 'success', message: headerMessage } }, 'success');
            }
            return response;
        },
        async (error) => {
            const { config, response } = error;

            if (response?.status === 401) {
                // Handled below, without a toast — signing in again is the message.
            } else if (response?.data?.confirm) {
            } else if (response?.data && config?.toast !== false) {
                showToast(
                    {
                        ...response.data,
                        message: firstValidationMessage(response.data) || response.data.message,
                    },
                    'error',
                );
            } else if (!response && error?.message) {
                toast.error(error.message, { id: `error:${error.message}` });
            }

            if (response?.status === 403 && response.data?.error === 'tenant_blocked' && typeof onBlocked === 'function') {
                onBlocked(response.data);
                return Promise.reject(error);
            }

            if (response?.status !== 401 || config?.skipAuthRedirect) {
                return Promise.reject(error);
            }

            // Another tab has since signed in with a new token (or this tab
            // already refreshed it): the refusal was for the old one, so
            // replay with the current token instead of signing anyone out.
            const current = getToken(tokenKey);
            if (current && current !== config._token && !config._retried) {
                config._retried = true;
                return instance(config);
            }

            // Already signed out — sent without a token, or the token was
            // dropped while this request was in flight (a sign-out here or in
            // another tab). Whoever signed out is already showing the login
            // screen; nothing is left to refresh or clear.
            if (!current) {
                return Promise.reject(error);
            }

            // An expired access token on a remembered device: get a new one
            // from the cookie and replay the request, once. Imported lazily —
            // session.js needs the stores, which need this module.
            if (!config._retried) {
                const { restoreRememberedSession } = await import('@/lib/session');
                if (await restoreRememberedSession({ force: true })) {
                    config._retried = true;
                    return instance(config);
                }
            }

            // Only drop the token this request was refused with — never one
            // another tab has written in the meantime.
            if (getToken(tokenKey) === config._token) {
                clearToken(tokenKey);
            }

            if (typeof onUnauthorized === 'function') {
                onUnauthorized();
            } else if (window.location.pathname !== loginPath) {
                window.location.assign(loginPath);
            }

            return Promise.reject(error);
        }
    );

    return instance;
}

// Tenant API client (/api/v1/*)
export const api = createHttp({
    tokenKey: 'pos_session',
    loginPath: '/login',
    onBlocked: async () => {
        // Imported lazily — the store imports this module.
        const { useAuthStore } = await import('@/stores/auth');
        const auth = useAuthStore();
        try {
            await auth.fetchMe();
        } catch (_) {
            // The session itself failed; the 401 path handles that.
        }
        if (auth.isBlocked) {
            const { default: router } = await import('@/router');
            if (router.currentRoute.value.name !== 'account-blocked') router.replace({ name: 'account-blocked' });
        }
    },
});

export async function postCashPayout(url, payload = {}, config = {}) {
    let body = { ...payload };
    const key = config.headers?.['Idempotency-Key'];

    for (let attempt = 0; ; attempt++) {
        const headers = key && attempt ? { ...config.headers, 'Idempotency-Key': `${key}:confirmed-${attempt}` } : config.headers;
    try {
        return await api.post(url, body, { ...config, headers });
    } catch (e) {
        const data = e.response?.data;
        if (!data?.confirm || body[data.confirm] || attempt > 3) throw e;
        const goAhead = await askConfirm({ title: 'Go ahead anyway?', message: data.message, confirmLabel: 'Go ahead', tone: 'warning' });
        if (!goAhead) throw e;
            // One answer can cover more than one question (an overpayment that
            // also overdraws cash): the server lists the others it settles.
            body = { ...body, [data.confirm]: true, ...Object.fromEntries((data.also_confirm || []).map((k) => [k, true])) };
        }
    }
}

// Platform API client (/api/platform/*) — shares the unified /login screen.
export const platformApi = createHttp({
    tokenKey: 'platform_session',
    loginPath: '/login',
});
