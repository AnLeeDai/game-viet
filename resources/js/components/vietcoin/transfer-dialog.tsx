import { updateVietcoinBalance } from '@/components/vietcoin/live-balance';
import { router, usePage } from '@inertiajs/react';
import { ArrowRight, Check, Send, Wallet } from 'lucide-react';
import { useId, useRef, useState } from 'react';
import { Controller, useForm } from 'react-hook-form';
import { Button, Input, MoneyInput, Modal, Stack, Text } from '@/components';
import { FormError } from '@/components/form-error';
import { coinAmount } from '@/components/vietcoin';
import { index } from '@/routes/vietcoin';
import { preview, send } from '@/routes/vietcoin/transfer';
import { PartyInfo } from './statement';
import type { Party } from './statement-types';

type TransferFields = { account: string; amount: string; note: string };
type Review = {
    requestId: string;
    recipient: Party & { accountNumber: string };
    amount: number;
    note: string | null;
};
type Receipt = Omit<Review, 'requestId'> & {
    reference: string;
    walletBalance: number;
};

type ApiError = { message?: string; errors?: Record<string, string[]> };

const networkError =
    'Chưa nhận được phản hồi. Hãy kiểm tra sao kê trước khi thử lại.';

function accountDigits(value: string) {
    return value.replace(/[\s-]/g, '');
}

async function post<T>(url: string, data: object, token: string) {
    const response = await fetch(url, {
        method: 'POST',
        signal: AbortSignal.timeout(20000),
        headers: {
            Accept: 'application/json',
            'Content-Type': 'application/json',
            'X-CSRF-TOKEN': token,
        },
        body: JSON.stringify(data),
    });
    if (response.ok)
        return { ok: true as const, data: (await response.json()) as T };

    const error: ApiError = response.headers
        .get('content-type')
        ?.includes('json')
        ? await response.json()
        : {};
    if (response.status === 401 || response.status === 419)
        error.message =
            'Phiên đăng nhập đã hết hạn. Hãy tải lại trang để tiếp tục.';
    if (response.status >= 500) error.message = networkError;
    if (response.status === 429)
        error.message = 'Bạn đã gửi nhiều yêu cầu. Hãy thử lại sau ít phút.';
    const message =
        Object.values(error.errors ?? {})[0]?.[0] ??
        error.message ??
        networkError;

    return {
        ok: false as const,
        error,
        message,
        uncertain: response.status >= 500,
    };
}

