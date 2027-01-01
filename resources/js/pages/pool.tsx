import { GameMenu } from '@/components/arcade/game-menu';
import { RotatePhone, useTableScreen } from '@/components/arcade/phone-table';
import {
    Bot,
    CircleHelp,
    Crosshair,
    ScanLine,
    UsersRound,
    Volume2,
    VolumeX,
} from 'lucide-react';
import { useEffect, useState } from 'react';
import { Button, Card, Modal, Slider, Stack, Text } from '@/components';
import {
    MatchTools,
    MatchSetup,
    SoloControls,
} from '@/components/arcade/match-setup';
import { ArcadeLayout } from '@/components/arcade-layout';
import {
    ReplayControls,
    ResignButton,
    RoomControls,
} from '@/components/chess/controls';
import { GraphicsControls } from '@/components/chess/graphics-controls';
import { useGameGraphics } from '@/components/chess/graphics-preferences';
import type { GraphicsPreferences } from '@/components/chess/graphics-preferences';
import type { Color, RematchAction } from '@/components/chess/types';
import { FormError } from '@/components/form-error';
import { GameResultDialog } from '@/components/game-result-dialog';
import type { GameResult } from '@/components/game-result-dialog';
import { AnimatedPoolTable } from '@/components/pool/animated-table';
import {
    playPoolResult,
    preloadPoolAudio,
    stopPoolAudio,
    unlockPoolAudio,
} from '@/components/pool/audio';
import { PoolBall } from '@/components/pool/table';
import type {
    Group,
    Motion,
    Point,
    PoolGame,
    ShotAim,
} from '@/components/pool/types';
import { foulNames } from '@/components/pool/types';
import type { PoolProps } from '@/components/pool/use-match';
import { usePoolMatch } from '@/components/pool/use-match';
import { VietcoinMatchNotice } from '@/components/vietcoin';
import { index as roomsIndex } from '@/routes/games/pool/rooms';

const groupNames: Record<Group, string> = {
    solid: 'Bi trơn',
    stripe: 'Bi sọc',
};
const groupBalls = {
    solid: [1, 2, 3, 4, 5, 6, 7],
    stripe: [9, 10, 11, 12, 13, 14, 15],
};

const poolOutcomeReasons = {
    resigned: 'Ván kết thúc do đầu hàng.',
    eight: 'Bi số 8 vào lỗ hợp lệ.',
    earlyEight: 'Bi số 8 vào lỗ trong cú đánh không hợp lệ.',
} as const;

function playerName(game: PoolGame, seat: Color) {
    if (game.mode === 'local')
        return seat === 'w' ? 'Người chơi 1' : 'Người chơi 2';
    if (game.playerColor === seat) return 'Bạn';
    return game.mode === 'computer' ? (game.bot?.name ?? 'Máy') : 'Đối thủ';
}

function Scoreboard({ game, playing }: { game: PoolGame; playing: boolean }) {
    return (
        <div className="pool-score">
            {(['w', 'b'] as const).map((seat) => {
                const group = game.groups[seat];
                const remaining = group
                    ? groupBalls[group].filter((number) =>
                          game.balls.some((ball) => ball[0] === number),
                      )
                    : [];
                const active = game.turn === seat && playing && !game.winner;
                const Icon =
                    game.mode === 'computer' && game.playerColor !== seat
                        ? Bot
                        : UsersRound;
                return (
                    <div
                        className="pool-player"
                        key={seat}
                        data-active={active || undefined}
                    >
                        <span className="pool-player-icon">
                            <Icon size={18} aria-hidden="true" />
                        </span>
                        <div className="pool-player-label">
                            <Text weight="bold">{playerName(game, seat)}</Text>
                            <Text size="sm" tone="muted">
                                {group ? groupNames[group] : 'Chưa chia nhóm'}
                            </Text>
                        </div>
                        {group && (
                            <div
                                className="pool-score-balls"
                                aria-label={`Còn ${remaining.length} bi nhóm`}
                            >
                                {(remaining.length ? remaining : [8]).map(
                                    (number) => (
                                        <PoolBall
                                            key={number}
                                            number={number}
                                        />
                                    ),
                                )}
                            </div>
                        )}
                    </div>
                );
            })}
        </div>
    );
}

