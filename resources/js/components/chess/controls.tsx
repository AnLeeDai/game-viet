import {
    ArrowLeftRight,
    Bot,
    Copy,
    Flag,
    Globe2,
    LockKeyhole,
    LogOut,
    RotateCcw,
    UsersRound,
} from 'lucide-react';
import { useEffect, useState } from 'react';
import { Button, Card, Modal, ModalClose, Stack, Text } from '@/components';
import {
    coinAmount,
    StakeInput,
    useStakeLimit,
    validateStake,
} from '@/components/vietcoin';
import { xiangqiColors, XiangqiPiece } from '@/components/xiangqi/piece';
import { ChessPiece } from './board';
import { useForm, Controller } from 'react-hook-form';
import type { GraphicsPreferences } from './graphics-preferences';
import { colorNames, pieceNames } from './types';
import type {
    BoardVariant,
    Color,
    Game,
    PieceKind,
    RematchAction,
    Room,
    RoomStatus,
    Selection,
} from './types';

const chessOutcomeReasons = {
    checkmate: 'Chiếu hết',
    stalemate: 'Hòa do hết nước đi',
    material: 'Hòa do thiếu quân',
    fifty_move: 'Hòa theo luật 50 nước',
    repetition: 'Hòa do lặp thế ba lần',
    perpetual_check: 'Thua do chiếu lặp',
    resigned: 'Đầu hàng',
};

export function boardOutcomeReason(
    status: Exclude<Game['status'], 'playing'>,
    variant: BoardVariant,
) {
    return variant === 'xiangqi' && status === 'stalemate'
        ? 'Hết nước đi'
        : chessOutcomeReasons[status];
}

export function MatchStatus({
    game,
    pending,
    roomStatus,
    connectionLost,
    variant,
    awaitingStart,
}: {
    game: Game;
    awaitingStart?: boolean;
    pending: boolean;
    roomStatus?: RoomStatus;
    connectionLost?: boolean;
    variant: BoardVariant;
}) {
    const colors = variant === 'xiangqi' ? xiangqiColors : colorNames;
    let title =
        game.mode === 'computer'
            ? 'Đến lượt bạn'
            : `Lượt quân ${colors[game.turn].toLowerCase()}`;
    let description = game.check
        ? `${variant === 'xiangqi' ? 'Tướng' : 'Vua'} ${colors[game.turn].toLowerCase()} đang bị chiếu.`
        : 'Chọn quân cờ để xem các ô có thể đi.';

    if (roomStatus === 'closed') {
        title = 'Phòng đã đóng';
        description = 'Quay về sảnh để chọn phòng khác.';
    } else if (connectionLost) {
        title = 'Đang kết nối lại';
        description = 'Bàn cờ sẽ tự cập nhật khi có kết nối.';
    } else if (roomStatus === 'waiting') {
        title = 'Đang chờ đối thủ';
        description = 'Gửi mã hoặc link mời để bắt đầu ván.';
    } else if (roomStatus === 'ready') {
        title = 'Cả hai hãy xác nhận sẵn sàng';
        description = 'Ván sẽ bắt đầu khi hai người cùng sẵn sàng.';
    } else if (game.status !== 'playing') {
        title = boardOutcomeReason(game.status, variant);
        description =
            game.winner === null
                ? 'Ván đấu kết thúc với tỷ số hòa.'
                : game.mode !== 'local'
                  ? game.winner === game.playerColor
                      ? 'Bạn thắng.'
                      : game.mode === 'computer'
                        ? `${game.bot?.name ?? 'Máy'} thắng.`
                        : 'Đối thủ thắng.'
                  : `Quân ${colors[game.winner].toLowerCase()} thắng.`;
    } else if (pending) {
        title =
            game.mode === 'computer'
                ? 'Đang xử lý lượt đi'
                : 'Đang kiểm tra nước đi';
        description =
            game.mode === 'computer'
                ? `${game.bot?.name ?? 'Máy'} đang tính nước đi.`
                : 'Đang cập nhật bàn cờ.';
    } else if (awaitingStart) {
        title = 'Chưa bắt đầu';
        description = 'Chọn chế độ và xác nhận mức cược để bắt đầu.';
    } else if (roomStatus === 'playing') {
        const yourTurn = game.turn === game.playerColor;
        title = yourTurn ? 'Đến lượt bạn' : 'Đến lượt đối thủ';
        if (!game.check && !yourTurn)
            description = 'Đang chờ nước đi của đối thủ.';
    }

    const showDetail = Boolean(
        game.check ||
        game.status !== 'playing' ||
        pending ||
        connectionLost ||
        (roomStatus && roomStatus !== 'playing'),
    );

    return (
        <div
            className="chess-status"
            role="status"
            data-detail={showDetail || undefined}
        >
            <span
                className="chess-status-dot"
                data-finished={
                    game.status !== 'playing' ||
                    roomStatus === 'closed' ||
                    undefined
                }
            />
            <div>
                <Text weight="bold">{title}</Text>
                <Text size="sm" tone="muted" className="chess-status-detail">
                    {description}
                </Text>
            </div>
        </div>
    );
}

