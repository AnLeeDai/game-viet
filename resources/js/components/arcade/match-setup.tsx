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
import {
    Button,
    Card,
    Checkbox,
    Modal,
    Select,
    Stack,
    Text,
} from '@/components';
import type { Color, Mode } from '@/components/chess/types';
import { FormError } from '@/components/form-error';
import {
    coinAmount,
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
    initialBalanced,
    seat,
    allowLocal = true,
    reserveMultiplier = 1,
    roomsHref,
    replacing,
    activeStake,
    onClose,
    onStart,
}: {
    open: boolean;
    busy: boolean;
    error?: string;
    name: string;
    initialMode: Mode;
    initialColor: Color;
    initialStake?: number;
    initialBalanced?: boolean;
    reserveMultiplier?: number;
    seat?: { label: string; red: string; black: string };
    allowLocal?: boolean;
    roomsHref: string;
    replacing: boolean;
    activeStake: number;
    onClose: () => void;
    onStart: (settings: {
        mode: Mode;
        color: Color;
        stake: number;
        balanced?: boolean;
    }) => void;
}) {
    const formId = useId();
    const user = usePage().props.auth.user;
    const limit = useStakeLimit(reserveMultiplier);
    const form = useForm<{
        mode: ModeChoice;
        color: Color;
        stake: string;
        balanced: boolean;
    }>({
        defaultValues: {
            mode: initialMode,
            color: initialColor,
            stake: initialStake?.toString() ?? '',
            balanced: initialBalanced ?? true,
        },
    });
    const mode = form.watch('mode');
    const canStake = Boolean(user && mode === 'computer');
    const online = mode === 'online';

    return (
        <Modal
            title={`Ván mới · ${name}`}
            open={open}
            onOpenChange={(next) => {
                if (!next && !busy) onClose();
            }}
            footer={
                <>
                    <Button variant="outline" disabled={busy} onClick={onClose}>
                        Đóng
                    </Button>
                    {online ? (
                        <Button asChild icon={user ? Globe2 : LogIn}>
                            <Link href={roomsHref}>
                                {user ? 'Vào sảnh' : 'Đăng nhập để chơi'}
                            </Link>
                        </Button>
                    ) : (
                        <Button
                            type="submit"
                            form={formId}
                            icon={Play}
                            loading={busy}
                        >
                            Bắt đầu ván
                        </Button>
                    )}
                </>
            }
        >
            <form
                id={formId}
                noValidate
                onSubmit={form.handleSubmit((choice) => {
                    if (choice.mode === 'online' || busy) return;
                    onStart({
                        mode: choice.mode,
                        color: choice.mode === 'local' ? 'w' : choice.color,
                        stake: canStake ? Number(choice.stake) : 0,
                        ...(initialBalanced === undefined
                            ? {}
                            : { balanced: choice.balanced }),
                    });
                })}
            >
                <Stack gap="md">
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
                    {canStake && initialBalanced !== undefined && (
                        <Checkbox
                            label="Cân bằng · Mỗi người và máy góp tối đa 3 lần cọc. Bỏ chọn để chơi theo số dư ví."
                            {...form.register('balanced')}
                        />
                    )}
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
                    {replacing && !online && (
                        <Text size="sm" tone="muted">
                            {reserveMultiplier > 1 && activeStake > 0
                                ? 'Bắt đầu ván mới sẽ tính ván hiện tại là bỏ ván. Hệ thống quyết toán tiền phạt và hoàn phần còn dư.'
                                : activeStake > 0
                                  ? `Bắt đầu ván mới sẽ kết thúc ván hiện tại và mất ${coinAmount(activeStake)} đang cược.`
                                  : 'Bắt đầu ván mới sẽ kết thúc ván hiện tại.'}
                        </Text>
                    )}
                    <FormError message={error} />
                </Stack>
            </form>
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

export function MatchHeader({
    name,
    backHref,
    backLabel,
    roomsHref,
    online,
    children,
}: {
    name: string;
    backHref: string;
    backLabel: string;
    roomsHref: string;
    online: boolean;
    children: React.ReactNode;
}) {
    return (
        <header className="arcade-match-header">
            <Stack direction="row" justify="between" gap="xs">
                <Link
                    href={backHref}
                    className="portal-back-link portal-inline-icon"
                >
                    <ArrowLeft size={15} aria-hidden="true" /> {backLabel}
                </Link>
                {online ? (
                    <span className="chess-mode portal-inline-icon">
                        <Globe2 size={15} aria-hidden="true" /> Đấu online
                    </span>
                ) : (
                    <Button asChild size="sm" variant="outline" icon={Globe2}>
                        <Link href={roomsHref}>Đấu online</Link>
                    </Button>
                )}
            </Stack>
            <Stack direction="row" justify="between" gap="xs" wrap={false}>
                <Text as="h1" id="arcade-match-title" size="xl" weight="bold">
                    {name}
                </Text>
                <Stack
                    direction="row"
                    gap="xs"
                    wrap={false}
                    className="arcade-match-tools"
                >
                    {children}
                </Stack>
            </Stack>
        </header>
    );
}
