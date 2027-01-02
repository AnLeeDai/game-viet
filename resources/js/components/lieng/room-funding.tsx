import { Coins, UserMinus } from 'lucide-react';
import { useId, useState } from 'react';
import { Controller, useForm, useWatch } from 'react-hook-form';
import {
    Button,
    Card,
    Modal,
    MoneyInput,
    Select,
    Stack,
    Text,
} from '@/components';
import { FormError } from '@/components/form-error';
import { coinAmount } from '@/components/vietcoin';
import type { LiengRoom } from './types';

export function LiengRoomFunding({
    funding,
    variableDeposit,
    balance,
    busy,
    error,
    onKick,
    onLoan,
    onReply,
    onRequest,
}: {
    funding: LiengRoom['funding'];
    variableDeposit: boolean;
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
    const affected = funding.affected.filter(
        (player) =>
            !funding.requests.some(
                (request) => request.borrowerId === player.id,
            ),
    );
    const [asking, setAsking] = useState(false);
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
                                {funding.requestedFrom
                                    ? 'Đổi yêu cầu vay'
                                    : 'Vay Vietcoin'}
                            </Button>
                        )}
                        {funding.requestedFrom && (
                            <Text size="sm" tone="muted">
                                Đang chờ {funding.requestedFrom} trả lời yêu cầu
                                vay{' '}
                                {coinAmount(
                                    funding.requestedAmount ?? funding.missing,
                                )}
                                .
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
                <LoanDialog
                    missing={funding.missing}
                    variableDeposit={variableDeposit}
                    lenders={funding.lenders}
                    busy={busy}
                    error={error}
                    onSubmit={onRequest}
                    onClose={() => setAsking(false)}
                />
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
                                                disabled={
                                                    balance - funding.required <
                                                    request.amount
                                                }
                                                onClick={() =>
                                                    onReply(request.id, true)
                                                }
                                            >
                                                Xác nhận cho vay
                                            </Button>
                                        }
                                    >
                                        <LenderBalance
                                            remaining={
                                                balance -
                                                funding.required -
                                                request.amount
                                            }
                                            variableDeposit={variableDeposit}
                                        />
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
            {affected.length > 0 && (
                <Card padding="md" title="Người chơi chưa đủ Vietcoin">
                    <Stack gap="sm">
                        {affected.map((player) => (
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
                                            balance <= funding.required
                                        }
                                        title={
                                            balance <= funding.required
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
            {choice?.action === 'loan' && selected && (
                <LoanDialog
                    missing={selected.amount}
                    variableDeposit={variableDeposit}
                    busy={busy}
                    error={error}
                    borrower={selected}
                    maximum={Math.max(0, balance - funding.required)}
                    onSubmit={onLoan}
                    onClose={() => setChoice(undefined)}
                />
            )}
            {choice?.action === 'kick' && selected && (
                <Modal
                    title={`Mời ${selected.name} rời phòng?`}
                    description="Người chơi sẽ rời bàn trước ván tiếp theo."
                    open
                    size="sm"
                    onOpenChange={(open) => {
                        if (!open && !busy) setChoice(undefined);
                    }}
                    footer={
                        <Button
                            variant="danger"
                            loading={busy}
                            onClick={async () => {
                                if (await onKick(selected.id))
                                    setChoice(undefined);
                            }}
                        >
                            Xác nhận mời rời phòng
                        </Button>
                    }
                >
                    <FormError message={error} />
                </Modal>
            )}
        </div>
    );
}

function LenderBalance({
    remaining,
    variableDeposit,
}: {
    remaining: number;
    variableDeposit: boolean;
}) {
    if (remaining < 0)
        return (
            <Text size="sm" role="alert">
                Ví không đủ để cho vay và đáp ứng mức cọc.
            </Text>
        );
    return (
        <Text size="sm" weight="semibold" role="status">
            {variableDeposit
                ? 'Sau khi cho vay, phần vượt mức cọc là '
                : 'Sau khi cho vay và giữ cọc, bạn còn '}
            {coinAmount(remaining)}.
            {!variableDeposit &&
                remaining === 0 &&
                ' Bạn sẽ tất tay khi vào ván.'}
        </Text>
    );
}

type Member = { id: number; name: string };

function LoanDialog({
    missing,
    variableDeposit,
    maximum = Number.MAX_SAFE_INTEGER,
    lenders = [],
    borrower,
    onSubmit,
    busy,
    error,
    onClose,
}: {
    missing: number;
    variableDeposit: boolean;
    maximum?: number;
    lenders?: Member[];
    borrower?: Member;
    onSubmit: (id: number, amount: number) => Promise<boolean>;
    busy: boolean;
    error?: string;
    onClose: () => void;
}) {
    const formId = useId();
    const form = useForm({
        defaultValues: {
            lender: lenders.length === 1 ? String(lenders[0].id) : '',
            amount: String(Math.min(maximum, missing)),
        },
    });
    const amount = Number(useWatch({ control: form.control, name: 'amount' }));
    const left = amount - missing;
    const valid =
        Number.isSafeInteger(amount) && amount > 0 && amount <= maximum;
    return (
        <Modal
            open
            size="sm"
            className="game-money-dialog"
            title={borrower ? 'Cho ' + borrower.name + ' vay' : 'Vay Vietcoin'}
            onOpenChange={(open) => {
                if (!open && !busy) onClose();
            }}
            footer={
                <Button
                    fullWidth
                    type="submit"
                    form={formId}
                    loading={busy}
                    icon={Coins}
                >
                    {borrower ? 'Gửi đề nghị cho vay' : 'Gửi yêu cầu vay'}
                </Button>
            }
        >
            <form
                id={formId}
                noValidate
                onSubmit={form.handleSubmit(async (data) => {
                    if (busy) return;
                    if (
                        await onSubmit(
                            borrower?.id ?? Number(data.lender),
                            Number(data.amount),
                        )
                    )
                        onClose();
                })}
            >
                <div className="game-money-fields">
                    <Stack gap="sm">
                        {!borrower && (
                            <Controller
                                name="lender"
                                control={form.control}
                                rules={{
                                    validate: (value) =>
                                        lenders.some(
                                            (p) => String(p.id) === value,
                                        ) || 'Chọn một người chơi trong phòng.',
                                }}
                                render={({ field, fieldState }) => (
                                    <Select
                                        label="Người cho vay"
                                        placeholder="Chọn người chơi"
                                        value={
                                            lenders.some(
                                                (p) =>
                                                    String(p.id) ===
                                                    field.value,
                                            )
                                                ? field.value
                                                : ''
                                        }
                                        options={lenders.map((p) => ({
                                            value: String(p.id),
                                            label: p.name,
                                        }))}
                                        error={fieldState.error?.message}
                                        disabled={busy}
                                        onValueChange={field.onChange}
                                    />
                                )}
                            />
                        )}
                        <Controller
                            name="amount"
                            control={form.control}
                            rules={{
                                validate: (value) =>
                                    (Number.isSafeInteger(Number(value)) &&
                                        Number(value) > 0 &&
                                        Number(value) <= maximum) ||
                                    (Number(value) > maximum
                                        ? 'Tối đa ' + coinAmount(maximum) + '.'
                                        : 'Nhập số Vietcoin lớn hơn 0.'),
                            }}
                            render={({ field, fieldState }) => (
                                <MoneyInput
                                    {...field}
                                    label={
                                        borrower
                                            ? 'Số tiền cho vay'
                                            : 'Số tiền muốn vay'
                                    }
                                    disabled={busy}
                                    maximum={maximum}
                                    suggestionLimit={2}
                                    error={fieldState.error?.message}
                                />
                            )}
                        />
                    </Stack>
                    <Stack gap="sm">
                        <div className="game-money-summary" role="status">
                            <span>
                                {borrower
                                    ? 'Người vay còn thiếu'
                                    : 'Còn thiếu để vào ván'}
                            </span>
                            <strong>{coinAmount(missing)}</strong>
                            {valid && (
                                <>
                                    <span>
                                        {left < 0
                                            ? 'Vẫn còn thiếu'
                                            : variableDeposit
                                              ? 'Vượt mức cọc'
                                              : 'Còn lại sau cọc'}
                                    </span>
                                    <strong>
                                        {coinAmount(Math.abs(left))}
                                    </strong>
                                </>
                            )}
                        </div>
                        {borrower && valid && (
                            <LenderBalance
                                remaining={maximum - amount}
                                variableDeposit={variableDeposit}
                            />
                        )}
                        {valid && left === 0 && !variableDeposit && (
                            <Text size="sm" weight="semibold">
                                {borrower ? borrower.name : 'Bạn'} sẽ tất tay
                                ngay khi đặt cọc. Bàn có thể lật bài ngay sau
                                khi chia.
                            </Text>
                        )}
                        <Text size="sm" tone="muted">
                            Không tính lãi. Tiền chỉ chuyển khi hai bên đồng ý.
                            Ví tự trả nợ khi có tiền vào và đủ số dư.
                        </Text>
                        <FormError message={error} />
                    </Stack>
                </div>
            </form>
        </Modal>
    );
}