export function PlayerRail({
    game,
    color,
    turn,
    pieces,
    roomStatus,
    variant,
}: {
    game: Game;
    color: Color;
    turn: Color;
    pieces: Game['pieces'];
    roomStatus?: RoomStatus;
    variant: BoardVariant;
}) {
    const PieceView = variant === 'xiangqi' ? XiangqiPiece : ChessPiece;
    const colors = variant === 'xiangqi' ? xiangqiColors : colorNames;
    const computer = game.mode === 'computer' && color !== game.playerColor;
    const name =
        game.mode === 'local'
            ? `Quân ${colors[color].toLowerCase()}`
            : computer
              ? (game.bot?.name ?? 'Máy')
              : color === game.playerColor
                ? 'Bạn'
                : roomStatus === 'waiting' || roomStatus === 'closed'
                  ? 'Ghế trống'
                  : 'Đối thủ';
    return (
        <div
            className="chess-player"
            data-active={
                (game.status === 'playing' &&
                    turn === color &&
                    (!roomStatus || roomStatus === 'playing')) ||
                undefined
            }
        >
            <span className="chess-player-icon">
                {computer ? (
                    <Bot size={19} aria-hidden="true" />
                ) : (
                    <PieceView piece={`${color}n`} />
                )}
            </span>
            <div className="chess-player-name">
                <Text weight="bold">{name}</Text>
                <Text size="sm" tone="muted">
                    {colors[color]} ·{' '}
                    {
                        Object.values(pieces).filter(
                            (piece) => piece?.[0] === color,
                        ).length
                    }{' '}
                    quân
                </Text>
            </div>
        </div>
    );
}

export function ResignButton({
    disabled,
    onResign,
}: {
    disabled: boolean;
    onResign: () => void;
}) {
    return (
        <Modal
            title="Đầu hàng ván này?"
            description="Đối thủ sẽ được tính thắng."
            trigger={
                <Button
                    variant="outline"
                    size="sm"
                    icon={Flag}
                    disabled={disabled}
                >
                    Đầu hàng
                </Button>
            }
            footer={
                <>
                    <ModalClose asChild>
                        <Button variant="outline">Tiếp tục chơi</Button>
                    </ModalClose>
                    <ModalClose asChild>
                        <Button variant="danger" icon={Flag} onClick={onResign}>
                            Đầu hàng
                        </Button>
                    </ModalClose>
                </>
            }
        />
    );
}

