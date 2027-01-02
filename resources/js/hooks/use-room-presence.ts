import { router } from '@inertiajs/react';
import { useEffect, useRef, useState } from 'react';

import { toast } from '@/components/toast';
import { exitSolo, heartbeat } from '@/routes/vietcoin';

export function useSoloExit(
    matchId: string | undefined,
    csrfToken: string,
    playing: boolean,
) {
    useEffect(() => {
        if (!playing || !matchId) return;
        let pending: AbortController | undefined;
        let retry: number | undefined;
        let failures = 0;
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
                // A move can settle the wager while the last frames are still
                // playing. A background pulse must never navigate or send leave.
                if (response.ok) {
                    failures = 0;
                } else if ([401, 403, 409, 419].includes(response.status)) {
                    failures++;
                    if (failures === 1) {
                        retry = window.setTimeout(renew, 2500);
                    } else if (failures === 2) {
                        toast(
                            response.status === 409
                                ? 'Chưa xác nhận được phiên cược. Hãy kiểm tra trạng thái ván trong menu.'
                                : 'Phiên đăng nhập đã hết hạn. Hãy đăng nhập lại để chơi tiếp.',
                            { variant: 'warning' },
                        );
                    }
                }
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
            window.clearTimeout(retry);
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
