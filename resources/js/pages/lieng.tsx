import { GameMenu } from '@/components/arcade/game-menu';
import { RotatePhone, useTableScreen } from '@/components/arcade/phone-table';
import { router, usePage } from '@inertiajs/react';
import { CircleHelp, Coins, UsersRound } from 'lucide-react';
import { useEffect, useEffectEvent, useRef, useState } from 'react';
import { Button, Card, Modal, Stack, Text, toast } from '@/components';
import {
    MatchTools,
    MatchSetup,
    SoloControls,
} from '@/components/arcade/match-setup';
import { ArcadeLayout } from '@/components/arcade-layout';
import { AudioControls } from '@/components/chess/audio-controls';
import { GraphicsControls } from '@/components/chess/graphics-controls';
import { useGameGraphics } from '@/components/chess/graphics-preferences';
import { FormError } from '@/components/form-error';
import { GameResultPanel, useResultSound } from '@/components/game-result';
import type { GameResult } from '@/components/game-result';
import { LiengBetActions } from '@/components/lieng/bet-actions';
import { LiengRoomControls } from '@/components/lieng/room-controls';
import { LiengRoomFunding } from '@/components/lieng/room-funding';
import { LiengStakeVote } from '@/components/lieng/stake-vote';
import { PokerTable, PokerRules, pokerResult } from '@/components/poker/table';
import { LiengTable } from '@/components/lieng/table';
import type { LiengGame, LiengRoom, Move } from '@/components/lieng/types';
import { useLiengSound } from '@/components/lieng/use-lieng-sound';
import {
    useSecondsUntil,
    useTurnClock,
} from '@/components/lieng/use-turn-clock';
import {
    coinAmount,
    usePlayVietcoin,
    VietcoinMatchNotice,
} from '@/components/vietcoin';
import type { VietcoinPlayProps } from '@/components/vietcoin';
import { useSoloExit } from '@/hooks/use-room-presence';
import { useRoomPolling } from '@/hooks/use-room-polling';
import { index } from '@/routes/games';
import { PhomTable, PhomRules, PhomPayments } from '@/components/phom/table';
import { index as pokerRooms } from '@/routes/games/poker/rooms';
import { index as phomRooms } from '@/routes/games/phom/rooms';
import { index as liengRooms } from '@/routes/games/lieng/rooms';

type Action =
    | 'start'
    | 'act'
    | 'sync'
    | 'ready'
    | 'deal'
    | 'move'
    | 'leave'
    | 'next'
    | 'propose'
    | 'vote'
    | 'request-stake'
    | 'bots'
    | 'kick'
    | 'loan'
    | 'loan-reply'
    | 'loan-request';
type Reply = VietcoinPlayProps & {
    game: LiengGame | null;
    frames?: LiengGame[];
    room?: LiengRoom;
    message?: string;
    kicked?: boolean;
    errors?: Record<string, string[]>;
};
type Props = Reply & {
    phom: boolean;
    poker: boolean;
    reserveMultiplier: number;
    csrfToken: string;
    endpoints: Partial<Record<Action, string>>;
};
function WaitingCountdown({ until }: { until: number }) {
    const [now, setNow] = useState<number>();
    useEffect(() => {
        const update = () => setNow(Math.floor(Date.now() / 1000));
        update();
        const timer = window.setInterval(update, 500);
        return () => window.clearInterval(timer);
    }, []);
    const remaining = now === undefined ? null : Math.max(0, until - now);
    if (remaining === null) return null;
    const time = `${Math.floor(remaining / 60)}:${String(remaining % 60).padStart(2, '0')}`;
    return (
        <Text size="sm" tone="muted" role="timer">
            Còn {time} để bắt đầu
        </Text>
    );
}