export function RoomControls({
    room,
    color,
    disabled,
    onFlip,
    onResign,
    onClose,
    onRematch,
    onReady,
    onLeave,
}: {
    room: Room;
    color: Color;
    disabled: boolean;
    onFlip?: () => void;
    onResign: () => void;
    onClose: () => void;
    onRematch: (action: RematchAction, stake?: number) => void;
    onReady: (ready: boolean) => void;
    onLeave: () => void;
}) {
    const [copyStatus, setCopyStatus] = useState('');
    const VisibilityIcon = room.public ? Globe2 : LockKeyhole;
    const waiting = room.status === 'waiting' || room.status === 'ready';

    async function copyInvite() {
        try {
            await navigator.clipboard.writeText(
                new URL(room.href, window.location.origin).href,
            );
            setCopyStatus('Đã sao chép link mời.');
        } catch {
            setCopyStatus('Chọn và sao chép mã phòng bên trên.');
        }
    }

    return (
        <Card title={room.name} padding="md">
            <Stack gap="sm">
                <Stack direction="row" justify="between">
                    <span className="chess-mode portal-inline-icon">
                        <VisibilityIcon size={15} aria-hidden="true" />
                        {room.public ? 'Công khai' : 'Riêng tư'}
                    </span>
                    <span
                        className="chess-room-code"
                        aria-label={`Mã phòng ${room.code}`}
                    >
                        {room.code}
                    </span>
                </Stack>
                <Text size="sm" tone="muted">
                    {room.stake > 0
                        ? `Mỗi người cược ${coinAmount(room.stake)}. Thắng nhận ${coinAmount(room.stake * 2)}.`
                        : 'Ván này không cược Vietcoin.'}
                </Text>
                {waiting && room.waitingUntil && (
                    <WaitingClock until={room.waitingUntil} />
                )}
                {room.status === 'waiting' && (
                    <>
                        <Button
                            variant="outline"
                            icon={Copy}
                            fullWidth
                            onClick={() => void copyInvite()}
                        >
                            Sao chép link mời
                        </Button>
                        {copyStatus && (
                            <div role="status">
                                <Text size="sm" tone="muted">
                                    {copyStatus}
                                </Text>
                            </div>
                        )}
                    </>
                )}
                {room.status === 'finished' && (
                    <RematchControls
                        offer={room.rematch}
                        currentStake={room.stake}
                        color={color}
                        disabled={disabled}
                        onAction={onRematch}
                    />
                )}
                {room.status === 'ready' && (
                    <Stack gap="sm">
                        <Stack direction="row" justify="between">
                            <Text size="sm" tone="muted">
                                Bạn
                            </Text>
                            <Text size="sm" weight="bold">
                                {room.ready[color]
                                    ? 'Sẵn sàng'
                                    : 'Chưa sẵn sàng'}
                            </Text>
                        </Stack>
                        <Stack direction="row" justify="between">
                            <Text size="sm" tone="muted">
                                Đối thủ
                            </Text>
                            <Text size="sm" weight="bold">
                                {room.ready[color === 'w' ? 'b' : 'w']
                                    ? 'Sẵn sàng'
                                    : 'Chưa sẵn sàng'}
                            </Text>
                        </Stack>
                        <Button
                            fullWidth
                            variant={room.ready[color] ? 'outline' : 'primary'}
                            disabled={disabled}
                            onClick={() => onReady(!room.ready[color])}
                        >
                            {room.ready[color] ? 'Hủy sẵn sàng' : 'Sẵn sàng'}
                        </Button>
                    </Stack>
                )}
                <div className={onFlip ? 'chess-settings-pair' : undefined}>
                    {onFlip && (
                        <Button
                            variant="outline"
                            size="sm"
                            icon={ArrowLeftRight}
                            onClick={onFlip}
                        >
                            Lật bàn
                        </Button>
                    )}
                    {room.status === 'waiting' ? (
                        <Button
                            variant="outline"
                            size="sm"
                            disabled={disabled}
                            onClick={onClose}
                        >
                            Đóng phòng
                        </Button>
                    ) : room.status === 'playing' ? (
                        <ResignButton disabled={disabled} onResign={onResign} />
                    ) : null}
                </div>
                {room.status === 'playing' && room.stake > 0 ? (
                    <Modal
                        title="Rời ván đang cược?"
                        description="Rời ván khi đối thủ còn trong phòng được tính là đầu hàng."
                        trigger={
                            <Button
                                size="sm"
                                variant="ghost"
                                fullWidth
                                icon={UsersRound}
                            >
                                Về sảnh
                            </Button>
                        }
                        footer={
                            <ModalClose asChild>
                                <Button variant="danger" onClick={onLeave}>
                                    Rời ván
                                </Button>
                            </ModalClose>
                        }
                    />
                ) : (
                    <Button
                        size="sm"
                        variant="ghost"
                        fullWidth
                        icon={room.status === 'finished' ? LogOut : UsersRound}
                        onClick={onLeave}
                    >
                        {room.status === 'finished' ? 'Thoát' : 'Về sảnh'}
                    </Button>
                )}
            </Stack>
        </Card>
    );
}

function WaitingClock({ until }: { until: string }) {
    const [remaining, setRemaining] = useState<number>();
    useEffect(() => {
        const update = () =>
            setRemaining(
                Math.max(0, Math.ceil((Date.parse(until) - Date.now()) / 1000)),
            );
        update();
        const timer = window.setInterval(update, 1000);
        return () => window.clearInterval(timer);
    }, [until]);
    if (remaining === undefined) return null;
    const time = [Math.floor(remaining / 60), remaining % 60]
        .map((value) => String(value).padStart(2, '0'))
        .join(':');

    return (
        <Stack direction="row" justify="between">
            <Text size="sm" tone="muted">
                Thời gian chờ còn lại
            </Text>
            <Text size="sm" weight="bold" role="timer">
                {time}
            </Text>
        </Stack>
    );
}

