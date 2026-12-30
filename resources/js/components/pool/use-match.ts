import { router } from '@inertiajs/react';
import { useEffect, useEffectEvent, useRef, useState } from 'react';
import type { Room } from '@/components/chess/types';
import { usePlayVietcoin } from '@/components/vietcoin';
import type { VietcoinPlayProps } from '@/components/vietcoin';
import { index as roomsIndex } from '@/routes/games/pool/rooms';
import { createShotAudio, playPoolJoin } from './audio';
import type { Motion, PoolGame, PoolReply } from './types';

type Action =
    | 'start'
    | 'shot'
    | 'computer'
    | 'resign'
    | 'ready'
    | 'rematch'
    | 'close'
    | 'leave'
    | 'sync';

export type PoolProps = VietcoinPlayProps & {
    game: PoolGame;
    room?: Room;
    presence?: string | null;
    csrfToken: string;
    endpoints: Partial<Record<Action, string>>;
};

export function usePoolMatch(
    {
        game: initial,
        room: initialRoom,
        presence,
        csrfToken,
        endpoints,
        ...coinProps
    }: PoolProps,
    sound: boolean,
) {
    const [game, setGame] = useState(initial);
    const vietcoin = usePlayVietcoin(coinProps);
    const [room, setRoom] = useState(initialRoom);
    const [motion, setMotion] = useState<Motion | null>(null);
    const [pending, setPending] = useState<Action | null>(null);
    const [message, setMessage] = useState('');
    const [connectionLost, setConnectionLost] = useState(false);
    const [unavailable, setUnavailable] = useState('');
    const lock = useRef(false);
    const epoch = useRef(0);
    const heartbeatAt = useRef(0);
    const mounted = useRef(true);

    useEffect(() => {
        mounted.current = true;
        return () => {
            mounted.current = false;
        };
    }, []);

    function apply(reply: PoolReply) {
        const next = reply.game;
        if (next) {
            const clip = reply.frames?.[0];
            if (
                clip &&
                clip.frames.length > 1 &&
                clip.version === next.version &&
                next.id === game.id &&
                next.version === game.version + 1
            ) {
                if (
                    !window.matchMedia('(prefers-reduced-motion: reduce)')
                        .matches &&
                    !document.hidden
                ) {
                    setMotion(clip);
                } else if (sound && !document.hidden) {
                    const audio = createShotAudio();
                    const strike = clip.sounds?.[0];
                    if (strike) audio?.event(strike, 0);
                    audio?.stop(true);
                }
            }
            setGame(next);
            vietcoin.update(reply);
            if (next.id !== game.id) vietcoin.markStarted();
        }
        if (reply.room) {
            if (
                room?.status === 'waiting' &&
                reply.room.status === 'ready' &&
                sound
            ) {
                playPoolJoin();
            }
            setRoom(reply.room);
        }
    }

    async function request(action: Action, body: Record<string, unknown> = {}) {
        const url = endpoints[action];
        if (!url || lock.current || unavailable) return;
        lock.current = true;
        epoch.current++;
        setPending(action);
        setMessage('');
        try {
            const response = await fetch(url, {
                method: 'POST',
                headers: {
                    Accept: 'application/json',
                    'Content-Type': 'application/json',
                    'X-CSRF-TOKEN': csrfToken,
                },
                body: JSON.stringify({
                    id: game.id,
                    version: game.version,
                    ...body,
                }),
            });
            if (!mounted.current) return;
            if (response.status === 401 || response.status === 419) {
                setUnavailable(
                    'Phiên chơi đã hết hạn. Hãy tải lại trang để tiếp tục.',
                );
                return;
            }
            if (response.status === 404 && room) {
                setUnavailable('Phòng này đã được dọn dẹp.');
                return;
            }
            const reply: PoolReply = await response.json();
            if (!mounted.current) return;
            if (response.ok || response.status === 409) apply(reply);
            if (!response.ok) {
                const firstError = Object.values(reply.errors ?? {})[0]?.[0];
                setMessage(
                    firstError ??
                        reply.message ??
                        'Chưa thể thực hiện thao tác. Hãy thử lại.',
                );
            }
            return response.ok && Boolean(reply.game);
        } catch {
            if (mounted.current)
                setMessage('Kết nối bị gián đoạn. Hãy thử lại.');
        } finally {
            lock.current = false;
            if (mounted.current) setPending(null);
        }
    }

    const sync = useEffectEvent(async (signal: AbortSignal) => {
        const url = endpoints.sync;
        if (!url || !room || lock.current) return;
        const heartbeat = presence && Date.now() - heartbeatAt.current >= 15000;
        if ((document.hidden || motion) && !heartbeat) return;
        const revision = epoch.current;
        const query = new URLSearchParams({
            id: game.id,
            version: String(game.version),
            status: room.status,
            ready: `${Number(room.ready.w)}${Number(room.ready.b)}`,
            rematch: room.rematchRevision,
        });
        if (heartbeat) query.set('presence', presence);

        try {
            const response = await fetch(`${url}?${query}`, {
                headers: { Accept: 'application/json' },
                signal,
            });
            if (signal.aborted || epoch.current !== revision || lock.current)
                return;
            switch (response.status) {
                case 401:
                    setUnavailable(
                        'Phiên đăng nhập đã hết hạn. Hãy đăng nhập lại để vào phòng.',
                    );
                    return;
                case 404:
                    setUnavailable('Phòng này đã được dọn dẹp.');
                    return;
                case 410:
                    setUnavailable(
                        'Kết nối với phòng đã hết hạn. Hãy tải lại trang để vào lại.',
                    );
                    return;
            }
            if (!response.ok) throw new Error('Room sync failed');
            if (heartbeat) heartbeatAt.current = Date.now();

            const reply =
                response.status === 204
                    ? null
                    : ((await response.json()) as PoolReply);
            if (signal.aborted || epoch.current !== revision || lock.current)
                return;
            setConnectionLost(false);
            if (reply) apply(reply);
        } catch {
            if (!signal.aborted && epoch.current === revision)
                setConnectionLost(true);
        }
    });

    const active =
        room !== undefined && room.status !== 'closed' && !unavailable;
    useEffect(() => {
        if (!active || !endpoints.sync) return;
        const controller = new AbortController();
        let timer: number;
        async function poll() {
            await sync(controller.signal);
            if (!controller.signal.aborted)
                timer = window.setTimeout(poll, 1250);
        }
        void poll();
        return () => {
            controller.abort();
            window.clearTimeout(timer);
        };
    }, [active, endpoints.sync]);

    useEffect(() => {
        const url = endpoints.leave;
        if (!url || !presence) return;
        const pathname = window.location.pathname;
        function depart() {
            const data = new FormData();
            data.set('_token', csrfToken);
            data.set('presence', presence ?? '');
            data.set('defer', '1');
            if (url) navigator.sendBeacon(url, data);
        }
        function restore(event: PageTransitionEvent) {
            if (event.persisted) window.location.reload();
        }
        const off = router.on('navigate', (event) => {
            if (
                new URL(event.detail.page.url, window.location.origin)
                    .pathname !== pathname
            )
                depart();
        });
        window.addEventListener('pagehide', depart);
        window.addEventListener('pageshow', restore);
        return () => {
            off();
            window.removeEventListener('pagehide', depart);
            window.removeEventListener('pageshow', restore);
        };
    }, [endpoints.leave, presence, csrfToken]);

    const strikeComputer = useEffectEvent(() => {
        void request('computer');
    });
    useEffect(() => {
        if (
            vietcoin.awaitingStart ||
            !game.computerTurn ||
            motion ||
            pending ||
            message ||
            unavailable
        )
            return;
        const timer = window.setTimeout(strikeComputer, 460);
        return () => window.clearTimeout(timer);
    }, [
        vietcoin.awaitingStart,
        game.computerTurn,
        game.version,
        motion,
        pending,
        message,
        unavailable,
    ]);

    async function leave() {
        try {
            if (endpoints.leave && presence) {
                await fetch(endpoints.leave, {
                    method: 'POST',
                    headers: {
                        Accept: 'application/json',
                        'Content-Type': 'application/json',
                        'X-CSRF-TOKEN': csrfToken,
                    },
                    body: JSON.stringify({ presence }),
                    keepalive: true,
                    signal: AbortSignal.timeout(2200),
                });
            }
        } catch {
            // Presence expires on the server if a departure cannot be sent.
        } finally {
            router.visit(roomsIndex.url());
        }
    }

    return {
        game,
        room,
        vietcoin,
        motion,
        pending,
        message,
        unavailable,
        connectionLost,
        request,
        leave,
        clearMessage: () => setMessage(''),
        finishMotion: () => setMotion(null),
    };
}
