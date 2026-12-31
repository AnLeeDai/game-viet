import { router } from '@inertiajs/react';
import { Coins } from 'lucide-react';
import { useState } from 'react';
import { Button, Card, Modal, Stack, Text, toast } from '@/components';
import { FormError } from '@/components/form-error';
import { coinAmount } from '@/components/vietcoin';
import { repay } from '@/routes/vietcoin/lieng-loans';

export type LiengWalletLoan = {
    id: string;
    amount: number;
    roomCode: string;
    name: string;
    borrowed: boolean;
    payable: boolean;
};

export function LiengWalletLoans({
    loans,
    balance,
}: {
    loans: LiengWalletLoan[];
    balance: number;
}) {
    const [selection, setSelection] = useState<LiengWalletLoan>();
    const [busy, setBusy] = useState(false);
    const [error, setError] = useState<string>();

    if (!loans.length) return null;

    return (
        <Card title="Khoản vay Vietcoin từ bàn Liêng">
            <Stack gap="md">
                {loans.map((loan) => (
                    <Stack
                        direction="row"
                        justify="between"
                        key={loan.id}
                        gap="sm"
                    >
                        <Stack gap="xs">
                            <Text weight="bold">
                                {loan.borrowed ? 'Vay từ' : 'Cho vay'}{' '}
                                {loan.name} · {coinAmount(loan.amount)}
                            </Text>
                            <Text size="sm" tone="muted">
                                Phòng {loan.roomCode} · Không tính lãi
                            </Text>
                        </Stack>
                        {loan.payable && (
                            <Button
                                icon={Coins}
                                variant="outline"
                                disabled={busy || balance < loan.amount}
                                title={
                                    balance < loan.amount
                                        ? 'Số dư chưa đủ để trả khoản vay.'
                                        : undefined
                                }
                                onClick={() => {
                                    setError(undefined);
                                    setSelection(loan);
                                }}
                            >
                                Trả khoản vay
                            </Button>
                        )}
                    </Stack>
                ))}
                {selection && (
                    <Modal
                        open
                        onOpenChange={(open) => {
                            if (!open && !busy) setSelection(undefined);
                        }}
                        title="Xác nhận trả khoản vay"
                        description={`Chuyển ${coinAmount(selection.amount)} cho ${selection.name} để tất toán khoản vay từ bàn Liêng.`}
                        size="sm"
                        footer={
                            <Button
                                loading={busy}
                                onClick={() =>
                                    router.post(
                                        repay.url(selection.id),
                                        {},
                                        {
                                            preserveScroll: true,
                                            onStart: () => setBusy(true),
                                            onSuccess: () => {
                                                setSelection(undefined);
                                                toast(
                                                    'Đã trả khoản vay Vietcoin',
                                                    { variant: 'success' },
                                                );
                                            },
                                            onError: (errors) =>
                                                setError(
                                                    Object.values(errors)[0],
                                                ),
                                            onFinish: () => setBusy(false),
                                        },
                                    )
                                }
                            >
                                Xác nhận trả
                            </Button>
                        }
                    >
                        <FormError message={error} />
                    </Modal>
                )}
            </Stack>
        </Card>
    );
}
