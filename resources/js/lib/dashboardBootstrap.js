import { api } from '@/lib/http';

// The dashboard request can start as soon as the route guard has validated the
// session. Keeping it here lets the route component consume the same request
// instead of waiting for the component bundle to mount before asking the API.
let pending = null;
let cached = null;

export function preloadDashboard() {
    if (cached) return Promise.resolve(cached);
    if (pending) return pending;

    pending = api.get('/v1/dashboard')
        .then((response) => {
            cached = response;

            return response;
        })
        .catch((error) => {
            pending = null;
            throw error;
        });

    return pending;
}

export async function loadDashboard() {
    const response = cached || await preloadDashboard();

    cached = null;
    pending = null;

    return response;
}
