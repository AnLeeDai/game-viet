import { router } from '@inertiajs/react';
import { useEffect, useRef, useState } from 'react';

export function useRoomPresence(
    endpoint: string | undefined,
    presence: string | null | undefined,
    csrfToken: string,
    lobby: string,
) {
    const leaving = useRef(false);
    const [exiting, setExiting] = useState(false);
    useEffect(() => {
        if (!endpoint || !presence) return;
        leaving.current = false;
        const pathname = window.location.pathname;
        const depart = () => {
            if (leaving.current) return;
            const data = new FormData();
            data.set('_token', csrfToken);
            data.set('presence', presence);
            data.set('defer', '1');
            navigator.sendBeacon(endpoint, data);
        };
        window.addEventListener('pagehide', depart);
        return () => {
            window.removeEventListener('pagehide', depart);
            // Inertia updates the URL before the old page unmounts. The navigate
            // event comes too late, and effects may restart on the same board.
            if (window.location.pathname !== pathname) depart();
        };
    }, [endpoint, presence, csrfToken]);

    async function leave() {
        if (leaving.current) return;
        leaving.current = true;
        setExiting(true);
        try {
            if (endpoint && presence) {
                await fetch(endpoint, {
                    method: 'POST',
                    headers: {
                        Accept: 'application/json',
                        'Content-Type': 'application/json',
                        'X-CSRF-TOKEN': csrfToken,
                    },
                    body: JSON.stringify({ presence }),
                    keepalive: true,
                    signal: AbortSignal.timeout(2500),
                });
            }
        } catch {
            // Presence expires on the server if a departure cannot be sent.
        } finally {
            router.visit(lobby, {
                replace: true,
                onFinish: () => {
                    leaving.current = false;
                    setExiting(false);
                },
            });
        }
    }

    return { leave, exiting };
}
