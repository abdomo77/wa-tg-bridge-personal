import Echo from 'laravel-echo';
import Pusher from 'pusher-js';

let echo: Echo<'reverb'> | null = null;

/** Laravel Reverb connection (private, tenant-scoped channel users.{id}). Optional: the UI also polls. */
export function realtime(): Echo<'reverb'> | null {
    const key = import.meta.env.VITE_REVERB_APP_KEY;
    if (!key) return null;
    if (!echo) {
        (window as unknown as { Pusher: typeof Pusher }).Pusher = Pusher;
        echo = new Echo({
            broadcaster: 'reverb',
            key,
            wsHost: import.meta.env.VITE_REVERB_HOST ?? location.hostname,
            wsPort: Number(import.meta.env.VITE_REVERB_PORT ?? 80),
            wssPort: Number(import.meta.env.VITE_REVERB_PORT ?? 443),
            forceTLS: (import.meta.env.VITE_REVERB_SCHEME ?? 'https') === 'https',
            enabledTransports: ['ws', 'wss'],
            authEndpoint: '/broadcasting/auth',
        });
    }
    return echo;
}

export function onUserEvents(userId: number, handlers: { message?: (e: any) => void; connection?: (e: any) => void }): () => void {
    const e = realtime();
    if (!e) return () => undefined;
    const ch = e.private(`users.${userId}`);
    if (handlers.message) ch.listen('.message.updated', handlers.message);
    if (handlers.connection) ch.listen('.connection.updated', handlers.connection);
    return () => e.leave(`users.${userId}`);
}
