import { Link, usePage } from '@inertiajs/react';
import {
    ArrowLeft,
    Bot,
    Globe2,
    LogIn,
    LogOut,
    Play,
    RotateCcw,
    UsersRound,
} from 'lucide-react';
import { useId } from 'react';
import { Controller, useForm } from 'react-hook-form';
import { Button, Card, Modal, Select, Stack, Text } from '@/components';
import { GameArt } from '@/components/arcade/game-art';
import type { Color, Mode } from '@/components/chess/types';
import { FormError } from '@/components/form-error';
import {
    coinAmount,
    GameBalance,
    StakeInput,
    useStakeLimit,
    validateStake,
} from '@/components/vietcoin';

type ModeChoice = Mode | 'online';

const modes = [
    { value: 'computer', label: 'Đấu máy', icon: Bot },
    { value: 'local', label: 'Hai người', icon: UsersRound },
    { value: 'online', label: 'Online', icon: Globe2 },
] as const;

export function MatchSetup({
    open,
    busy,
    error,
    name,
    initialMode,
    initialColor,
    initialStake,
    seat,
    allowLocal = true,
    phom = false,
    reserveMultiplier = 1,
    roomsHref,
    replacing,
    activeStake,
    onClose,
    onBack,
    onStart,
}: {
    open: boolean;
    busy: boolean;
    error?: string;
    name: string;
    initialMode: Mode;
    initialColor: Color;
    initialStake?: number;
    phom?: boolean;
    reserveMultiplier?: number;
    seat?: { label: string; red: string; black: string };
    allowLocal?: boolean;
    roomsHref: string;
    replacing: boolean;
    activeStake: number;
    onClose: () => void;
    onBack?: () => void;
    onStart: (settings: { mode: Mode; color: Color; stake: number }) => void;
}) {
    const formId = useId();
    const {
        auth: { user },
        vietcoinBalance,
    } = usePage().props;
    const limit = useStakeLimit(reserveMultiplier);
    const form = useForm<{
        mode: ModeChoice;
        color: Color;
        stake: string;
    }>({
        defaultValues: {
            mode: initialMode,
            color: initialColor,
            stake: initialStake?.toString() ?? '',
        },
    });
    const mode = form.watch('mode');
    const canStake = Boolean(user && mode === 'computer');
    const online = mode === 'online';

    const wager = Number(form.watch('stake'));
    const start = online ? (
        <Button asChild icon={user ? Globe2 : LogIn}>
            <Link href={roomsHref}>
                {user ? 'Vào sảnh' : 'Đăng nhập để chơi'}
            </Link>
        </Button>
    ) : (
        <Button type="submit" form={formId} icon={Play} loading={busy}>
            Bắt đầu ván
        </Button>
    );
    const fields = (
        <form
            id={formId}
            noValidate
            onSubmit={form.handleSubmit((choice) => {
                if (choice.mode === 'online' || busy) return;
                onStart({
                    mode: choice.mode,
                    color: choice.mode === 'local' ? 'w' : choice.color,
                    stake: canStake ? Number(choice.stake) : 0,
                });
            })}
        >
            <div className="game-setup-fields">
                <Stack gap="md">
                    {!onBack && <GameBalance />}
                    <div
                        className="arcade-mode-picker"
                        role="group"
                        aria-label="Chế độ chơi"
                    >
                        {modes
                            .filter(
                                (item) => allowLocal || item.value !== 'local',
                            )
                            .map((item) => (
                                <Button
                                    key={item.value}
                                    type="button"
                                    icon={item.icon}
                                    variant={
                                        mode === item.value
                                            ? 'secondary'
                                            : 'outline'
                                    }
                                    aria-pressed={mode === item.value}
                                    disabled={busy}
                                    onClick={() => {
                                        form.setValue('mode', item.value);
                                        form.clearErrors('stake');
                                    }}
                                >
                                    {item.label}
                                </Button>
                            ))}
                    </div>
                    {mode === 'computer' && seat && (
                        <Controller
                            control={form.control}
                            name="color"
                            render={({ field }) => (
                                <Select
                                    label={seat.label}
                                    value={field.value}
                                    disabled={busy}
                                    options={[
                                        { value: 'w', label: seat.red },
                                        { value: 'b', label: seat.black },
                                    ]}
                                    onValueChange={(color) =>
                                        field.onChange(color as Color)
                                    }
                                />
                            )}
                        />
                    )}
                </Stack>
                <Stack gap="md">
                    {canStake ? (
                        <Controller
                            control={form.control}
                            name="stake"
                            rules={{
                                validate: (value) =>
                                    !canStake || validateStake(value, limit),
                            }}
                            render={({ field, fieldState }) => (
                                <StakeInput
                                    showBalance={false}
                                    value={field.value}
                                    reserveMultiplier={reserveMultiplier}
                                    onChange={field.onChange}
                                    disabled={busy}
                                    error={fieldState.error?.message}
                                />
                            )}
                        />
                    ) : (
                        <Text size="sm" tone="muted">
                            {online
                                ? 'Chọn mức cược khi tạo phòng hoặc xác nhận khi vào phòng.'
                                : mode === 'local'
                                  ? 'Hai người chung máy chơi với mức cược 0 Vietcoin.'
                                  : 'Khách chơi với mức cược 0 Vietcoin.'}
                        </Text>
                    )}
                    {canStake && wager > 0 && wager <= limit && (
                        <Text size="sm" tone="muted">
                            Mỗi máy vào bàn với 5 cọc. Máy không đủ cọc sẽ được
                            thay ở ván sau.
                        </Text>
                    )}
                    {name === 'Poker' && !online && (
                        <Text size="sm" tone="muted">
                            {canStake && wager > 0
                                ? 'Cược nhỏ ' +
                                  coinAmount(Math.ceil(wager / 2)) +
                                  ' · Cược lớn ' +
                                  coinAmount(wager) +
                                  '. Chỉ hai ghế đặt cược trước. Có thể tất tay với số dư khả dụng.'
                                : 'Chơi thử với 100 điểm mỗi người. Cược nhỏ 5 điểm, cược lớn 10 điểm.'}
                        </Text>
                    )}
                    {canStake && phom && (
                        <Text size="sm" tone="muted">
                            Chia bài không trừ tiền. Ăn lá thứ 1, 2, 3 nhận ngay
                            1, 2, 3 cọc. Ăn chốt thêm 1 cọc. Cuối ván tính hạng
                            và phạt theo số dư khả dụng.
                        </Text>
                    )}
                    {canStake &&
                        !phom &&
                        name !== 'Poker' &&
                        vietcoinBalance != null &&
                        wager > 0 &&
                        wager <= limit && (
                            <div className="stake-breakdown" role="status">
                                <span>
                                    Giữ trước{' '}
                                    <strong>
                                        {coinAmount(wager * reserveMultiplier)}
                                    </strong>
                                </span>
                                <span>
                                    Ví còn{' '}
                                    <strong>
                                        {coinAmount(
                                            vietcoinBalance -
                                                wager * reserveMultiplier,
                                        )}
                                    </strong>
                                </span>
                            </div>
                        )}
                    {replacing && (
                        <Text size="sm" tone="muted">
                            {name === 'Poker' && activeStake > 0
                                ? 'Rời bàn sẽ bỏ bài. Nếu đã tất tay, bạn vẫn được so bài khi ván kết thúc.'
                                : phom && activeStake > 0
                                  ? 'Bắt đầu ván mới sẽ tính ván hiện tại là bỏ ván. Tiền phạt tính theo kết quả ván và số dư khả dụng.'
                                  : activeStake > 0
                                    ? `Bắt đầu ván mới sẽ kết thúc ván hiện tại và mất ${coinAmount(activeStake)} đang cược.`
                                    : 'Bắt đầu ván mới sẽ kết thúc ván hiện tại.'}
                        </Text>
                    )}
                    <FormError message={error} />
                </Stack>
            </div>
        </form>
    );
    if (onBack) {
        if (!open) return null;
        return (
            <section className="game-launch" aria-label={'Thiết lập ' + name}>
                <header className="launch-bar">
                    <Button
                        variant="outline"
                        icon={ArrowLeft}
                        disabled={busy}
                        onClick={onBack}
                    >
                        Quay lại
                    </Button>
                    <GameBalance />
                </header>
                <div className="launch-body">
                    <div className="launch-poster">
                        <GameArt name={name} />
                        <div>
                            <span className="club-eyebrow">
                                <UsersRound size={16} aria-hidden />
                                {name === 'Liêng' || name === 'Poker'
                                    ? '2 – 6'
                                    : phom
                                      ? '2 – 4'
                                      : '2'}{' '}
                                người
                            </span>
                            <h1>{name}</h1>
                        </div>
                    </div>
                    <div className="launch-play">
                        <h2>Thiết lập ván chơi</h2>
                        {fields}
                        <div className="launch-submit">{start}</div>
                    </div>
                </div>
            </section>
        );
    }

    return (
        <Modal
            className="game-setup"
            title={'Ván mới · ' + name}
            open={open}
            onOpenChange={(next) => {
                if (!next && !busy) onClose();
            }}
            footer={
                <>
                    <Button
                        variant="outline"
                        icon={ArrowLeft}
                        disabled={busy}
                        onClick={onClose}
                    >
                        Về bàn
                    </Button>
                    {start}
                </>
            }
        >
            {fields}
        </Modal>
    );
}