function Rules() {
    return (
        <Modal
            title="Luật Liêng"
            trigger={
                <Button
                    size="sm"
                    variant="outline"
                    iconOnly
                    icon={CircleHelp}
                    aria-label="Luật Liêng"
                />
            }
        >
            <Stack gap="sm">
                <Text size="sm">
                    Mỗi người nhận ba lá bài. Tới lượt có thể xem khi đã góp đủ,
                    theo phần còn thiếu, tố số tiền tùy chọn, tất tay hoặc úp
                    bài.
                </Text>
                <Text size="sm">
                    Khi tố, những người còn bài có lượt phản hồi. Phòng online
                    có 20 giây mỗi lượt. Hết giờ, hệ thống xem nếu góp đủ hoặc
                    úp nếu còn thiếu. Khi đấu máy, bạn có thể suy nghĩ bao lâu
                    tùy ý.
                </Text>
                <Text size="sm">
                    Thứ tự từ mạnh đến yếu là Sáp, Liêng, Ảnh và Điểm. A-2-3 là
                    Liêng thấp nhất, Q-K-A cao nhất. Điểm lấy hàng đơn vị, A
                    tính 1 và 10/J/Q/K tính 0. Khi bằng hạng, so lá cao nhất rồi
                    đến chất Cơ, Rô, Tép, Bích.
                </Text>
                <Text size="sm">
                    Người còn bài cuối cùng hoặc có bộ mạnh nhất thắng phần cược
                    mà mình đủ điều kiện tranh. Mỗi người có thể dùng toàn bộ số
                    dư khả dụng. Máy chỉ được dùng vốn của mình tại bàn. Mỗi máy
                    bắt đầu với 5 cọc. Khi không đủ 1 cọc, máy khác sẽ vào thay
                    ở ván sau. Người không đủ tiền theo vẫn được so bài cho phần
                    cược mình đã góp. Phần góp cao hơn được chia thành quỹ phụ
                    cho những người có góp vào phần đó. Phần cược không có ai
                    theo sẽ được hoàn.
                </Text>
            </Stack>
        </Modal>
    );
}

