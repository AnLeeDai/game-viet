import { Coins, UserMinus } from 'lucide-react';
import { useState } from 'react';
import { Button, Card, Modal, Select, Stack, Text } from '@/components';
import { FormError } from '@/components/form-error';
import { coinAmount } from '@/components/vietcoin';
import type { LiengRoom } from './types';

export function LiengRoomFunding({
    funding,
    balance,
    busy,
    error,
    onKick,
    onLoan,
    onReply,
    onRequest,
}: {
    funding: LiengRoom['funding'];
    balance: number;
    busy: boolean;
    error?: string;
    onKick: (userId: number) => Promise<boolean>;
    onLoan: (userId: number, amount: number) => Promise<boolean>;
    onReply: (id: string, accept: boolean) => void;
    onRequest: (userId: number, amount: number) => Promise<boolean>;
}) {
    const [choice, setChoice] = useState<{
        userId: number;
        amount: number;
        action: 'kick' | 'loan';
    }>();
    const selected = funding.affected.find(
        (player) =>
            player.id === choice?.userId && player.amount === choice.amount,
    );
    const { offer } = funding;
    const [asking, setAsking] = useState(false);
    const [lender, setLender] = useState('');
    const availableLender = funding.lenders.some(
        (player) => String(player.id) === lender,
    );

    return (
        <div className="lieng-funding">
            {funding.missing > 0 && (
                <Card padding="md" title="Bạn chưa đủ Vietcoin">
                    <Stack gap="sm">
                        <Text size="sm" role="alert">
                            Bạn còn thiếu {coinAmount(funding.missing)} để vào
                            ván kế tiếp. Bàn cần giữ{' '}
                            {coinAmount(funding.required)} mỗi người.
                        </Text>
                        {funding.lenders.length > 0 && (
                            <Button
                                variant="outline"
                                icon={Coins}
                                disabled={busy}
                                onClick={() => setAsking(true)}
                            >
                                Chọn người để vay
                            </Button>
                        )}
                        {funding.requestedFrom && (
                            <Text size="sm" tone="muted">
                                Đang chờ {funding.requestedFrom} trả lời yêu cầu
                                vay.
                            </Text>
                        )}
                        {offer && (
                            <>
                                <Text size="sm">
                                    {offer.lenderName} đề nghị cho bạn vay{' '}
                                    {coinAmount(offer.amount)}. Khoản vay không
                                    tính lãi. Ví tự trả khi có tiền vào và đủ dư
                                    nợ.
                                </Text>
                                <Stack direction="row" gap="xs">
                                    <Button
                                        key={offer.id}
                                        icon={Coins}
                                        disabled={busy}
                                        onClick={() => onReply(offer.id, true)}
                                    >
                                        Nhận khoản vay
                                    </Button>
                                    <Button
                                        variant="outline"
                                        disabled={busy}
                                        onClick={() => onReply(offer.id, false)}
                                    >
                                        Từ chối khoản vay
                                    </Button>
                                </Stack>
                            </>
                        )}
                        <FormError message={error} />
                    </Stack>
                </Card>
            )}
            {asking && funding.missing > 0 && (
                <Modal
                    title="Chọn người cho vay"
                    description={`Bạn muốn vay ${coinAmount(funding.missing)} để đủ cọc. Ví tự trả khi có tiền vào và đủ số dư trả khoản vay.`}
                    open
                    size="sm"
                    onOpenChange={(open) => {
                        if (!open && !busy) setAsking(false);
                    }}
                    footer={
                        <Button
                            disabled={!availableLender}
                            loading={busy}
                            onClick={async () => {
                                if (
                                    await onRequest(
                                        Number(lender),
                                        funding.missing,
                                    )
                                )
                                    setAsking(false);
                            }}
                        >
                            Gửi yêu cầu vay
                        </Button>
                    }
                >
                    <Stack gap="sm">
                        <Select
                            label="Người chơi trong phòng"
                            placeholder="Chọn người chơi"
                            value={availableLender ? lender : ''}
                            options={funding.lenders.map((player) => ({
                                value: String(player.id),
                                label: player.name,
                            }))}
                            onValueChange={setLender}
                        />
                        <FormError message={error} />
                    </Stack>
                </Modal>
            )}
            {funding.requests.length > 0 && (
                <Card padding="md" title="Yêu cầu vay Vietcoin">
                    <Stack gap="sm">
                        {funding.requests.map((request) => (
                            <Stack gap="xs" key={request.id}>
                                <Text size="sm">
                                    {request.name} muốn vay{' '}
                                    {coinAmount(request.amount)}.
                                </Text>
                                <Stack direction="row" gap="xs">
                                    <Modal
                                        title={`Cho ${request.name} vay?`}
                                        description={`Chuyển ${coinAmount(request.amount)} từ ví của bạn. Hệ thống sẽ chuyển trả khi người vay nhận tiền và có đủ số dư trả khoản vay.`}
                                        trigger={
                                            <Button
                                                size="sm"
                                                icon={Coins}
                                                disabled={
                                                    busy ||
                                                    balance <
                                                        funding.required +
                                                            request.amount
                                                }
                                            >
                                                Đồng ý cho vay
                                            </Button>
                                        }
                                        footer={
                                            <Button
                                                loading={busy}
                                                onClick={() =>
                                                    onReply(request.id, true)
                                                }
                                            >
                                                Xác nhận cho vay
                                            </Button>
                                        }
                                    >
                                        <FormError message={error} />
                                    </Modal>
                                    <Button
                                        size="sm"
                                        variant="outline"
                                        disabled={busy}
                                        onClick={() =>
                                            onReply(request.id, false)
                                        }
                                    >
                                        Từ chối yêu cầu
                                    </Button>
                                </Stack>
                            </Stack>
                        ))}
                    </Stack>
                </Card>
            )}
            {funding.affected.length > 0 && (
                <Card padding="md" title="Người chơi chưa đủ Vietcoin">
                    <Stack gap="sm">
                        {funding.affected.map((player) => (
                            <Stack
                                key={player.id}
                                direction="row"
                                justify="between"
                                gap="xs"
                            >
                                <Stack gap="xs">
                                    <Text weight="bold">{player.name}</Text>
                                    <Text size="sm" tone="muted">
                                        Thiếu {coinAmount(player.amount)}
                                        {player.waitingForReply
                                            ? ' · Đang chờ nhận khoản vay'
                                            : ''}
                                    </Text>
                                </Stack>
                                <Stack direction="row" gap="xs">
                                    <Button
                                        size="sm"
                                        icon={Coins}
                                        disabled={
                                            busy ||
                                            player.waitingForReply ||
                                            balance <
                                                funding.required + player.amount
                                        }
                                        title={
                                            balance <
                                            funding.required + player.amount
                                                ? 'Ví của bạn chưa đủ để cho vay và tiếp tục chơi.'
                                                : undefined
                                        }
                                        onClick={() =>
                                            setChoice({
                                                userId: player.id,
                                                amount: player.amount,
                                                action: 'loan',
                                            })
                                        }
                                    >
                                        Cho vay
                                    </Button>
                                    <Button
                                        size="sm"
                                        icon={UserMinus}
                                        variant="outline"
                                        disabled={busy}
                                        onClick={() =>
                                            setChoice({
                                                userId: player.id,
                                                amount: player.amount,
                                                action: 'kick',
                                            })
                                        }
                                    >
                                        Mời rời phòng
                                    </Button>
                                </Stack>
                            </Stack>
                        ))}
                    </Stack>
                </Card>
            )}
            {choice && selected && (
                <Modal
                    title={
                        choice.action === 'loan'
                            ? `Cho ${selected.name} vay?`
                            : `Mời ${selected.name} rời phòng?`
                    }
                    description={
                        choice.action === 'loan'
                            ? `Bạn sẽ chuyển ${coinAmount(selected.amount)} từ ví của mình nếu người chơi đồng ý. Khoản vay không tính lãi.`
                            : 'Người chơi sẽ rời bàn trước ván tiếp theo.'
                    }
                    open
                    size="sm"
                    onOpenChange={(open) => {
                        if (!open && !busy) setChoice(undefined);
                    }}
                    footer={
                        <Button
                            variant={
                                choice.action === 'kick' ? 'danger' : 'primary'
                            }
                            loading={busy}
                            onClick={async () => {
                                const saved =
                                    choice.action === 'kick'
                                        ? await onKick(selected.id)
                                        : await onLoan(
                                              selected.id,
                                              selected.amount,
                                          );
                                if (saved) setChoice(undefined);
                            }}
                        >
                            {choice.action === 'kick'
                                ? 'Xác nhận mời rời phòng'
                                : 'Gửi đề nghị cho vay'}
                        </Button>
                    }
                >
                    <FormError message={error} />
                </Modal>
            )}
        </div>
    );
}