export function ReplayControls({
    room,
    color,
    disabled,
    onRematch,
    onPlay,
}: {
    room?: Room;
    color: Color;
    disabled: boolean;
    onRematch: (action: RematchAction, stake?: number) => void;
    onPlay: () => void;
}) {
    return room ? (
        <RematchControls
            offer={room.rematch}
            currentStake={room.stake}
            color={color}
            disabled={disabled}
            onAction={onRematch}
        />
    ) : (
        <Button icon={RotateCcw} fullWidth disabled={disabled} onClick={onPlay}>
            Chơi lại
        </Button>
    );
}

function RematchControls({
    offer,
    color,
    disabled,
    onAction,
    currentStake,
}: {
    currentStake: number;
    offer: Room['rematch'];
    color: Color;
    disabled: boolean;
    onAction: (action: RematchAction, stake?: number) => void;
}) {
    const limit = useStakeLimit();
    const form = useForm({
        defaultValues: { stake: String(Math.min(currentStake, limit)) },
    });
    const mine = offer?.by === color;
    const offerStake = offer?.stake ?? currentStake;
    if (offer?.status === 'pending') {
        return mine ? (
            <Stack gap="xs">
                <Text size="sm" tone="muted" role="status">
                    Đã gửi lời mời. Đang chờ đối thủ.
                </Text>
                <Button
                    size="sm"
                    variant="outline"
                    disabled={disabled}
                    onClick={() => onAction('cancel')}
                >
                    Hủy lời mời
                </Button>
            </Stack>
        ) : (
            <Stack gap="sm">
                <Text weight="bold" role="status">
                    Đối thủ mời bạn đánh lại.
                </Text>
                <Text size="sm" tone="muted">
                    {offerStake === 0
                        ? 'Không cược Vietcoin.'
                        : `Mỗi người cược ${coinAmount(offerStake)}.`}
                </Text>
                <Stack direction="row" gap="xs">
                    <Button
                        size="sm"
                        icon={RotateCcw}
                        disabled={disabled || offerStake > limit}
                        onClick={() => onAction('accept')}
                    >
                        Đồng ý đánh lại
                    </Button>
                    <Button
                        size="sm"
                        variant="outline"
                        disabled={disabled}
                        onClick={() => onAction('decline')}
                    >
                        Từ chối
                    </Button>
                </Stack>
            </Stack>
        );
    }

    return (
        <Stack gap="xs">
            {mine && offer?.status === 'declined' && (
                <Text size="sm" tone="muted" role="status">
                    Đối thủ đã từ chối lời mời.
                </Text>
            )}
            <Modal
                title="Mời đánh lại"
                description="Đối thủ sẽ thấy mức cược này trước khi đồng ý."
                trigger={
                    <Button icon={RotateCcw} fullWidth disabled={disabled}>
                        Mời đánh lại
                    </Button>
                }
                footer={
                    <Button
                        disabled={disabled}
                        onClick={() =>
                            void form.handleSubmit(({ stake }) =>
                                onAction('offer', Number(stake)),
                            )()
                        }
                    >
                        Gửi lời mời
                    </Button>
                }
            >
                <Controller
                    control={form.control}
                    name="stake"
                    rules={{ validate: (value) => validateStake(value, limit) }}
                    render={({ field, fieldState }) => (
                        <StakeInput
                            value={field.value}
                            onChange={field.onChange}
                            error={fieldState.error?.message}
                            disabled={disabled}
                        />
                    )}
                />
            </Modal>
        </Stack>
    );
}

export function PromotionPicker({
    choices,
    color,
    pieces,
    onClose,
    onChoose,
}: {
    choices: Selection[];
    color: Color;
    pieces: GraphicsPreferences['pieces'];
    onClose: () => void;
    onChoose: (move: Selection) => void;
}) {
    return (
        <Modal
            title="Phong cấp tốt"
            size="sm"
            open={choices.length > 0}
            onOpenChange={(open) => {
                if (!open) onClose();
            }}
        >
            <div className="chess-promotions" data-pieces={pieces}>
                {choices.map((choice) => (
                    <Button
                        key={choice.promotion}
                        variant="outline"
                        onClick={() => onChoose(choice)}
                    >
                        <ChessPiece
                            piece={`${color}${choice.promotion as PieceKind}`}
                        />
                        {pieceNames[choice.promotion as PieceKind]}
                    </Button>
                ))}
            </div>
        </Modal>
    );
}