export function SoloControls({
    disabled,
    awaitingStart,
    setupLabel = 'Ván mới',
    onSetup,
    onExit,
    children,
}: {
    disabled: boolean;
    awaitingStart: boolean;
    setupLabel?: string;
    onSetup: () => void;
    onExit?: () => void;
    children?: React.ReactNode;
}) {
    return (
        <Card title="Ván đấu" padding="md">
            <Button
                fullWidth
                icon={RotateCcw}
                disabled={disabled}
                onClick={onSetup}
            >
                {awaitingStart ? 'Thiết lập ván đấu' : setupLabel}
            </Button>
            {(children || onExit) && (
                <Stack direction="row" gap="xs">
                    {children}
                    {onExit && (
                        <Button
                            variant="outline"
                            size="sm"
                            icon={LogOut}
                            disabled={disabled}
                            onClick={onExit}
                        >
                            Thoát
                        </Button>
                    )}
                </Stack>
            )}
        </Card>
    );
}

export function MatchTools({
    roomsHref,
    online,
    children,
}: {
    roomsHref: string;
    online: boolean;
    children: React.ReactNode;
}) {
    return (
        <div className="game-tools">
            {!online && (
                <Button asChild size="sm" variant="outline" icon={Globe2}>
                    <Link href={roomsHref}>Đấu online</Link>
                </Button>
            )}
            <div className="arcade-match-tools">{children}</div>
        </div>
    );
}
