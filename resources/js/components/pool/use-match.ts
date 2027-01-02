import { useEffect, useEffectEvent, useRef, useState } from 'react';
import { toast } from '@/components';
import type { Room } from '@/components/chess/types';
import { usePlayVietcoin } from '@/components/vietcoin';
import type { VietcoinPlayProps } from '@/components/vietcoin';
import { useRoomPresence } from '@/hooks/use-room-presence';
import { useRoomPolling } from '@/hooks/use-room-polling';
import { index as gamesIndex } from '@/routes/games';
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
    const heartbeatAt = useRef(Date.now());
    const mounted = useRef(true);
    const playback = useRef<Promise<void> | null>(null);
    const finishPlayback = useRef<() => void>(() => {});

    useEffect(() => {
        mounted.current = true;
        return () => {
            mounted.current = false;
            finishPlayback.current();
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
                    playback.current = new Promise<void>((resolve) => {
                        finishPlayback.current = resolve;
                    });
                    setMotion(clip);
                } else if (sound && !document.hidden) {
                    const audio = createShotAudio();
                    const strike = clip.sounds?.[0];
                    if (strike) audio?.event(strike, 0);
                    audio?.stop(true);
                }
            }
            if (
                next.id !== game.id &&
                vietcoin.wager &&
                reply.wager &&
                game.bot &&
                next.bot &&
                game.bot.id !== next.bot.id
            ) {
                toast(game.bot.name + ' nghỉ. ' + next.bot.name + ' vào bàn.');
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
                signal: AbortSignal.timeout(20000),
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
            // Compute on the server while the previous balls are rolling, but
            // never replace an unfinished shot with the computer's animation.
            if (action === 'computer') await playback.current;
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
                setMessage(
                    'Chưa nhận được phản hồi. Hãy kiểm tra trạng thái trước khi thử lại.',
                );
        } finally {
            lock.current = false;
            if (mounted.current) setPending(null);
        }
    }

    async function sync(endpoint: string, signal: AbortSignal) {
        if (!room || lock.current) return;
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

        const response = await fetch(`${endpoint}?${query}`, {
            headers: {
                Accept: 'application/json',
                'X-Requested-With': 'XMLHttpRequest',
            },
            signal,
        });
        if (signal.aborted || epoch.current !== revision || lock.current)
            return;
        switch (response.status) {
            case 401:
            case 403:
            case 419:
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
    }

    const { leave, exiting } = useRoomPresence(
        endpoints.leave,
        presence,
        csrfToken,
        room ? roomsIndex.url() : gamesIndex.url(),
        !room && vietcoin.wager ? game.id : undefined,
        vietcoin.wager?.status === 'held' && !pending,
    );
    const active =
        room !== undefined &&
        room.status !== 'closed' &&
        !unavailable &&
        !exiting;
    useRoomPolling(
        active ? endpoints.sync : undefined,
        room?.status === 'playing'
            ? game.turn === game.playerColor
                ? 2500
                : 800
            : 1400,
        sync,
        () => setConnectionLost(true),
    );

    const strikeComputer = useEffectEvent(() => {
        void request('computer');
    });
    useEffect(() => {
        if (
            vietcoin.awaitingStart ||
            !game.computerTurn ||
            pending ||
            message ||
            unavailable
        )
            return;
        const timer = window.setTimeout(strikeComputer, 60);
        return () => window.clearTimeout(timer);
    }, [
        vietcoin.awaitingStart,
        game.computerTurn,
        game.version,
        pending,
        message,
        unavailable,
    ]);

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
        exiting,
        clearMessage: () => setMessage(''),
        finishMotion: () => {
            finishPlayback.current();
            playback.current = null;
            setMotion(null);
        },
    };
}