export default function Lieng(props: Props) {
    const { phom, poker } = props;
    const CardTable = poker ? PokerTable : LiengTable;
    const screen = useTableScreen();
    const portrait = screen === 'portrait';
    const name = poker ? 'Poker' : phom ? 'Phỏm' : 'Liêng';
    const roomsIndex = poker ? pokerRooms : phom ? phomRooms : liengRooms;
    const gameType = poker ? 'poker' : phom ? 'phom' : 'lieng';
    const { auth, vietcoinBalance } = usePage().props;
    const [game, setGame] = useState(props.game);
    const [room, setRoom] = useState(props.room);
    const [setup, setSetup] = useState(!props.room && !props.game);
    const [busy, setBusy] = useState<Action>();
    const [error, setError] = useState<string>();
    const [unavailable, setUnavailable] = useState(false);
    const [kicked, setKicked] = useState(false);
    const [dismissed, setDismissed] = useState(false);
    const [revealedResult, setRevealedResult] = useState<string>();
    const vietcoin = usePlayVietcoin(props);
    const endSolo = useSoloExit(
        !room && game?.stake ? game.id : undefined,
        props.csrfToken,
        game?.winner === null && !busy && !unavailable,
    );
    const graphics = useGameGraphics(gameType);
    const audio = useLiengSound();
    const remaining = useTurnClock(unavailable ? null : game, () =>
        audio.playSound('tick'),
    );
    const locked = useRef(false);
    const epoch = useRef(0);
    useEffect(
        () => () => {
            epoch.current++;
        },
        [],
    );
    const { endpoints, csrfToken } = props;
    const nextAt =
        busy === 'leave'
            ? null
            : room
              ? room.nextAt
              : setup || error
                ? null
                : game?.nextAt;
    const nextSeconds = useSecondsUntil(
        nextAt,
        room?.serverTime ?? game?.serverTime,
    );

    function openStake() {
        setError(undefined);
        setSetup(true);
    }

    function apply(
        reply: Partial<VietcoinPlayProps> & Pick<Reply, 'game' | 'room'>,
    ) {
        if (
            reply.room?.funding.requests.some(
                (incoming) =>
                    !room?.funding.requests.some(
                        (request) => request.id === incoming.id,
                    ),
            )
        ) {
            toast('Có người muốn vay Vietcoin', {
                description: 'Mở menu bàn chơi để xem yêu cầu.',
            });
        }
        if (
            reply.room?.funding.offer &&
            reply.room.funding.offer.id !== room?.funding.offer?.id
        ) {
            toast('Bạn có đề nghị vay Vietcoin', {
                description: 'Mở menu bàn chơi để trả lời.',
            });
        }
        if (
            reply.room?.proposal &&
            reply.room.proposal.id !== room?.proposal?.id &&
            reply.room.proposal.mine === null
        ) {
            toast(
                `Biểu quyết tăng cọc lên ${coinAmount(reply.room.proposal.stake)}`,
                {
                    description:
                        'Hãy bỏ phiếu trước khi hết giờ. Phiếu trống tính là đồng ý.',
                    duration: 5000,
                },
            );
            audio.playSound('ready');
        }
        if (
            reply.room &&
            room &&
            (reply.room.members.length > room.members.length ||
                (reply.room.status === 'ready' && room.status === 'finished'))
        )
            audio.playSound('ready');
        if (reply.game?.id && reply.game.id !== game?.id) {
            if (game?.stake && reply.game.stake) {
                const old = game.seats.filter((seat) => seat.bot);
                const current = reply.game.seats.filter((seat) => seat.bot);
                const subs = current.filter(
                    (seat) =>
                        !old.some((previous) => previous.botId === seat.botId),
                );
                const leaving = old.filter(
                    (seat) =>
                        !current.some((next) => next.botId === seat.botId),
                );
                if (subs.length && leaving.length) {
                    toast('Thay máy đầu ván', {
                        description:
                            leaving.map((seat) => seat.name).join(', ') +
                            ' nghỉ. ' +
                            subs.map((seat) => seat.name).join(', ') +
                            ' vào bàn.',
                    });
                }
            }
            audio.playSound('deal');
            audio.playSound('deal', { delay: 0.18, pan: -0.26 });
            audio.playSound('deal', { delay: 0.35, pan: 0.26 });
        } else if (reply.game && game && reply.game.version > game.version) {
            const move = reply.game.lastMove;
            if (
                reply.game.poker &&
                reply.game.poker.board.length > (game.poker?.board.length ?? 0)
            )
                audio.playSound('deal', { delay: 0.09 });
            if (reply.game.phom)
                audio.playSound(
                    reply.game.phom.action === 'take' ? 'call' : 'deal',
                );
            if (move) {
                const distance =
                    (move.seat - (game.viewer ?? 0) + game.seats.length) %
                    game.seats.length;
                audio.playSound(
                    move.action === 'all-in' ? 'raise' : move.action,
                    {
                        pan: [0, -0.4, -0.22, 0, 0.22, 0.4][distance],
                    },
                );
            }
            if (reply.game.showdown) audio.playSound('reveal', { delay: 0.18 });
        }
        setGame(reply.game);
        if (reply.room) setRoom(reply.room);
        vietcoin.update(reply);
    }

    function post(endpoint: string, body: object, signal?: AbortSignal) {
        return fetch(endpoint, {
            method: 'POST',
            signal: signal ?? AbortSignal.timeout(20000),
            headers: {
                Accept: 'application/json',
                'Content-Type': 'application/json',
                'X-CSRF-TOKEN': csrfToken,
            },
            body: JSON.stringify(body),
        });
    }

    async function request(
        action: Action,
        body: object = {},
    ): Promise<boolean> {
        const endpoint = endpoints[action];
        if (!endpoint || locked.current) return false;
        locked.current = true;
        const revision = ++epoch.current;
        setBusy(action);
        setError(undefined);
        try {
            const response = await post(endpoint, body);
            if (revision !== epoch.current) return false;
            if (
                action === 'leave' &&
                (response.ok || response.status === 404)
            ) {
                // Keep the action lock until navigation completes so a slow
                // page load cannot restart the auto-deal countdown.
                await new Promise<void>((resolve) => {
                    router.visit(room ? roomsIndex.url() : index.url(), {
                        replace: true,
                        onFinish: () => resolve(),
                    });
                });
                return true;
            }
            const result: Reply = await response.json();
            if (revision !== epoch.current) return false;
            if (
                !room &&
                response.status === 409 &&
                (!result.game ||
                    (action === 'act' && result.game.id !== game?.id))
            ) {
                setUnavailable(true);
                setError(
                    result.game
                        ? 'Bạn đã mở một ván khác. Hãy tiếp tục ở thẻ đang chơi.'
                        : 'Ván này đã kết thúc. Bạn có thể mở ván mới từ menu.',
                );
                return false;
            }
            if (response.ok && action === 'act' && !room) {
                for (const frame of result.frames ?? []) {
                    if (document.hidden) break;
                    apply({ game: frame });
                    await new Promise((resolve) =>
                        window.setTimeout(resolve, 320),
                    );
                    if (revision !== epoch.current) return false;
                }
            }
            if (
                response.ok ||
                ([409, 422].includes(response.status) && 'game' in result)
            )
                apply(result);
            if (result.kicked) {
                setKicked(true);
                setUnavailable(true);
            }
            if (!response.ok) {
                if ([401, 404, 419].includes(response.status))
                    setUnavailable(true);
                setError(
                    action === 'leave' && response.status === 409
                        ? 'Bàn đã chuyển sang ván khác. Hãy kiểm tra lại trước khi rời bàn.'
                        : (Object.values(result.errors ?? {})[0]?.[0] ??
                              result.message ??
                              'Bàn đã thay đổi. Vui lòng thử lại.'),
                );
            }
            if (response.ok && action === 'start') {
                setUnavailable(false);
                setSetup(false);
            }
            if (action === 'next' && response.status === 409)
                setError(undefined);
            return response.ok;
        } catch {
            setError(
                'Chưa nhận được phản hồi. Hãy kiểm tra bàn trước khi thử lại.',
            );
            return false;
        } finally {
            locked.current = false;
            setBusy(undefined);
        }
    }

    async function syncRoom(endpoint: string, signal: AbortSignal) {
        if (locked.current) return;
        const revision = epoch.current;
        const response = await post(
            endpoint,
            { revision: room?.revision },
            signal,
        );
        if (signal.aborted || locked.current || revision !== epoch.current)
            return;
        if ([401, 403, 404, 419].includes(response.status)) {
            const detail: Reply | null =
                response.status === 403
                    ? await response.json().catch(() => null)
                    : null;
            if (signal.aborted || locked.current || revision !== epoch.current)
                return;
            if (detail?.kicked) setKicked(true);
            setUnavailable(true);
            setError(
                detail?.kicked
                    ? detail.message
                    : 'Không còn kết nối với phòng.',
            );
            return;
        }
        if (!response.ok) throw Error('Room sync failed');
        const reply: Reply | null =
            response.status === 204 ? null : await response.json();
        if (!signal.aborted && !locked.current && revision === epoch.current) {
            if (reply) apply(reply);
            setError((current) =>
                current === 'Đang kết nối lại với phòng.' ? undefined : current,
            );
        }
    }

    const connected = Boolean(
        room && room.status !== 'closed' && !unavailable && busy !== 'leave',
    );
    const live = game != null && game.winner === null;
    useRoomPolling(
        connected ? endpoints.sync : undefined,
        live ? (game.viewer === game.turn ? 1800 : 850) : 1800,
        syncRoom,
        () => setError('Đang kết nối lại với phòng.'),
    );

    const computer = useEffectEvent(() => {
        if (game)
            void request('act', {
                id: game.id,
                version: game.version,
                action: 'computer',
                batch: true,
            });
    });
    useEffect(() => {
        if (
            room ||
            !game?.computerTurn ||
            busy ||
            error ||
            setup ||
            unavailable
        )
            return;
        const timer = window.setTimeout(computer, 80);
        return () => window.clearTimeout(timer);
    }, [
        game?.id,
        game?.version,
        game?.computerTurn,
        busy,
        error,
        room,
        setup,
        unavailable,
    ]);

    const next = useEffectEvent(() => {
        if (game && !document.hidden)
            void request('next', { id: game.id, version: game.version });
    });
    useEffect(() => {
        if (
            room ||
            portrait ||
            nextSeconds !== 0 ||
            busy ||
            setup ||
            error ||
            unavailable
        )
            return;
        next();
        const resume = () => next();
        document.addEventListener('visibilitychange', resume);
        return () => document.removeEventListener('visibilitychange', resume);
    }, [
        room,
        portrait,
        nextSeconds,
        busy,
        setup,
        error,
        game?.id,
        unavailable,
    ]);

    function play(action: Move, amount?: number) {
        if (!game) return Promise.resolve(false);
        return request(room ? 'move' : 'act', {
            id: game.id,
            version: game.version,
            action,
            amount,
        });
    }

    async function leave() {
        if (locked.current) return;
        if (unavailable) {
            router.visit(room ? roomsIndex.url() : index.url(), {
                replace: true,
            });
        } else if (room) {
            void request(
                'leave',
                game?.winner != null ? { finishedHand: game.id } : {},
            );
        } else if (game?.winner != null) {
            void request('leave', { id: game.id, version: game.version });
        } else {
            // The hand revision endpoint is only for completed hands. Settle
            // a live solo stake before loading the balance on the games page.
            locked.current = true;
            setBusy('leave');
            try {
                await endSolo();
            } catch {
                // The exit beacon retries on navigation if the request timed out.
            }
            router.visit(index.url(), {
                replace: true,
                onFinish: () => {
                    locked.current = false;
                    setBusy(undefined);
                },
            });
        }
    }

    const result: GameResult | null =
        game?.result && game.winner !== null && game.viewer !== null
            ? {
                  id: game.id,
                  outcome: game.result.outcome,
                  reason: game.poker
                      ? pokerResult(game)
                      : game.phom
                        ? (game.winner === game.viewer
                              ? game.phom.u
                                  ? 'Bạn ù'
                                  : 'Bạn về nhất'
                              : game.seats[game.winner].name +
                                (game.phom.u ? ' ù' : ' về nhất') +
                                ' · Bạn hạng ' +
                                game.phom.details[game.viewer].place) +
                          ' · ' +
                          game.seats[game.viewer].rank
                        : game.winner !== game.viewer &&
                            game.seats[game.viewer].awarded > 0
                          ? `${game.seats[game.winner].name} thắng quỹ chính. Bạn nhận phần thưởng từ quỹ phụ.`
                          : game.showdown
                            ? `${game.seats[game.winner].name} có bộ mạnh nhất · ${game.seats[game.winner].rank}`
                            : `${game.seats[game.winner].name} là người còn bài cuối cùng.`,
              }
            : null;
    const resultId = result?.id;
    const returned =
        game?.viewer != null ? game.seats[game.viewer].returned : 0;
    const showdown = game?.showdown;
    const boardStatus = unavailable
        ? room
            ? 'Phòng không khả dụng'
            : 'Ván không còn hoạt động'
        : game?.winner != null
          ? game.poker
              ? pokerResult(game)
              : `${game.seats[game.winner].name} thắng`
          : undefined;
    useEffect(() => {
        if (!resultId) return;
        const delay = window.matchMedia('(prefers-reduced-motion: reduce)')
            .matches
            ? 0
            : showdown
              ? 850
              : 460;
        const timer = window.setTimeout(
            () => setRevealedResult(resultId),
            delay,
        );
        return () => window.clearTimeout(timer);
    }, [resultId, showdown]);

    useResultSound(
        revealedResult === resultId && !unavailable ? result : null,
        (outcome) => {
            if (outcome !== 'draw') audio.playSound(outcome);
        },
    );
    const rotate = portrait && !unavailable && room?.status !== 'closed';
    const compact = screen !== 'desktop' && Boolean(game) && !unavailable;
    const waiting = room?.status === 'waiting' || room?.status === 'ready';
    const funding = room?.funding;
    const prompt = unavailable
        ? 'Kết nối'
        : funding?.offer || funding?.requests.length
          ? 'Khoản vay'
          : funding?.missing
            ? 'Vay tiền'
            : funding?.resumeLoan
              ? 'Chơi tiếp'
              : funding?.hasShortage || funding?.awaitingResume
                ? 'Chờ bàn'
                : room?.proposal && room.proposal.mine === null
                  ? 'Bỏ phiếu'
                  : room?.requests.length
                    ? 'Đề nghị'
                    : waiting
                      ? 'Phòng chờ'
                      : error
                        ? 'Kiểm tra'
                        : undefined;
    const resultVisible = !!result;
    const tools = (
        <MatchTools roomsHref={roomsIndex.url()} online={Boolean(room)}>
            {poker ? <PokerRules /> : phom ? <PhomRules /> : <Rules />}
            <GraphicsControls game={gameType} graphics={graphics} />
            <AudioControls sound={audio} gameName={name} />
        </MatchTools>
    );
    const options = (
        <>
            {room?.proposal && !unavailable && (
                <LiengStakeVote
                    reserveMultiplier={props.reserveMultiplier}
                    proposal={room.proposal}
                    serverTime={room.serverTime}
                    busy={Boolean(busy || unavailable)}
                    onVote={(id, agree) => void request('vote', { id, agree })}
                />
            )}
            {room &&
                !unavailable &&
                (room.funding.missing > 0 ||
                    room.funding.affected.length > 0 ||
                    room.funding.requests.length > 0) && (
                    <LiengRoomFunding
                        key={`${room.funding.required}:${room.funding.missing}`}
                        funding={room.funding}
                        variableDeposit={phom || poker}
                        balance={vietcoinBalance ?? 0}
                        busy={Boolean(busy)}
                        error={error}
                        onKick={(userId) => request('kick', { userId })}
                        onLoan={(userId, amount) =>
                            request('loan', {
                                userId,
                                amount,
                                shortfall: room.funding.affected.find(
                                    (p) => p.id === userId,
                                )?.amount,
                            })
                        }
                        onReply={(id, accept) =>
                            void request('loan-reply', { id, accept })
                        }
                        onRequest={(userId, amount) =>
                            request('loan-request', {
                                userId,
                                amount,
                                shortfall: room.funding.missing,
                            })
                        }
                    />
                )}
        </>
    );
    const sidebar = (
        <aside className="lieng-sidebar">
            {room && auth.user ? (
                <LiengRoomControls
                    room={room}
                    userId={auth.user.id}
                    busy={Boolean(busy || unavailable)}
                    error={error}
                    onReady={(ready) =>
                        void request('ready', {
                            ready,
                            stake: room.stake,
                            resumeLoan: room.funding.resumeLoan ?? undefined,
                        })
                    }
                    onDeal={() => void request('deal')}
                    onPropose={(stake) => request('propose', { stake })}
                    onRequest={(stake) => request('request-stake', { stake })}
                    onBots={(count) => void request('bots', { count })}
                    onLeave={leave}
                />
            ) : (
                <SoloControls
                    awaitingStart={!game}
                    disabled={Boolean(busy)}
                    setupLabel={unavailable ? 'Mở ván mới' : 'Đổi mức cọc'}
                    onSetup={openStake}
                    onExit={result ? leave : undefined}
                />
            )}
            {unavailable && (
                <Button
                    icon={UsersRound}
                    onClick={() => router.visit(roomsIndex.url())}
                >
                    Về sảnh
                </Button>
            )}
            {(boardStatus ||
                room?.waitingUntil ||
                !!game?.phom?.payments.length ||
                vietcoin.wager ||
                vietcoin.guestReward ||
                error) && (
                <Card padding="md">
                    {boardStatus && (
                        <Text weight="bold" role="status">
                            {boardStatus}
                        </Text>
                    )}
                    {!game && room?.waitingUntil && (
                        <WaitingCountdown until={room.waitingUntil} />
                    )}
                    {game?.phom && !game.result && game.stake > 0 && (
                        <PhomPayments game={game} />
                    )}
                    {game?.phom && game.result && game.stake > 0 ? (
                        <>
                            <Text weight="bold">
                                {game.result.net > 0
                                    ? 'Lãi +'
                                    : game.result.net < 0
                                      ? 'Lỗ '
                                      : 'Hòa vốn '}
                                {coinAmount(Math.abs(game.result.net))}
                            </Text>
                            <PhomPayments game={game} />
                        </>
                    ) : (
                        <VietcoinMatchNotice
                            wager={vietcoin.wager}
                            guestReward={vietcoin.guestReward}
                        />
                    )}
                    <FormError message={error} />
                    {!room && !unavailable && game?.computerTurn && error && (
                        <Button
                            variant="outline"
                            disabled={Boolean(busy)}
                            onClick={() =>
                                void request('act', {
                                    id: game.id,
                                    version: game.version,
                                    action: 'computer',
                                    batch: true,
                                })
                            }
                        >
                            Thử lại lượt máy
                        </Button>
                    )}
                </Card>
            )}
        </aside>
    );
    return (
        <ArcadeLayout
            title={name}
            activePage="games"
            boardPage
            phoneTable={compact}
        >
            <section className="lieng-page" aria-label={name}>
                <div className="lieng-layout">
                    <div className="lieng-main">
                        {!rotate && !setup && (
                            <GameMenu
                                key={[
                                    game?.id,
                                    room?.status,
                                    resultVisible,
                                    funding?.resumeLoan,
                                    funding?.offer?.id,
                                    funding?.requests[0]?.id,
                                    funding?.hasShortage,
                                ].join(':')}
                                name={name}
                                compact={compact}
                                mode={room ? 'online' : 'computer'}
                                stake={room?.stake ?? game?.stake}
                                playing={live && !unavailable}
                                busy={Boolean(busy)}
                                onBack={leave}
                                leaveWarning={
                                    !game?.stake
                                        ? undefined
                                        : phom
                                          ? 'Rời bàn sẽ bị tính là bỏ ván. Tiền phạt được tính khi ván kết thúc. Các khoản đã thanh toán vẫn giữ nguyên.'
                                          : 'Phần đã góp sẽ nằm lại trong tổng cược. Bài đã tất tay vẫn được so khi ván kết thúc.'
                                }
                                tools={tools}
                                prompt={prompt}
                                openOnEntry={
                                    !resultVisible &&
                                    !kicked &&
                                    (waiting ||
                                        !!funding?.hasShortage ||
                                        !!funding?.resumeLoan ||
                                        unavailable)
                                }
                            >
                                {options}
                                {sidebar}
                            </GameMenu>
                        )}
                        {game && result && !unavailable && (
                            <GameResultPanel
                                result={result}
                                guestReward={vietcoin.guestReward}
                                net={
                                    game.stake > 0
                                        ? game.result?.net
                                        : undefined
                                }
                                onExit={leave}
                                disabled={Boolean(busy)}
                                exiting={busy === 'leave'}
                                actions={
                                    !room && (
                                        <Button
                                            size="sm"
                                            icon={Coins}
                                            disabled={Boolean(busy)}
                                            onClick={openStake}
                                        >
                                            Đổi cọc
                                        </Button>
                                    )
                                }
                            >
                                <FormError message={error} />
                                {!phom && returned > 0 && (
                                    <p>
                                        Hoàn{' '}
                                        {game.stake
                                            ? coinAmount(returned)
                                            : returned + ' điểm'}{' '}
                                        chưa có người theo.
                                    </p>
                                )}
                                {phom && !!game.phom?.payments.length && (
                                    <details key={game.id}>
                                        <summary>Chi tiết từng khoản</summary>
                                        <PhomPayments game={game} />
                                    </details>
                                )}
                                {!!funding?.missing && (
                                    <p>
                                        Thiếu {coinAmount(funding.missing)}. Mở
                                        mục Vay tiền để chơi tiếp.
                                    </p>
                                )}
                            </GameResultPanel>
                        )}
                        {phom ? (
                            <PhomTable
                                key={game?.id}
                                game={game}
                                graphics={graphics}
                                remaining={remaining}
                                nextSeconds={nextSeconds}
                                busy={Boolean(
                                    busy ||
                                    unavailable ||
                                    remaining === 0 ||
                                    portrait ||
                                    setup,
                                )}
                                onPlay={(action, card) => {
                                    if (game)
                                        void request(room ? 'move' : 'act', {
                                            id: game.id,
                                            version: game.version,
                                            action,
                                            card,
                                        });
                                }}
                            />
                        ) : (
                            <>
                                <CardTable
                                    game={game}
                                    graphics={graphics}
                                    remaining={remaining}
                                    nextSeconds={nextSeconds}
                                    unavailable={unavailable}
                                />
                                {game && !result && (
                                    <LiengBetActions
                                        key={`${game.id}:${game.version}:${game.actions['all-in']}`}
                                        game={game}
                                        busy={Boolean(
                                            busy ||
                                            unavailable ||
                                            remaining === 0 ||
                                            portrait ||
                                            setup,
                                        )}
                                        error={error}
                                        onPlay={play}
                                    />
                                )}
                            </>
                        )}
                    </div>
                </div>
                {!room && setup && (
                    <MatchSetup
                        open={!portrait}
                        busy={busy === 'start'}
                        name={name}
                        initialMode="computer"
                        phom={phom}
                        allowLocal={false}
                        initialColor="w"
                        initialStake={game?.stake}
                        reserveMultiplier={props.reserveMultiplier}
                        roomsHref={roomsIndex.url()}
                        replacing={live && !unavailable}
                        activeStake={
                            game?.stake
                                ? phom
                                    ? game.stake
                                    : game.seats[0].paid
                                : 0
                        }
                        error={error}
                        onBack={!game ? leave : undefined}
                        onClose={() => setSetup(false)}
                        onStart={(choice) => void request('start', choice)}
                    />
                )}
                {rotate && (
                    <RotatePhone
                        name={name}
                        live={live}
                        online={Boolean(room)}
                        busy={Boolean(busy)}
                        onLeave={leave}
                    />
                )}
                <Modal
                    title={'Bạn đã rời phòng ' + name}
                    description="Chủ phòng đã mời bạn rời bàn trước ván tiếp theo."
                    open={kicked}
                    onOpenChange={(open) => {
                        if (!open) router.visit(roomsIndex.url());
                    }}
                    footer={
                        <Button onClick={() => router.visit(roomsIndex.url())}>
                            Về sảnh
                        </Button>
                    }
                />
                <Modal
                    title="Đã hết 30 phút chờ"
                    description="Về sảnh để tạo hoặc chọn phòng khác."
                    open={room?.status === 'closed' && !dismissed}
                    onOpenChange={(open) => {
                        if (!open) setDismissed(true);
                    }}
                    footer={
                        <Button onClick={() => router.visit(roomsIndex.url())}>
                            Về sảnh
                        </Button>
                    }
                />
            </section>
        </ArcadeLayout>
    );
}