export function TransferDialog({
    csrfToken,
    maxTransfer,
    account,
    blocked = false,
    recipient,
}: {
    csrfToken: string;
    maxTransfer: number;
    account: Party & { accountNumber: string };
    blocked?: boolean;
    recipient?: Party & { accountNumber: string };
}) {
    const { vietcoinBalance } = usePage().props;
    const limit = Math.min(vietcoinBalance ?? 0, maxTransfer);
    const [open, setOpen] = useState(false);
    const [busy, setBusy] = useState(false);
    const [uncertain, setUncertain] = useState(false);
    const [error, setError] = useState<string>();
    const [review, setReview] = useState<Review>();
    const [receipt, setReceipt] = useState<Receipt>();
    const lock = useRef(false);
    const formId = useId();
    const emptyFields = {
        account: recipient?.accountNumber ?? '',
        amount: '',
        note: '',
    };
    const form = useForm<TransferFields>({ defaultValues: emptyFields });

    function changeOpen(next: boolean) {
        if (lock.current) return;
        setOpen(next);
        if (!next && receipt) {
            setReceipt(undefined);
            setReview(undefined);
            setError(undefined);
            form.reset(emptyFields);
        }
    }

    async function checkRecipient(fields: TransferFields) {
        if (lock.current) return;
        lock.current = true;
        setBusy(true);
        setError(undefined);
        try {
            const result = await post<Review>(
                preview.url(),
                {
                    account: accountDigits(fields.account),
                    amount: Number(fields.amount),
                    note: fields.note.trim() || null,
                },
                csrfToken,
            );
            if (result.ok) {
                setReview(result.data);
                return;
            }
            const fieldErrors = result.error.errors;
            if (fieldErrors) {
                for (const key of ['account', 'amount', 'note'] as const) {
                    const message = fieldErrors[key]?.[0];
                    if (message) form.setError(key, { message });
                }
            } else {
                setError(result.message);
            }
        } catch {
            setError(networkError);
        } finally {
            lock.current = false;
            setBusy(false);
        }
    }

    async function confirmTransfer() {
        if (lock.current || !review) return;
        lock.current = true;
        setBusy(true);
        setError(undefined);
        try {
            const result = await post<Receipt>(
                send.url(),
                {
                    requestId: review.requestId,
                    account: review.recipient.accountNumber,
                    amount: review.amount,
                    note: review.note,
                },
                csrfToken,
            );
            if (!result.ok) {
                setUncertain((previous) => previous || result.uncertain);
                setError(result.message);
                return;
            }
            setUncertain(false);
            setReceipt(result.data);
            updateVietcoinBalance(result.data.walletBalance);
            if (recipient) {
                router.reload({
                    only: ['players', 'stats', 'vietcoinBalance'],
                });
                return;
            }
            router.get(
                index.url(),
                {},
                {
                    only: ['entries', 'statement', 'totals', 'vietcoinBalance'],
                    preserveState: true,
                    preserveScroll: true,
                    replace: true,
                },
            );
        } catch {
            setUncertain(true);
            setError(networkError);
        } finally {
            lock.current = false;
            setBusy(false);
        }
    }

    const transaction = receipt ?? review;

    return (
        <Modal
            title={
                receipt
                    ? 'Chuyển khoản thành công'
                    : review
                      ? 'Xác nhận chuyển khoản'
                      : 'Chuyển khoản Vietcoin'
            }
            description={
                review && !receipt
                    ? 'Kiểm tra người nhận và số tiền trước khi xác nhận.'
                    : recipient && !receipt
                      ? `Người nhận: ${recipient.name} · ID ${recipient.userId}`
                      : undefined
            }
            open={open}
            onOpenChange={changeOpen}
            trigger={
                <Button
                    icon={Send}
                    fullWidth={!recipient}
                    size={recipient ? 'sm' : 'md'}
                    disabled={blocked}
                    title={
                        blocked ? 'Trả hết dư nợ để chuyển khoản' : undefined
                    }
                >
                    Chuyển khoản
                </Button>
            }
            footer={
                receipt ? (
                    <Button onClick={() => changeOpen(false)}>
                        {recipient ? 'Đóng' : 'Về sao kê'}
                    </Button>
                ) : review ? (
                    <>
                        <Button
                            variant="outline"
                            disabled={busy || uncertain}
                            onClick={() => {
                                setReview(undefined);
                                setError(undefined);
                            }}
                        >
                            Sửa thông tin
                        </Button>
                        <Button
                            icon={Send}
                            loading={busy}
                            onClick={() => void confirmTransfer()}
                        >
                            Xác nhận chuyển
                        </Button>
                    </>
                ) : (
                    <>
                        <Button
                            variant="outline"
                            disabled={busy}
                            onClick={() => changeOpen(false)}
                        >
                            Hủy
                        </Button>
                        <Button
                            icon={ArrowRight}
                            type="submit"
                            form={formId}
                            loading={busy}
                        >
                            Kiểm tra giao dịch
                        </Button>
                    </>
                )
            }
        >
            {transaction ? (
                <Stack gap="md">
                    <div
                        className="vietcoin-transfer-amount"
                        data-success={Boolean(receipt) || undefined}
                    >
                        <span aria-hidden="true">
                            {receipt ? <Check size={22} /> : <Send size={20} />}
                        </span>
                        <Text size="xl" weight="bold">
                            {coinAmount(transaction.amount)}
                        </Text>
                    </div>
                    <dl className="vietcoin-details">
                        <div>
                            <dt>Từ tài khoản</dt>
                            <dd>
                                <PartyInfo party={account} />
                            </dd>
                        </div>
                        <div>
                            <dt>Người nhận</dt>
                            <dd>
                                <PartyInfo party={transaction.recipient} />
                            </dd>
                        </div>
                        {transaction.note && (
                            <div>
                                <dt>Nội dung</dt>
                                <dd>{transaction.note}</dd>
                            </div>
                        )}
                        {receipt && (
                            <>
                                <div>
                                    <dt>Mã giao dịch</dt>
                                    <dd className="vietcoin-reference">
                                        {receipt.reference}
                                    </dd>
                                </div>
                                <div>
                                    <dt>Số dư hiện tại</dt>
                                    <dd>{coinAmount(receipt.walletBalance)}</dd>
                                </div>
                            </>
                        )}
                    </dl>
                    <FormError message={error} />
                </Stack>
            ) : (
                <form
                    id={formId}
                    noValidate
                    onSubmit={form.handleSubmit(checkRecipient)}
                >
                    <Stack gap="md">
                        <Input
                            label="Số tài khoản người nhận"
                            icon={Wallet}
                            inputMode="numeric"
                            autoComplete="off"
                            maxLength={17}
                            placeholder="12 chữ số"
                            readOnly={busy || Boolean(recipient)}
                            error={form.formState.errors.account?.message}
                            {...form.register('account', {
                                validate: (value) => {
                                    const number = accountDigits(value);
                                    if (!/^\d{12}$/.test(number))
                                        return 'Nhập số tài khoản gồm 12 chữ số.';
                                    return (
                                        number !== account.accountNumber ||
                                        'Hãy nhập số tài khoản của người nhận.'
                                    );
                                },
                            })}
                        />
                        <Controller
                            name="amount"
                            control={form.control}
                            rules={{
                                validate: (value) => {
                                    const text = value.trim();
                                    const amount = Number(text);
                                    if (!/^\d+$/.test(text) || amount < 1)
                                        return 'Nhập số Vietcoin nguyên lớn hơn 0.';
                                    return (
                                        amount <= limit ||
                                        `Bạn có thể chuyển tối đa ${coinAmount(limit)}.`
                                    );
                                },
                            }}
                            render={({ field }) => (
                                <MoneyInput
                                    label="Số tiền chuyển"
                                    readOnly={busy}
                                    placeholder="Nhập số Vietcoin"
                                    description={`Số dư khả dụng ${coinAmount(vietcoinBalance ?? 0)}`}
                                    error={
                                        form.formState.errors.amount?.message
                                    }
                                    {...field}
                                    maximum={limit}
                                />
                            )}
                        />
                        <Input
                            label="Nội dung chuyển khoản"
                            maxLength={140}
                            autoComplete="off"
                            readOnly={busy}
                            placeholder="Không bắt buộc"
                            error={form.formState.errors.note?.message}
                            {...form.register('note', {
                                maxLength: {
                                    value: 140,
                                    message: 'Nội dung tối đa 140 ký tự.',
                                },
                            })}
                        />
                        <FormError message={error} />
                    </Stack>
                </form>
            )}
        </Modal>
    );
}