function Station({
    game,
    motion,
    disabled,
    sound,
    graphics,
    onFinish,
    onShot,
}: {
    game: PoolGame;
    motion: Motion | null;
    disabled: boolean;
    sound: boolean;
    graphics: GraphicsPreferences;
    onFinish: () => void;
    onShot: (shot: ShotAim & { x?: number; y?: number }) => void;
}) {
    const [angle, setAngle] = useState(0);
    const [power, setPower] = useState(game.breaking ? 100 : 58);
    const [position, setPosition] = useState(game.placement);
    const [placed, setPlaced] = useState(false);
    const [version, setVersion] = useState(game.version);
    if (version !== game.version) {
        setVersion(game.version);
        setAngle(0);
        setPower(game.breaking ? 100 : 58);
        setPosition(game.placement);
        setPlaced(false);
    }
    const playable = game.canShoot && !disabled && !motion;
    const placing = playable && Boolean(position && !placed);

    function aim([x, y]: Point) {
        const cue =
            position ?? game.balls.find((ball) => ball[0] === 0)?.slice(1);
        if (!cue || Math.hypot(x - cue[0], y - cue[1]) < 2) return;
        const degrees = (Math.atan2(y - cue[1], x - cue[0]) * 180) / Math.PI;
        setAngle(Math.round(degrees * 10) / 10);
    }

    function shoot(shot: ShotAim) {
        if (!playable || placing) return;
        onShot({ ...shot, x: position?.[0], y: position?.[1] });
    }

    return (
        <>
            <AnimatedPoolTable
                balls={game.balls}
                angle={angle}
                power={power}
                aiming={playable}
                placement={playable ? position : null}
                placing={placing}
                motion={motion}
                sound={sound}

                graphics={graphics}
                onFinish={onFinish}
                onAim={aim}
                onPullShot={shoot}
                onPlace={(point) => {
                    setPosition(point);
                    setPlaced(true);
                }}
            />
            {game.canShoot && (
                <Card padding="md" className="pool-shot-panel">
                    <div className="pool-controls">
                        {placing && position ? (
                            <>
                                <Slider
                                    label="Vị trí ngang"
                                    min={11}
                                    max={989}
                                    value={position[0]}
                                    onChange={(event) =>
                                        setPosition([
                                            event.currentTarget.valueAsNumber,
                                            position[1],
                                        ])
                                    }
                                />
                                <Slider
                                    label="Vị trí dọc"
                                    min={11}
                                    max={489}
                                    value={position[1]}
                                    onChange={(event) =>
                                        setPosition([
                                            position[0],
                                            event.currentTarget.valueAsNumber,
                                        ])
                                    }
                                />
                                <Button
                                    icon={ScanLine}
                                    onClick={() => setPlaced(true)}
                                >
                                    Đặt bi cái
                                </Button>
                            </>
                        ) : (
                            <>
                                <Slider
                                    label="Góc ngắm"
                                    min={-180}
                                    max={180}
                                    step={0.1}
                                    value={angle}
                                    disabled={!playable}
                                    formatValue={(value) => `${value}°`}
                                    onChange={(event) =>
                                        setAngle(
                                            event.currentTarget.valueAsNumber,
                                        )
                                    }
                                />
                                <Slider
                                    label="Lực đánh"
                                    min={1}
                                    max={100}
                                    value={power}
                                    disabled={!playable}
                                    formatValue={(value) => `${value}%`}
                                    onChange={(event) =>
                                        setPower(
                                            event.currentTarget.valueAsNumber,
                                        )
                                    }
                                />
                                <Button
                                    icon={Crosshair}
                                    disabled={!playable}
                                    onClick={() => shoot({ angle, power })}
                                >
                                    {game.breaking ? 'Phá bi' : 'Đánh bi'}
                                </Button>
                            </>
                        )}
                    </div>
                    {playable && (
                        <div className="pool-control-hint">
                            <Text size="sm" tone="muted">
                                {placing
                                    ? 'Chạm hoặc kéo bi cái tới vị trí muốn đặt.'
                                    : 'Giữ trên bàn, kéo ngược hướng muốn đánh rồi thả. Chạm nhẹ để ngắm.'}
                            </Text>
                            {position && placed && (
                                <Button
                                    size="sm"
                                    variant="ghost"
                                    icon={ScanLine}
                                    onClick={() => setPlaced(false)}
                                >
                                    Đổi vị trí bi cái
                                </Button>
                            )}
                        </div>
                    )}
                </Card>
            )}
        </>
    );
}

