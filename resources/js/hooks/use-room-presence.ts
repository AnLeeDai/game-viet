import { router } from '@inertiajs/react';
import { useEffect, useRef, useState } from 'react';

import { index as gamesIndex } from '@/routes/games';
import { exitSolo, heartbeat } from '@/routes/vietcoin';

export function useSoloExit(
    matchId: string | undefined,
    csrfToken: string,
    playing: boolean,
) {
    useEffect(() => {
        if (!playing || !matchId) return;
        let pending: AbortController | undefined;
        const renew = async () => {
            if (document.hidden || !navigator.onLine || pending) return;
            const controller = new AbortController();
            pending = controller;
            const timeout = window.setTimeout(() => controller.abort(), 8000);
            try {
                const response = await fetch(heartbeat.url(), {
                    method: 'POST',
                    headers: {
                        Accept: 'application/json',
                        'Content-Type': 'application/json',
                        'X-CSRF-TOKEN': csrfToken,
                    },
                    body: JSON.stringify({ id: matchId }),
                    signal: controller.signal,
                });
                if (controller.signal.aborted) return;
                // Visiting the game URL here could close a newer hand in a different tab.
                if (response.status === 409)
                    router.visit(gamesIndex.url(), { replace: true });
                else if ([401, 403, 419].includes(response.status))
                    window.location.assign(gamesIndex.url());
            } catch {
                // The next pulse can still renew a live game during the grace period.
            } finally {
                window.clearTimeout(timeout);
                pending = undefined;
            }
        };
        const timer = window.setInterval(renew, 20000);
        document.addEventListener('visibilitychange', renew);
        window.addEventListener('online', renew);
        return () => {
            window.clearInterval(timer);
            document.removeEventListener('visibilitychange', renew);
            window.removeEventListener('online', renew);
            pending?.abort();
        };
    }, [matchId, csrfToken, playing]);
    const sent = useRef<string | undefined>(undefined);
    useEffect(() => {
        if (!matchId) return;
        const path = window.location.pathname;
        const depart = () => {
            if (sent.current === matchId) return;
            const data = new FormData();
            data.set('_token', csrfToken);
            data.set('id', matchId);
            if (navigator.sendBeacon(exitSolo.url(), data))
                sent.current = matchId;
        };
        window.addEventListener('pagehide', depart);
        return () => {
            window.removeEventListener('pagehide', depart);
            if (window.location.pathname !== path) depart();
        };
    }, [matchId, csrfToken]);

    return async () => {
        if (!matchId || sent.current === matchId) return;
        const response = await fetch(exitSolo.url(), {
            method: 'POST',
            headers: {
                Accept: 'application/json',
                'Content-Type': 'application/json',
                'X-CSRF-TOKEN': csrfToken,
            },
            body: JSON.stringify({ id: matchId }),
            keepalive: true,
            signal: AbortSignal.timeout(2500),
        });
        if (response.ok) sent.current = matchId;
    };
}

export function useRoomPresence(
    endpoint: string | undefined,
    presence: string | null | undefined,
    csrfToken: string,
    lobby: string,
    soloId?: string,
    playing = false,
) {
    const endSolo = useSoloExit(soloId, csrfToken, playing);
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
            } else {
                await endSolo();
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
