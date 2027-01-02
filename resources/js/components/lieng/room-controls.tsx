import { Bot, Check, Coins, Copy, LogOut, Play, UserRound } from 'lucide-react';
import { useId, useState } from 'react';
import { Controller, useForm } from 'react-hook-form';
import {
    Button,
    Card,
    MoneyInput,
    Modal,
    ModalClose,
    Select,
    Stack,
    Text,
    toast,
} from '@/components';
import { FormError } from '@/components/form-error';
import { coinAmount, validateStake } from '@/components/vietcoin';
import { usePage } from '@inertiajs/react';
import type { LiengRoom } from './types';
import { useSecondsUntil } from './use-turn-clock';

export function LiengRoomControls({
    room,
    userId,
    busy,
    error,
    onReady,
    onDeal,
    onPropose,
    onRequest,
    onBots,
    onLeave,
}: {
    room: LiengRoom;
    userId: number;
    busy: boolean;
    error?: string;
    onReady: (ready: boolean) => void;
    onDeal: () => void;
    onPropose: (stake: number) => Promise<boolean>;
    onRequest: (stake: number) => Promise<boolean>;
    onBots: (count: number) => void;
    onLeave: () => void;
}) {
    const [asking, setAsking] = useState(false);
    const formId = useId();
    const { vietcoinMaxStake, vietcoinBalance } = usePage().props;
    const form = useForm({ defaultValues: { stake: '' } });
    const waiting = room.status === 'waiting' || room.status === 'ready';
    const exactAnte =
        !room.phom &&
        !room.poker &&
        room.funding.required > 0 &&
        vietcoinBalance === room.funding.required;
    const closed = room.status === 'closed';
    const member = room.members.find((seat) => seat.id === userId);
    const host = room.members[0]?.id === userId;
    const ready = room.occupied > 1 && room.members.every((seat) => seat.ready);
    const { proposal } = room;
    const dealSeconds = useSecondsUntil(room.dealAfter, room.serverTime);
    const bots = Array.from(
        { length: room.capacity - room.members.length + 1 },
        (_, count) => ({
            value: String(count),
            label: count
                ? `${count} máy · ${room.capacity - room.members.length - count} ghế trống`
                : '0 máy',
        }),
    );

    async function copy() {
        try {
            await navigator.clipboard.writeText(
                new URL(room.href, window.location.origin).href,
            );
            toast('Đã sao chép link mời', { variant: 'success' });
        } catch {
            toast('Bạn có thể sao chép mã phòng để mời bạn bè.');
        }
    }

    function showStake(value?: number) {
        form.reset({ stake: value === undefined ? '' : String(value) });
        setAsking(true);
    }

    const leave = (
        <Button
            icon={LogOut}
            variant="outline"
            disabled={busy}
            onClick={room.status === 'playing' ? undefined : onLeave}
        >
            {room.status === 'finished' ? 'Thoát' : 'Rời phòng'}
        </Button>
    );

    return (
        <Card title={room.name} padding="md">
            <Stack gap="sm">
                <Stack direction="row" justify="between">
                    <span className="chess-room-code">{room.code}</span>
                    <Text size="sm" tone="muted">
                        {room.occupied}/{room.capacity} ghế
                    </Text>
                </Stack>
                <Text size="sm" tone="muted">
                    {room.stake > 0
                        ? `Cọc ván tiếp theo ${coinAmount(room.stake)}`
                        : 'Cọc ván tiếp theo 0 Vietcoin'}
                </Text>
                <Text size="sm" weight="semibold">
                    {room.poker
                        ? 'Hai ghế đặt cược nhỏ và lớn · Vị trí đổi sau mỗi ván'
                        : room.phom
                          ? 'Ăn bài trả ngay 1, 2, 3 cọc theo thứ tự · Ăn chốt thêm 1 cọc'
                          : 'Theo ví · Mỗi ghế dùng số dư khả dụng'}
                </Text>
                {room.funding.resumeLoan && room.funding.missing === 0 ? (
                    <Stack gap="sm">
                        <Text size="sm" weight="semibold">
                            Đã nhận khoản vay. Bàn chờ bạn xác nhận chơi tiếp.
                        </Text>
                        <Text size="sm" tone="muted">
                            {room.phom || room.poker
                                ? 'Số dư khả dụng '
                                : 'Sau khi giữ cọc, bạn còn '}
                            {coinAmount(
                                Math.max(
                                    0,
                                    (vietcoinBalance ?? 0) -
                                        (room.phom || room.poker
                                            ? 0
                                            : room.funding.required),
                                ),
                            )}
                            .
                        </Text>
                        {exactAnte && (
                            <Text size="sm" role="alert">
                                Cọc sẽ dùng hết số dư. Bài có thể lật ngay khi
                                chia.
                            </Text>
                        )}
                        <Button
                            icon={Check}
                            fullWidth
                            disabled={busy || !!proposal}
                            onClick={() => onReady(true)}
                        >
                            {exactAnte
                                ? 'Sẵn sàng tất tay'
                                : 'Sẵn sàng chơi tiếp'}
                        </Button>
                    </Stack>
                ) : (
                    room.funding.awaitingResume && (
                        <Text size="sm" role="status">
                            Đang chờ người vay xác nhận chơi tiếp.
                        </Text>
                    )
                )}
                {room.notice && (
                    <Text size="sm" role="status">
                        {room.notice}
                    </Text>
                )}
                {waiting && dealSeconds !== undefined && dealSeconds > 0 && (
                    <Text size="sm" role="timer">
                        Có thể chia bài sau {dealSeconds} giây.
                    </Text>
                )}
                {room.funding.hasShortage &&
                    room.funding.missing === 0 &&
                    room.funding.affected.length === 0 && (
                        <Text size="sm" tone="highlight" role="status">
                            Bàn đang chờ người chơi đủ Vietcoin để chia ván mới.
                        </Text>
                    )}
                {room.status === 'finished' && room.occupied < 2 && (
                    <Text size="sm" tone="muted">
                        Cần thêm người hoặc máy để chia ván tiếp theo.
                    </Text>
                )}
                {waiting && (
                    <>
                        {exactAnte && !member?.ready && (
                            <Text size="sm" role="alert">
                                Cọc sẽ dùng hết số dư. Bài có thể lật ngay khi
                                chia.
                            </Text>
                        )}
                        <Button
                            fullWidth
                            icon={Check}
                            variant={member?.ready ? 'outline' : 'primary'}
                            disabled={
                                busy ||
                                (!member?.ready && room.funding.missing > 0)
                            }
                            onClick={() => onReady(!member?.ready)}
                        >
                            {member?.ready
                                ? 'Hủy sẵn sàng'
                                : exactAnte
                                  ? 'Sẵn sàng tất tay'
                                  : 'Sẵn sàng'}
                        </Button>
                    </>
                )}
                {!closed && host && (
                    <>
                        <Select
                            label="Số máy ở ván tiếp theo"
                            value={String(room.bots)}
                            options={bots}
                            disabled={busy}
                            onValueChange={(value) => onBots(Number(value))}
                        />
                        {(waiting ||
                            (room.status === 'finished' &&
                                (room.paused || !room.running))) && (
                            <Button
                                fullWidth
                                icon={Play}
                                disabled={
                                    busy ||
                                    !!proposal ||
                                    (dealSeconds ?? 0) > 0 ||
                                    room.occupied < 2 ||
                                    room.funding.hasShortage ||
                                    room.funding.awaitingResume ||
                                    (waiting && !ready)
                                }
                                onClick={onDeal}
                            >
                                {waiting ? 'Chia bài' : 'Thử chia lại'}
                            </Button>
                        )}
                        {room.requests.map(({ id, name, stake }) => (
                            <Button
                                key={id}
                                size="sm"
                                variant="outline"
                                disabled={busy || !!proposal}
                                onClick={() => showStake(stake)}
                            >
                                {name} đề nghị {coinAmount(stake)}
                            </Button>
                        ))}
                    </>
                )}
                {waiting && (
                    <ul className="lieng-members">
                        {room.members.map((seat, index) => (
                            <li key={seat.id}>
                                <UserRound size={15} aria-hidden="true" />
                                <span>
                                    {seat.name}
                                    {index === 0 ? ' · Chủ phòng' : ''}
                                </span>
                                <Text
                                    as="span"
                                    size="sm"
                                    tone={seat.ready ? 'highlight' : 'muted'}
                                >
                                    {seat.ready ? 'Sẵn sàng' : 'Đang chờ'}
                                </Text>
                            </li>
                        ))}
                        {room.botSeats.map((seat) => (
                            <li key={seat.botId}>
                                <Bot size={15} aria-hidden="true" />
                                <span>{seat.name} · Máy</span>
                            </li>
                        ))}
                    </ul>
                )}
                {!closed && (
                    <>
                        <Button
                            fullWidth
                            icon={Coins}
                            variant="outline"
                            disabled={busy || (host && !!proposal)}
                            onClick={() =>
                                showStake(
                                    host
                                        ? room.stake
                                        : (room.requestedStake ?? undefined),
                                )
                            }
                        >
                            {host ? 'Đổi mức cọc' : 'Yêu cầu tăng cọc'}
                        </Button>
                        {!host && room.requestedStake !== null && (
                            <Text size="sm" tone="muted">
                                Đã gửi chủ phòng yêu cầu{' '}
                                {coinAmount(room.requestedStake)}.
                            </Text>
                        )}
                        {room.status !== 'playing' && (
                            <Button
                                fullWidth
                                icon={Copy}
                                variant="outline"
                                onClick={() => void copy()}
                            >
                                Sao chép link mời
                            </Button>
                        )}
                    </>
                )}
                {asking && (
                    <Modal
                        open
                        onOpenChange={(next) => {
                            if (!next && !busy) setAsking(false);
                        }}
                        title={host ? 'Đổi mức cọc' : 'Yêu cầu tăng cọc'}
                        description={
                            host
                                ? 'Tăng cọc cần quá nửa số người chơi đồng ý. Đề xuất không đổi mức cược của ván đang diễn ra.'
                                : 'Chủ phòng sẽ nhận yêu cầu và có thể mở biểu quyết.'
                        }
                        footer={
                            <Button type="submit" form={formId} loading={busy}>
                                {host ? 'Xác nhận' : 'Gửi yêu cầu'}
                            </Button>
                        }
                    >
                        <form
                            id={formId}
                            noValidate
                            onSubmit={form.handleSubmit(async ({ stake }) => {
                                const send = host ? onPropose : onRequest;
                                if (await send(Number(stake))) setAsking(false);
                            })}
                        >
                            <Stack gap="sm">
                                <Controller
                                    name="stake"
                                    control={form.control}
                                    rules={{
                                        validate: (value) => {
                                            const valid = validateStake(
                                                value,
                                                vietcoinMaxStake,
                                            );
                                            if (valid !== true) return valid;
                                            return (
                                                (host
                                                    ? Number(value) !==
                                                      room.stake
                                                    : Number(value) >
                                                      room.stake) ||
                                                (host
                                                    ? 'Nhập mức cọc khác mức hiện tại.'
                                                    : 'Nhập mức cọc cao hơn mức hiện tại.')
                                            );
                                        },
                                    }}
                                    render={({ field }) => (
                                        <MoneyInput
                                            label="Mức cọc Vietcoin"
                                            error={
                                                form.formState.errors.stake
                                                    ?.message
                                            }
                                            {...field}
                                            minimum={host ? 0 : room.stake + 1}
                                            maximum={vietcoinMaxStake}
                                            exclude={room.stake}
                                        />
                                    )}
                                />
                                <FormError message={error} />
                            </Stack>
                        </form>
                    </Modal>
                )}
                {room.status === 'playing' ? (
                    <Modal
                        title={
                            room.poker
                                ? 'Rời ván Poker?'
                                : room.phom
                                  ? 'Rời ván Phỏm?'
                                  : 'Rời ván Liêng?'
                        }
                        description={
                            room.phom
                                ? 'Bạn bị xử bỏ ván và vẫn phải thanh toán các khoản phạt khi ván kết thúc.'
                                : 'Phần đã góp sẽ nằm lại trong tổng cược. Bài đã tất tay vẫn được so khi ván kết thúc.'
                        }
                        trigger={leave}
                        footer={
                            <ModalClose asChild>
                                <Button variant="danger" onClick={onLeave}>
                                    Rời ván
                                </Button>
                            </ModalClose>
                        }
                    />
                ) : (
                    leave
                )}
            </Stack>
        </Card>
    );
}
