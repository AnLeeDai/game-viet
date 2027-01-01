import { Link, router } from '@inertiajs/react';
import {
    ArrowLeft,
    Globe2,
    Hash,
    LockKeyhole,
    Plus,
    RotateCw,
    UsersRound,
} from 'lucide-react';
import type { ReactNode } from 'react';
import { useEffect, useRef, useState } from 'react';
import { Controller, useForm } from 'react-hook-form';
import {
    Button,
    Card,
    Checkbox,
    Input,
    Modal,
    Stack,
    Text,
} from '@/components';
import { ArcadeLayout } from '@/components/arcade-layout';
import type { Room, RoomStatus } from '@/components/chess/types';
import { FormError } from '@/components/form-error';
import {
    coinAmount,
    StakeInput,
    useStakeLimit,
    validateStake,
} from '@/components/vietcoin';

type LobbyRoom = Pick<
    Room,
    'code' | 'name' | 'public' | 'status' | 'stake' | 'href'
> & {
    occupied?: number;
    balanced?: boolean;
    capacity?: number;
};

export type LobbyProps = {
    rooms: LobbyRoom[];
    mine: LobbyRoom[];
    invite: string;
    roomUnavailable: boolean;
    csrfToken: string;
    endpoints: Record<'create' | 'join', string>;
};

const statusNames: Record<RoomStatus, string> = {
    waiting: 'Đang chờ',
    ready: 'Chờ sẵn sàng',
    playing: 'Đang đấu',
    finished: 'Đã kết thúc',
    closed: 'Đã đóng',
};

