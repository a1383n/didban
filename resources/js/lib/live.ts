import Echo from 'laravel-echo';
import Pusher from 'pusher-js';
export function listen(
    socket: { key: string; port: number },
    refresh: () => void,
) {
    const echo = new Echo({
        broadcaster: 'reverb',
        Pusher,
        auth: {
            headers: {
                'X-XSRF-TOKEN': decodeURIComponent(
                    document.cookie
                        .split('; ')
                        .find((part) => part.startsWith('XSRF-TOKEN='))
                        ?.slice(11) ?? '',
                ),
            },
        },
        key: socket.key,
        wsHost: location.hostname,
        wsPort: socket.port,
        wssPort: socket.port,
        forceTLS: location.protocol === 'https:',
        enabledTransports: ['ws', 'wss'],
    });
    echo.private('fleet').listen('FleetUpdated', refresh);
    return () => echo.disconnect();
}
