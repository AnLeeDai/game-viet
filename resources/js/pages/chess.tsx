import { Link, router } from '@inertiajs/react';
import { ArrowLeftRight, LogIn, UsersRound } from 'lucide-react';
import { useEffect, useEffectEvent, useRef, useState } from 'react';
import { Button, Modal, Stack, Text } from '@/components';
import {
    MatchHeader,
    MatchSetup,
    SoloControls,
} from '@/components/arcade/match-setup';
import { ArcadeLayout } from '@/components/arcade-layout';
import { AudioControls } from '@/components/chess/audio-controls';
import { ChessBoard } from '@/components/chess/board';
import { GraphicsControls } from '@/components/chess/graphics-controls';
import { useGameGraphics } from '@/components/chess/graphics-preferences';
import {
    boardOutcomeReason,
    MatchStatus,
    PlayerRail,
    PromotionPicker,
    ResignButton,
    RoomControls,
} from '@/components/chess/controls';
import type {
    BoardVariant,
    Color,
    Frame,
    Game,
    RematchAction,
    Room,
    Selection,
} from '@/components/chess/types';
import { colorNames } from '@/components/chess/types';
import { useChessSound } from '@/components/chess/use-chess-sound';
import { FormError } from '@/components/form-error';
import { GameResultDialog } from '@/components/game-result-dialog';
import type { GameResult } from '@/components/game-result-dialog';
import { usePlayVietcoin, VietcoinMatchNotice } from '@/components/vietcoin';
import type { VietcoinPlayProps } from '@/components/vietcoin';
import { XiangqiBoard } from '@/components/xiangqi/board';
import { xiangqiColors } from '@/components/xiangqi/piece';
import { XiangqiRules } from '@/components/xiangqi/rules';
import { index } from '@/routes/games';
import { index as chessRoomsIndex } from '@/routes/games/chess/rooms';
import { index as xiangqiRoomsIndex } from '@/routes/games/xiangqi/rooms';

export type ChessProps = VietcoinPlayProps & {
    variant?: BoardVariant;
    game: Game;
    room?: Room;
    presence?: string | null;
    csrfToken: string;
    endpoints: Record<'move' | 'resign', string> &
        Partial<
            Record<
                'start' | 'sync' | 'close' | 'rematch' | 'ready' | 'leave',
                string
            >
        >;
};

type Reply = Partial<VietcoinPlayProps> & {
    game?: Game | null;
    room?: Room;
    frames?: Frame[];
    errors?: Record<string, string[]>;
    message?: string;
};

type Action = 'start' | 'move' | 'resign' | 'close' | 'rematch' | 'ready';

export default function Chess({ game, ...props }: ChessProps) {
    return <ChessMatch key={game.id} game={game} {...props} />;
}