function Rules() {
    return (
        <Modal
            title="Luật bi-a 8 bóng"
            trigger={
                <Button
                    variant="outline"
                    size="sm"
                    icon={CircleHelp}
                    aria-label="Luật chơi"
                    title="Luật chơi"
                    iconOnly
                />
            }
        >
            <ol className="pool-rules">
                <li>
                    Phá rack bằng cú đưa ít nhất bốn bi mục tiêu chạm băng hoặc
                    một bi vào lỗ. Bi số 8 vào ở lượt phá được đặt lại trên bàn.
                </li>
                <li>
                    Cú vào bi hợp lệ đầu tiên sau lượt phá xác định nhóm của
                    bạn. Đánh trúng nhóm mình trước và vào bi nhóm mình để giữ
                    lượt.
                </li>
                <li>
                    Sau khi chạm bi, cần có bi vào lỗ hoặc chạm băng. Khi phạm
                    lỗi, đối thủ được chọn vị trí đặt bi cái.
                </li>
                <li>
                    Dọn hết nhóm của bạn rồi đưa bi số 8 vào lỗ bất kỳ để thắng.
                    Bạn thua nếu đưa bi số 8 vào quá sớm hoặc phạm lỗi trong cú
                    vào bi số 8.
                </li>
            </ol>
        </Modal>
    );
}

