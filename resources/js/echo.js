import Echo from 'laravel-echo';
import Pusher from 'pusher-js';
import { api } from '@/lib/http';

window.Pusher = Pusher;

export function ensureEcho() {
    if (window.Echo) return window.Echo;

window.Echo = new Echo({
    broadcaster: 'reverb',
    key: import.meta.env.VITE_REVERB_APP_KEY,
    wsHost: import.meta.env.VITE_REVERB_HOST,
    wsPort: import.meta.env.VITE_REVERB_PORT ?? 80,
    wssPort: import.meta.env.VITE_REVERB_PORT ?? 443,
    // Default to plain ws (http): this app is http-first locally, and a missing
    // VITE_REVERB_SCHEME must never silently force wss:// against a ws server.
    forceTLS: (import.meta.env.VITE_REVERB_SCHEME ?? 'http') === 'https',
    enabledTransports: ['ws', 'wss'],
    // The SPA authenticates over a Bearer token, not session cookies, so private
    // channels are authorized through our own token-guarded endpoint rather than
    // the default cookie-based /broadcasting/auth route.
    authorizer: (channel) => ({
        authorize: (socketId, callback) => {
            api.post('/v1/broadcasting/auth', {
                socket_id: socketId,
                channel_name: channel.name,
            })
                .then((response) => callback(null, response.data))
                .catch((error) => callback(true, error));
        },
    }),
});

    return window.Echo;
}