export function ArcadeRoomLobby({
    rooms,
    mine,
    invite,
    roomUnavailable,
    csrfToken,
    endpoints,
    gameName,
    title,
    playHref,
    tools,
    onJoin,
    onInteract,
    reserveMultiplier = 1,
}: LobbyProps & {
    gameName: string;
    title: string;
    playHref: string;
    tools?: ReactNode;
    onJoin?: (status: RoomStatus) => void;
    onInteract?: () => void;
    reserveMultiplier?: number;
}) {
    const limit = useStakeLimit(reserveMultiplier);
    const creating = useForm({
        defaultValues: { name: '', public: true, stake: '', balanced: true },
    });
    const joining = useForm({ defaultValues: { code: invite } });
    const [interactive, setInteractive] = useState(false);
    const [pending, setPending] = useState<string | null>(null);
    const [error, setError] = useState<string>();
    const [confirmation, setConfirmation] = useState<LobbyRoom | null>(null);
    const inFlight = useRef(false);

    useEffect(() => setInteractive(true), []);

    async function submit(
        action: 'create' | 'join',
        data:
            | {
                  name: string;
                  public: boolean;
                  stake: number;
                  balanced?: boolean;
              }
            | { code: string; stake?: number; preview?: boolean },
    ) {
        if (inFlight.current) return;
        onInteract?.();
        inFlight.current = true;
        setPending(
            action === 'create'
                ? 'create'
                : 'code' in data
                  ? data.code
                  : 'join',
        );
        setError(undefined);
        try {
            const response = await fetch(endpoints[action], {
                method: 'POST',
                signal: AbortSignal.timeout(20000),
                headers: {
                    Accept: 'application/json',
                    'Content-Type': 'application/json',
                    'X-CSRF-TOKEN': csrfToken,
                },
                body: JSON.stringify(data),
            });
            if (response.ok) {
                const room: LobbyRoom = await response.json();
                setConfirmation(null);
                onJoin?.(room.status);
                router.visit(room.href);
                return;
            }
            if (response.status === 409 && action === 'join') {
                const result: { confirmStake: LobbyRoom } =
                    await response.json();
                setConfirmation(result.confirmStake);
            } else if (response.status === 404) {
                setError('Không tìm thấy phòng với mã này.');
            } else if (response.status === 422) {
                const result: { message?: string } = await response.json();
                setError(
                    result.message ?? 'Vui lòng kiểm tra thông tin phòng.',
                );
            } else if (response.status === 429) {
                setError(
                    'Bạn đã gửi quá nhiều yêu cầu. Hãy thử lại sau ít phút.',
                );
            } else {
                setError('Chưa thể kết nối với sảnh. Hãy thử lại.');
            }
        } catch {
            setError(
                'Chưa nhận được phản hồi. Hãy kiểm tra trạng thái trước khi thử lại.',
            );
        } finally {
            inFlight.current = false;
            setPending(null);
        }
    }

    function roomRow(room: LobbyRoom, own: boolean) {
        const VisibilityIcon = room.public ? Globe2 : LockKeyhole;
        return (
            <li className="chess-room-row" key={room.code}>
                <span className="chess-room-icon">
                    <VisibilityIcon size={18} aria-hidden="true" />
                </span>
                <div className="chess-room-label">
                    <Text weight="bold">{room.name}</Text>
                    <Text size="sm" tone="muted">
                        {room.code} ·{' '}
                        {own
                            ? statusNames[room.status]
                            : `${room.occupied ?? 1}/${room.capacity ?? 2} người`}
                        {room.stake > 0 && ` · ${coinAmount(room.stake)}`}
                        {room.balanced !== undefined &&
                            (room.balanced ? ' · Cân bằng' : ' · Theo ví')}
                    </Text>
                </div>
                {own ? (
                    <Button asChild size="sm" variant="outline">
                        <Link href={room.href}>Mở phòng</Link>
                    </Button>
                ) : (
                    <Button
                        size="sm"
                        variant="outline"
                        disabled={!interactive || pending !== null}
                        loading={pending === room.code}
                        onClick={() =>
                            void submit('join', {
                                code: room.code,
                                preview: true,
                            })
                        }
                    >
                        Vào phòng
                    </Button>
                )}
            </li>
        );
    }

    return (
        <ArcadeLayout title={title} activePage="games">
            <section
                className="chess-page"
                aria-labelledby="arcade-lobby-title"
            >
                <header className="chess-intro">
                    <Link
                        href={playHref}
                        className="portal-back-link portal-inline-icon"
                    >
                        <ArrowLeft size={15} aria-hidden="true" /> {gameName}
                    </Link>
                    <Stack direction="row" justify="between">
                        <Text
                            as="h1"
                            size="xl"
                            weight="bold"
                            id="arcade-lobby-title"
                        >
                            {title}
                        </Text>
                        {tools}
                    </Stack>
                    <Text tone="muted">
                        Chọn phòng đang chờ hoặc gửi mã phòng cho bạn bè.
                    </Text>
                </header>
                {roomUnavailable && (
                    <FormError message="Phòng đã hết hạn hoặc đã được dọn dẹp." />
                )}
                <div className="chess-lobby">
                    <div className="chess-sidebar">
                        <Card padding="md">
                            <Stack
                                direction="row"
                                align="center"
                                justify="between"
                            >
                                <Text as="h2" size="lg" weight="bold">
                                    Phòng công khai
                                </Text>
                                <Button
                                    variant="ghost"
                                    size="sm"
                                    icon={RotateCw}
                                    iconOnly
                                    aria-label="Làm mới phòng"
                                    onClick={() =>
                                        router.reload({
                                            only: ['rooms', 'mine'],
                                        })
                                    }
                                />
                            </Stack>
                            {rooms.length > 0 ? (
                                <ul className="chess-room-list">
                                    {rooms.map((room) => roomRow(room, false))}
                                </ul>
                            ) : (
                                <div className="chess-room-empty">
                                    <UsersRound size={25} aria-hidden="true" />
                                    <Text size="sm" tone="muted">
                                        Chưa có phòng công khai đang chờ.
                                    </Text>
                                </div>
                            )}
                        </Card>
                        {mine.length > 0 && (
                            <Card title="Phòng của bạn" padding="md">
                                <ul className="chess-room-list">
                                    {mine.map((room) => roomRow(room, true))}
                                </ul>
                            </Card>
                        )}
                    </div>
                    <div className="chess-sidebar">
                        <FormError message={error} />
                        <Card title="Vào bằng mã" padding="md">
                            <form
                                noValidate
                                onSubmit={joining.handleSubmit((data) =>
                                    submit('join', {
                                        code: data.code.trim().toUpperCase(),
                                        preview: true,
                                    }),
                                )}
                            >
                                <Stack gap="sm">
                                    <Input
                                        label="Mã phòng"
                                        icon={Hash}
                                        autoComplete="off"
                                        autoCapitalize="characters"
                                        spellCheck={false}
                                        maxLength={8}
                                        placeholder="Ví dụ AB12CD34"
                                        error={
                                            joining.formState.errors.code
                                                ?.message
                                        }
                                        {...joining.register('code', {
                                            required: 'Nhập mã phòng.',
                                            validate: (value) =>
                                                /^[a-z\d]{8}$/i.test(
                                                    value.trim(),
                                                ) ||
                                                'Mã phòng gồm 8 chữ cái hoặc chữ số.',
                                        })}
                                    />
                                    <Button
                                        type="submit"
                                        fullWidth
                                        variant={invite ? 'primary' : 'outline'}
                                        icon={UsersRound}
                                        disabled={
                                            !interactive || pending !== null
                                        }
                                        loading={
                                            pending ===
                                            joining
                                                .getValues('code')
                                                .trim()
                                                .toUpperCase()
                                        }
                                    >
                                        Vào bằng mã
                                    </Button>
                                </Stack>
                            </form>
                        </Card>
                        <Card title="Tạo phòng" padding="md">
                            <form
                                noValidate
                                onSubmit={creating.handleSubmit((data) =>
                                    submit('create', {
                                        public: data.public,
                                        ...(gameName === 'Liêng'
                                            ? { balanced: data.balanced }
                                            : {}),
                                        name: data.name.trim(),
                                        stake: Number(data.stake),
                                    }),
                                )}
                            >
                                <Stack gap="sm">
                                    <Input
                                        label="Tên phòng"
                                        maxLength={40}
                                        autoComplete="off"
                                        placeholder="Ví dụ Bàn cuối tuần"
                                        error={
                                            creating.formState.errors.name
                                                ?.message
                                        }
                                        {...creating.register('name', {
                                            required: 'Nhập tên phòng.',
                                            validate: (value) =>
                                                value.trim().length >= 2 ||
                                                'Tên phòng cần ít nhất 2 ký tự.',
                                        })}
                                    />
                                    <Controller
                                        control={creating.control}
                                        name="stake"
                                        rules={{
                                            validate: (value) =>
                                                validateStake(value, limit),
                                        }}
                                        render={({ field, fieldState }) => (
                                            <StakeInput
                                                reserveMultiplier={
                                                    reserveMultiplier
                                                }
                                                error={
                                                    fieldState.error?.message
                                                }
                                                value={field.value}
                                                onChange={field.onChange}
                                                disabled={
                                                    !interactive ||
                                                    pending !== null
                                                }
                                            />
                                        )}
                                    />
                                    {gameName === 'Liêng' && (
                                        <Checkbox
                                            label="Cân bằng · Mỗi người và máy góp tối đa 3 lần cọc. Bỏ chọn để chơi theo số dư ví."
                                            {...creating.register('balanced')}
                                        />
                                    )}
                                    <Checkbox
                                        label="Hiển thị phòng công khai"
                                        {...creating.register('public')}
                                    />
                                    <Button
                                        type="submit"
                                        fullWidth
                                        icon={Plus}
                                        disabled={
                                            !interactive || pending !== null
                                        }
                                        loading={pending === 'create'}
                                    >
                                        Tạo phòng
                                    </Button>
                                </Stack>
                            </form>
                        </Card>
                    </div>
                </div>
            </section>
            <Modal
                open={confirmation !== null}
                onOpenChange={(open) => {
                    if (!open && pending === null) setConfirmation(null);
                }}
                title={
                    confirmation
                        ? `Vào phòng ${confirmation.name}?`
                        : 'Xác nhận mức cược'
                }
                description={
                    confirmation
                        ? confirmation.stake === 0
                            ? 'Phòng này chơi với mức cược 0 Vietcoin.'
                            : confirmation.balanced !== undefined
                              ? 'Cọc ' +
                                coinAmount(confirmation.stake) +
                                (confirmation.balanced
                                    ? ' · Cân bằng, mỗi bên góp tối đa ' +
                                      coinAmount(confirmation.stake * 3)
                                    : ' · Người chơi theo số dư ví, máy tối đa 3 lần cọc.')
                              : reserveMultiplier > 1
                                ? `Mức cọc ${coinAmount(confirmation.stake)} được dùng cho các ván tiếp theo. Mỗi ván tạm giữ ${coinAmount(confirmation.stake * reserveMultiplier)} để thanh toán theo hạng và các khoản phạt.`
                                : `Mỗi người đặt ${coinAmount(confirmation.stake)} khi cả hai xác nhận sẵn sàng. Người thắng nhận ${coinAmount(confirmation.stake * 2)}.`
                        : undefined
                }
                footer={
                    confirmation && (
                        <Button
                            disabled={pending !== null}
                            onClick={() =>
                                void submit('join', {
                                    code: confirmation.code,
                                    stake: confirmation.stake,
                                })
                            }
                        >
                            Xác nhận vào phòng
                        </Button>
                    )
                }
            >
                <FormError message={error} />
            </Modal>
        </ArcadeLayout>
    );
}