export default function Pool(props: PoolProps) {
    const [sound, setSound] = useState(true);
    const screen = useTableScreen();
    const portrait = screen === 'portrait';
    const [dismissed, setDismissed] = useState(false);
    const match = usePoolMatch(props, sound);
    const { game, room, motion, pending, unavailable, message, vietcoin } =
        match;
    const graphics = useGameGraphics('pool');
    const [setupOpen, setSetupOpen] = useState(vietcoin.awaitingStart);
    const activeStake =
        vietcoin.wager?.status === 'held' ? vietcoin.wager.stake : 0;
    const replacing = (game.version > 0 || activeStake > 0) && !game.winner;
    const disabled = Boolean(pending || motion || unavailable || match.exiting);
    const playing = room
        ? room.status === 'playing'
        : !vietcoin.awaitingStart && game.status === 'playing';

    useEffect(() => {
        if (!sound) return;
        preloadPoolAudio();
        document.addEventListener('pointerdown', unlockPoolAudio);
        document.addEventListener('keydown', unlockPoolAudio);
        window.addEventListener('pagehide', stopPoolAudio);
        return () => {
            document.removeEventListener('pointerdown', unlockPoolAudio);
            document.removeEventListener('keydown', unlockPoolAudio);
            window.removeEventListener('pagehide', stopPoolAudio);
            stopPoolAudio();
        };
    }, [sound]);

    let status =
        game.mode !== 'local' && game.turn === game.playerColor
            ? 'Đến lượt bạn'
            : `Đến lượt ${playerName(game, game.turn)}`;
    if (vietcoin.awaitingStart) status = 'Chưa bắt đầu';
    if (room?.status === 'waiting') status = 'Đang chờ đối thủ';
    if (room?.status === 'ready') status = 'Cả hai hãy xác nhận sẵn sàng';
    if (room?.status === 'closed') status = 'Phòng đã đóng';
    if (game.winner && room?.status !== 'closed')
        status = `${playerName(game, game.winner)} thắng`;
    if (pending === 'shot' || motion) status = 'Cú đánh đang diễn ra';
    if (pending === 'computer' && !motion)
        status = `${game.bot?.name ?? 'Máy'} đang chọn cú đánh`;

    const result: GameResult | null =
        !motion &&
        !pending &&
        game.winner &&
        game.reason &&
        (!room || room.status === 'finished')
            ? {
                  id: game.id,
                  outcome:
                      game.mode === 'local' || game.winner === game.playerColor
                          ? 'win'
                          : 'loss',
                  reason: poolOutcomeReasons[game.reason],
                  winnerName:
                      game.mode === 'local'
                          ? playerName(game, game.winner)
                          : undefined,
              }
            : null;

    function rematch(action: RematchAction, stake?: number) {
        void match.request('rematch', {
            action,
            offer: room?.rematch?.id,
            stake,
        });
    }
    const resign = () => void match.request('resign');

    const compact =
        screen !== 'desktop' &&
        (playing || Boolean(motion) || Boolean(game.winner)) &&
        !unavailable;
    const [viewedResult, setViewedResult] = useState<string>();
    const replay =
        result && !setupOpen ? (
            <ReplayControls
                key={game.id}
                room={room}
                color={game.playerColor}
                disabled={disabled || match.connectionLost}
                onRematch={rematch}
                onPlay={() => {
                    if (vietcoin.wager?.stake) {
                        match.clearMessage();
                        setViewedResult(game.id);
                        setSetupOpen(true);
                    } else {
                        void match.request('start', {
                            mode: game.mode,
                            color: game.playerColor,
                            stake: 0,
                        });
                    }
                }}
            />
        ) : null;
    const waiting = room?.status === 'waiting' || room?.status === 'ready';
    const invited =
        room?.rematch?.status === 'pending' &&
        room.rematch.by !== game.playerColor;
    const notice = message || unavailable || match.connectionLost;
    const header = (
        <MatchTools roomsHref={roomsIndex.url()} online={Boolean(room)}>
            <Rules />
            <GraphicsControls game="pool" graphics={graphics} />
            <Button
                size="sm"
                variant="outline"
                iconOnly
                icon={sound ? Volume2 : VolumeX}
                aria-label={sound ? 'Tắt âm thanh' : 'Bật âm thanh'}
                aria-pressed={sound}
                onClick={() => {
                    if (!sound) unlockPoolAudio();
                    setSound(!sound);
                }}
            />
        </MatchTools>
    );
    const notices = (
        <>
            <VietcoinMatchNotice
                wager={vietcoin.wager}
                guestReward={motion ? null : vietcoin.guestReward}
            />
            {unavailable && <FormError message={unavailable} />}
            {match.connectionLost && !unavailable && (
                <FormError message="Mất kết nối với phòng. Đang tự kết nối lại." />
            )}
            {message && (
                <Stack gap="xs">
                    <FormError message={message} />
                    {game.computerTurn && (
                        <Button
                            variant="outline"
                            onClick={() => void match.request('computer')}
                        >
                            Thử lại lượt máy
                        </Button>
                    )}
                </Stack>
            )}
        </>
    );
    const sidebar = (
        <aside className="pool-sidebar">
            {room ? (
                <RoomControls
                    room={room}
                    color={game.playerColor}
                    disabled={disabled}
                    onResign={resign}
                    onClose={() => void match.request('close')}
                    onRematch={rematch}
                    onReady={(ready) => void match.request('ready', { ready })}
                    onLeave={() => void match.leave()}
                />
            ) : (
                <SoloControls
                    disabled={disabled}
                    awaitingStart={vietcoin.awaitingStart}
                    onExit={result ? match.leave : undefined}
                    onSetup={() => {
                        match.clearMessage();
                        setSetupOpen(true);
                    }}
                >
                    {!result && (
                        <ResignButton
                            disabled={
                                disabled ||
                                vietcoin.awaitingStart ||
                                Boolean(game.winner)
                            }
                            onResign={resign}
                        />
                    )}
                </SoloControls>
            )}
        </aside>
    );
    const rotate =
        portrait &&
        !unavailable &&
        room?.status !== 'closed' &&
        (!result || viewedResult === game.id || setupOpen);
    const menu = !rotate && !setupOpen && (
        <GameMenu
            name="Bi-a 8 bóng"
            mode={room ? 'online' : game.mode}
            compact={compact}
            stake={room?.stake ?? activeStake}
            playing={playing && !unavailable}
            busy={Boolean(pending || match.exiting)}
            onBack={match.leave}
            tools={header}
            key={[
                game.id,
                room?.status,
                !!result,
                viewedResult,
                invited,
                !!notice,
            ].join(':')}
            prompt={
                notice
                    ? 'Kiểm tra'
                    : waiting
                      ? 'Phòng chờ'
                      : invited
                        ? 'Đấu lại'
                        : undefined
            }
            openOnEntry={waiting || (!!notice && !result)}
        >
            {notices}
            {sidebar}
        </GameMenu>
    );
    return (
        <ArcadeLayout
            phoneTable={compact}
            title={room ? `${room.name} · Bi-a 8 bóng` : 'Bi-a 8 bóng'}
            activePage="games"
            boardPage
        >
            <section className="pool-page" aria-label="Bi-a 8 bóng">
                {!compact && menu}
                <div
                    className="pool-layout"
                    data-waiting={
                        room?.status === 'waiting' ||
                        room?.status === 'ready' ||
                        undefined
                    }
                >
                    <div className="pool-main">
                        {compact && menu}
                        <Scoreboard game={game} playing={playing && !motion} />
                        <div className="pool-status" role="status">
                            <span
                                className="pool-status-dot"
                                data-playing={playing || undefined}
                            />
                            <div>
                                <Text weight="bold">{status}</Text>
                                {!motion && game.winner && game.reason && (
                                    <Text size="sm" tone="muted">
                                        {poolOutcomeReasons[game.reason]}
                                    </Text>
                                )}
                                {!motion &&
                                    !game.winner &&
                                    playing &&
                                    game.last?.foul && (
                                        <Text size="sm" tone="muted">
                                            {foulNames[game.last.foul]} Đối thủ
                                            được đặt lại bi cái.
                                        </Text>
                                    )}
                                {!motion && playing && !game.last && (
                                    <Text
                                        size="sm"
                                        tone="muted"
                                        className="pool-break-hint"
                                    >
                                        {compact && game.canShoot
                                            ? 'Kéo ngược rồi thả để phá bi.'
                                            : 'Phá bi để bắt đầu ván.'}
                                    </Text>
                                )}
                            </div>
                        </div>
                        {viewedResult === game.id && replay && (
                            <div className="pool-replay">{replay}</div>
                        )}
                        <Station
                            key={game.id}
                            game={game}
                            motion={motion}
                            sound={sound}

                            graphics={graphics}
                            disabled={
                                disabled || portrait || vietcoin.awaitingStart
                            }
                            onFinish={match.finishMotion}
                            onShot={(shot) => void match.request('shot', shot)}
                        />
                    </div>
                </div>
            </section>
            {rotate && (
                <RotatePhone
                    name="Bi-a 8 bóng"
                    live={playing}
                    online={Boolean(room)}
                    busy={Boolean(pending || match.exiting)}
                    onLeave={() => void match.leave()}
                />
            )}
            <GameResultDialog
                onDismiss={() => setViewedResult(game.id)}
                result={viewedResult === game.id ? null : result}
                replay={
                    replay && (
                        <>
                            <FormError message={message} />
                            {replay}
                        </>
                    )
                }
                onExit={match.leave}
                exiting={match.exiting}
                wager={vietcoin.wager}
                guestReward={vietcoin.guestReward}
                onSound={(outcome) => {
                    if (sound) playPoolResult(outcome);
                }}
            />
            {!room && setupOpen && (
                <MatchSetup
                    name="Bi-a 8 bóng"
                    open={!portrait && setupOpen}
                    busy={pending === 'start'}
                    error={message}
                    initialMode={game.mode === 'local' ? 'local' : 'computer'}
                    initialStake={result ? vietcoin.wager?.stake : undefined}
                    initialColor={game.playerColor}
                    seat={{
                        label: 'Quyền phá bi',
                        red: 'Bạn phá bi',
                        black: 'Máy phá bi',
                    }}
                    roomsHref={roomsIndex.url()}
                    replacing={replacing}
                    activeStake={activeStake}
                    onBack={vietcoin.awaitingStart ? match.leave : undefined}
                    onClose={() => setSetupOpen(false)}
                    onStart={(settings) =>
                        void match.request('start', settings).then((ok) => {
                            if (ok) setSetupOpen(false);
                        })
                    }
                />
            )}
            <Modal
                title="Đã hết 30 phút chờ"
                description="Bạn có thể về sảnh để tạo hoặc chọn phòng khác."
                size="sm"
                open={Boolean(room?.timedOut && !dismissed)}
                onOpenChange={(open) => {
                    if (!open) setDismissed(true);
                }}
                footer={
                    <Button
                        icon={UsersRound}
                        onClick={() => void match.leave()}
                    >
                        Về sảnh
                    </Button>
                }
            />
        </ArcadeLayout>
    );
}