function ChessMatch({
    game: initial,
    variant = 'chess',
    room: initialRoom,
    presence,
    csrfToken,
    endpoints,
    ...coinProps
}: ChessProps) {
    const xiangqi = variant === 'xiangqi';
    const gameName = xiangqi ? 'Cờ tướng' : 'Cờ vua';
    const colors = xiangqi ? xiangqiColors : colorNames;
    const roomsIndex = xiangqi ? xiangqiRoomsIndex : chessRoomsIndex;
    const Board = xiangqi ? XiangqiBoard : ChessBoard;
    const [game, setGame] = useState(initial);
    const vietcoin = usePlayVietcoin(coinProps);
    const [room, setRoom] = useState(initialRoom);
    const graphics = useGameGraphics(variant);
    const [dismissedTimeout, setDismissedTimeout] = useState(false);
    const [connectionLost, setConnectionLost] = useState(false);
    const [sessionExpired, setSessionExpired] = useState(false);
    const [setupOpen, setSetupOpen] = useState(vietcoin.awaitingStart);
    const activeStake =
        vietcoin.wager?.status === 'held' ? vietcoin.wager.stake : 0;
    const [orientation, setOrientation] = useState<Color>(initial.playerColor);
    const [selected, setSelected] = useState<string | null>(null);
    const [promotions, setPromotions] = useState<Selection[]>([]);
    const [motion, setMotion] = useState<Frame | null>(null);
    const [pending, setPending] = useState<Action | null>(null);
    const [error, setError] = useState<string>();
    const inFlight = useRef(false);
    const actionEpoch = useRef(0);
    const lastHeartbeat = useRef(0);
    const audio = useChessSound(
        room?.status === 'waiting' || room?.status === 'ready'
            ? 'waiting'
            : game.status === 'playing'
              ? 'board'
              : 'result',
    );
    const { playSound } = audio;
    const frame = motion ?? game;
    const possible =
        pending ||
        motion ||
        vietcoin.awaitingStart ||
        promotions.length ||
        connectionLost ||
        sessionExpired ||
        room?.status === 'closed'
            ? []
            : game.legalMoves;
    const selectable = new Set(possible.map((move) => move.from));
    const targets = new Set(
        possible
            .filter((move) => move.from === selected)
            .map((move) => move.to),
    );
    const topColor = orientation === 'w' ? 'b' : 'w';

    async function applyReply(result: Reply, animate: boolean) {
        const next = result.game;
        if (!next) return;
        const nextRoom = result.room;
        const newFrames =
            result.frames?.filter((candidate) => candidate.ply > game.ply) ??
            [];
        const sameMatch = next.id === game.id;
        const moves =
            animate &&
            sameMatch &&
            !window.matchMedia('(prefers-reduced-motion: reduce)').matches;
        if (nextRoom) setRoom(nextRoom);
        if (newFrames.length || !sameMatch) {
            setSelected(null);
            setPromotions([]);
        }
        if (!sameMatch) {
            setOrientation(next.playerColor);
        }
        if (
            !sameMatch ||
            (room?.status === 'waiting' && nextRoom?.status === 'ready') ||
            (room?.status === 'ready' && nextRoom?.status === 'playing')
        )
            playSound('ready');

        if (
            nextRoom?.rematch?.status === 'pending' &&
            nextRoom.rematch.by !== next.playerColor &&
            room?.rematch?.id !== nextRoom.rematch.id
        ) {
            playSound('ui');
        }

        if (sameMatch && newFrames.length) {
            for (const [index, item] of newFrames.entries()) {
                const move = item.lastMove;
                const delay = moves ? 0 : index * 0.18;
                if (move) {
                    const file = move.to.charCodeAt(0) - 97;
                    const pan =
                        (file - (xiangqi ? 4 : 3.5)) *
                        (orientation === 'w' ? 0.08 : -0.08);
                    playSound(
                        move.promotion
                            ? 'promote'
                            : move.rook
                              ? 'castle'
                              : move.captured
                                ? 'capture'
                                : 'move',
                        { pan, delay },
                    );
                }
                if (
                    item.check &&
                    (item.ply < next.ply || next.status === 'playing')
                ) {
                    playSound('check', { delay: delay + 0.12 });
                }
                if (moves) {
                    setMotion(item);
                    await new Promise((resolve) =>
                        window.setTimeout(resolve, 225),
                    );
                }
            }
        }
        setGame(next);
        vietcoin.update(result);
        if (!sameMatch) vietcoin.markStarted();
    }

    function markRoomUnavailable() {
        const timedOut = Boolean(
            room?.waitingUntil && Date.parse(room.waitingUntil) <= Date.now(),
        );
        setRoom(
            (current) =>
                current && {
                    ...current,
                    status: 'closed',
                    rematch: null,
                    rematchRevision: '',
                    timedOut,
                },
        );
        setConnectionLost(false);
        setSelected(null);
        setPromotions([]);
        if (!timedOut) setError('Phòng đã được dọn vì không còn người.');
    }

    const syncRoom = useEffectEvent(async (signal: AbortSignal) => {
        const heartbeat =
            presence && Date.now() - lastHeartbeat.current >= 15000;
        if (
            !room ||
            !endpoints.sync ||
            (document.hidden && !heartbeat) ||
            inFlight.current
        )
            return;
        const epoch = actionEpoch.current;
        try {
            const url = new URL(endpoints.sync, window.location.origin);
            url.searchParams.set('id', game.id);
            url.searchParams.set('version', String(game.version));
            url.searchParams.set('status', room.status);
            url.searchParams.set('rematch', room.rematchRevision);
            url.searchParams.set(
                'ready',
                `${Number(room.ready.w)}${Number(room.ready.b)}`,
            );
            if (heartbeat) url.searchParams.set('presence', presence);
            const response = await fetch(url, {
                headers: {
                    Accept: 'application/json',
                    'X-Requested-With': 'XMLHttpRequest',
                },
                signal,
            });
            if (
                signal.aborted ||
                inFlight.current ||
                epoch !== actionEpoch.current
            )
                return;
            if (response.status === 404 || response.status === 410) {
                markRoomUnavailable();
                return;
            }
            if (response.status === 401) {
                setSessionExpired(true);
                return;
            }
            if (!response.ok) throw new Error('Sync failed');
            if (heartbeat) lastHeartbeat.current = Date.now();
            const result =
                response.status === 204
                    ? null
                    : ((await response.json()) as Reply);
            if (
                signal.aborted ||
                inFlight.current ||
                epoch !== actionEpoch.current
            )
                return;
            setConnectionLost(false);
            if (!result) return;
            inFlight.current = true;
            try {
                await applyReply(result, result.game?.ply === game.ply + 1);
            } finally {
                setMotion(null);
                inFlight.current = false;
            }
        } catch {
            if (
                !signal.aborted &&
                !inFlight.current &&
                epoch === actionEpoch.current
            )
                setConnectionLost(true);
        }
    });

    const activeRoom =
        room !== undefined && room.status !== 'closed' && !sessionExpired;
    useEffect(() => {
        if (!activeRoom || !endpoints.sync) return;
        const controller = new AbortController();
        let timeout = 0;
        async function poll() {
            await syncRoom(controller.signal);
            if (!controller.signal.aborted)
                timeout = window.setTimeout(poll, 1400);
        }
        void poll();
        return () => {
            controller.abort();
            window.clearTimeout(timeout);
        };
    }, [activeRoom, endpoints.sync]);

    useEffect(() => {
        const endpoint = endpoints.leave;
        if (!endpoint || !presence) return;

        function onPageHide() {
            const data = new FormData();
            data.append('_token', csrfToken);
            data.append('presence', presence ?? '');
            data.append('defer', '1');
            if (endpoint) navigator.sendBeacon(endpoint, data);
        }
        function onPageShow(event: PageTransitionEvent) {
            lastHeartbeat.current = 0;
            if (event.persisted) window.location.reload();
        }
        window.addEventListener('pagehide', onPageHide);
        window.addEventListener('pageshow', onPageShow);
        return () => {
            window.removeEventListener('pagehide', onPageHide);
            window.removeEventListener('pageshow', onPageShow);
        };
    }, [csrfToken, endpoints.leave, presence]);

    async function leaveRoom() {
        if (presence && endpoints.leave) {
            const controller = new AbortController();
            const timeout = window.setTimeout(() => controller.abort(), 2500);
            try {
                await fetch(endpoints.leave, {
                    method: 'POST',
                    keepalive: true,
                    signal: controller.signal,
                    headers: {
                        Accept: 'application/json',
                        'Content-Type': 'application/json',
                        'X-CSRF-TOKEN': csrfToken,
                    },
                    body: JSON.stringify({ presence }),
                });
            } catch {
                // The server expires the presence if the browser cannot send a departure.
            } finally {
                window.clearTimeout(timeout);
            }
        }
        router.visit(roomsIndex.url());
    }

    async function request(action: Action, body: Record<string, unknown> = {}) {
        const endpoint = endpoints[action];
        if (inFlight.current || !endpoint) return;

        inFlight.current = true;
        actionEpoch.current++;
        setPending(action);
        setError(undefined);

        try {
            const response = await fetch(endpoint, {
                method: 'POST',
                headers: {
                    Accept: 'application/json',
                    'Content-Type': 'application/json',
                    'X-CSRF-TOKEN': csrfToken,
                    'X-Requested-With': 'XMLHttpRequest',
                },
                body: JSON.stringify(
                    action === 'start'
                        ? body
                        : { id: game.id, version: game.version, ...body },
                ),
            });
            if (room && (response.status === 404 || response.status === 410)) {
                markRoomUnavailable();
                return;
            }
            if (room && response.status === 401) {
                setSessionExpired(true);
                return;
            }
            const result = response.headers
                .get('content-type')
                ?.includes('application/json')
                ? ((await response.json()) as Reply)
                : {};

            if (response.status === 409) {
                if (result.game) {
                    await applyReply(result, false);
                    setSelected(null);
                    setPromotions([]);
                }
                setError(
                    result.game
                        ? (result.message ??
                              'Ván cờ vừa thay đổi. Bàn cờ đã được đồng bộ.')
                        : 'Phiên ván cờ đã hết. Hãy tải lại trang.',
                );
                return;
            }

            if (!response.ok) {
                setError(
                    response.status === 422
                        ? (Object.values(result.errors ?? {})[0]?.[0] ??
                              result.message ??
                              'Nước đi không hợp lệ.')
                        : 'Chưa thể kết nối với ván đấu. Hãy thử lại.',
                );
                return;
            }

            if (result.game) {
                await applyReply(result, action === 'move');
                if (action === 'start') setSetupOpen(false);
            }
        } catch {
            setError('Kết nối bị gián đoạn. Hãy thử lại.');
        } finally {
            setMotion(null);
            setPending(null);
            inFlight.current = false;
        }
    }

    function choose(move: Selection) {
        setPromotions([]);
        void request('move', move);
    }

    function rematch(action: RematchAction, stake?: number) {
        void request('rematch', { action, offer: room?.rematch?.id, stake });
    }

    function movePiece(from: string, to: string) {
        const choices = possible.filter(
            (move) => move.from === from && move.to === to,
        );
        const choice = choices[0];
        if (!choice) return;

        if (choice.promotion) {
            setPromotions(choices);
        } else {
            choose(choice);
        }
    }

    function select(square: string) {
        if (selected && targets.has(square)) {
            movePiece(selected, square);
            return;
        }
        const choice =
            square !== selected && selectable.has(square) ? square : null;
        if (choice) playSound('select');
        setSelected(choice);
    }

    const result: GameResult | null =
        !pending &&
        !motion &&
        game.status !== 'playing' &&
        (!room || room.status === 'finished')
            ? {
                  id: game.id,
                  outcome:
                      game.winner === null
                          ? 'draw'
                          : game.mode === 'local' ||
                              game.winner === game.playerColor
                            ? 'win'
                            : 'loss',
                  reason: boardOutcomeReason(game.status, variant),
                  winnerName:
                      game.mode === 'local' && game.winner
                          ? `Quân ${colors[game.winner].toLowerCase()}`
                          : undefined,
              }
            : null;

    return (
        <ArcadeLayout title={gameName} activePage="games" boardPage>
            <section
                className="chess-page"
                data-pieces={graphics.pieces}
                data-variant={variant}
                aria-labelledby="arcade-match-title"
            >
                <MatchHeader
                    name={gameName}
                    backHref={room ? roomsIndex.url() : index.url()}
                    backLabel={room ? 'Về sảnh' : 'Game Online'}
                    roomsHref={roomsIndex.url()}
                    online={Boolean(room)}
                >
                    {xiangqi && <XiangqiRules />}
                    <GraphicsControls game={variant} graphics={graphics} />
                    <AudioControls sound={audio} gameName={gameName} />
                </MatchHeader>

                <div
                    className="chess-arena"
                    data-waiting={
                        room?.status === 'waiting' ||
                        room?.status === 'ready' ||
                        undefined
                    }
                >
                    <div className="chess-table">
                        <PlayerRail
                            variant={variant}
                            game={game}
                            color={topColor}
                            turn={frame.turn}
                            roomStatus={room?.status}
                        />
                        <Board
                            frame={frame}
                            orientation={orientation}
                            selected={selected}
                            selectable={selectable}
                            targets={targets}
                            animate={motion !== null}
                            graphics={graphics}
                            onSelect={select}
                            onDropMove={movePiece}
                        />
                        <PlayerRail
                            variant={variant}
                            game={game}
                            color={orientation}
                            turn={frame.turn}
                            roomStatus={room?.status}
                        />
                    </div>
                    <div className="chess-sidebar">
                        <div className="chess-match-status">
                            <MatchStatus
                                variant={variant}
                                game={game}
                                awaitingStart={vietcoin.awaitingStart}
                                pending={
                                    pending === 'move' || pending === 'start'
                                }
                                roomStatus={room?.status}
                                connectionLost={connectionLost}
                            />
                            <VietcoinMatchNotice
                                wager={vietcoin.wager}
                                guestReward={vietcoin.guestReward}
                            />
                            <FormError message={error} />
                            {sessionExpired && room && (
                                <Stack gap="xs" role="status">
                                    <Text size="sm" tone="muted">
                                        Phiên đăng nhập đã hết hạn.
                                    </Text>
                                    <Button
                                        asChild
                                        size="sm"
                                        variant="outline"
                                        icon={LogIn}
                                    >
                                        <Link href={room.href}>
                                            Đăng nhập lại
                                        </Link>
                                    </Button>
                                </Stack>
                            )}
                        </div>
                        <div className="chess-match-actions">
                            {room ? (
                                <RoomControls
                                    room={room}
                                    color={game.playerColor}
                                    disabled={
                                        pending !== null ||
                                        connectionLost ||
                                        sessionExpired
                                    }
                                    onFlip={() =>
                                        setOrientation(
                                            orientation === 'w' ? 'b' : 'w',
                                        )
                                    }
                                    onResign={() => void request('resign')}
                                    onClose={() => void request('close')}
                                    onRematch={rematch}
                                    onReady={(ready) =>
                                        void request('ready', { ready })
                                    }
                                    onLeave={() => void leaveRoom()}
                                />
                            ) : (
                                <SoloControls
                                    disabled={pending !== null}
                                    awaitingStart={vietcoin.awaitingStart}
                                    onSetup={() => {
                                        setError(undefined);
                                        setSetupOpen(true);
                                    }}
                                >
                                    <Button
                                        variant="outline"
                                        size="sm"
                                        icon={ArrowLeftRight}
                                        onClick={() =>
                                            setOrientation(
                                                orientation === 'w' ? 'b' : 'w',
                                            )
                                        }
                                    >
                                        Lật bàn
                                    </Button>
                                    <ResignButton
                                        disabled={
                                            pending !== null ||
                                            vietcoin.awaitingStart ||
                                            game.status !== 'playing'
                                        }
                                        onResign={() => void request('resign')}
                                    />
                                </SoloControls>
                            )}
                        </div>
                    </div>
                </div>
            </section>
            {!room && setupOpen && (
                <MatchSetup
                    name={gameName}
                    open={setupOpen}
                    busy={pending === 'start'}
                    error={error}
                    initialMode={game.mode === 'local' ? 'local' : 'computer'}
                    initialColor={game.playerColor}
                    seat={{ label: 'Màu quân', red: colors.w, black: colors.b }}
                    roomsHref={roomsIndex.url()}
                    replacing={
                        game.status === 'playing' &&
                        (game.ply > 0 || activeStake > 0)
                    }
                    activeStake={activeStake}
                    onClose={() => setSetupOpen(false)}
                    onStart={(settings) => void request('start', settings)}
                />
            )}
            <GameResultDialog
                result={result}
                wager={vietcoin.wager}
                guestReward={vietcoin.guestReward}
                onSound={(outcome) => playSound(outcome, { delay: 0.16 })}
            />
            <PromotionPicker
                choices={promotions}
                color={game.turn}
                pieces={graphics.pieces}
                onClose={() => setPromotions([])}
                onChoose={choose}
            />
            <Modal
                open={Boolean(room?.timedOut && !dismissedTimeout)}
                onOpenChange={(open) => {
                    if (!open) setDismissedTimeout(true);
                }}
                title="Đã hết 30 phút chờ"
                description="Phòng đã hết thời gian chờ bắt đầu ván. Bạn có thể về sảnh để tạo hoặc chọn phòng khác."
                size="sm"
                footer={
                    <Button icon={UsersRound} onClick={() => void leaveRoom()}>
                        Về sảnh
                    </Button>
                }
            />
        </ArcadeLayout>
    );
}
