import { usePage } from '@inertiajs/react';
import { ArrowDown, Coins, Eye, Flame, Plus } from 'lucide-react';
import { useId, useState } from 'react';
import { Controller, useForm, useWatch } from 'react-hook-form';
import { Button, MoneyInput, Modal, Stack, Text } from '@/components';
import { FormError } from '@/components/form-error';
import { coinAmount } from '@/components/vietcoin';
import type { LiengGame, Move } from './types';

export function LiengBetActions({
    game,
    busy,
    error,
    onPlay,
}: {
    game: LiengGame;
    busy: boolean;
    error?: string;
    onPlay: (action: Move, amount?: number) => Promise<boolean>;
}) {
    const [dialog, setDialog] = useState<'raise' | 'all-in'>();
    const id = useId();
    const { call, raise, fold, 'all-in': allIn } = game.actions;
    const shortCall = call !== undefined && call < game.toCall;
    const amountLabel = (amount: number) =>
        game.stake > 0 ? coinAmount(amount) : `${amount} điểm`;
    const form = useForm({ defaultValues: { amount: String(raise ?? '') } });
    const balance = usePage().props.vietcoinBalance;
    const raiseAmount = Number(
        useWatch({ control: form.control, name: 'amount' }),
    );
    const contribution = dialog === 'raise' ? raiseAmount : allIn;
    const paidGame = game.stake > 0 && balance != null;
    const open = dialog === 'raise' ? raise !== undefined : allIn !== undefined;

    const submit = form.handleSubmit(async ({ amount }) => {
        if (await onPlay('raise', Number(amount))) setDialog(undefined);
    });

    return (
        <div className="lieng-moves" aria-label="Thao tác lượt của bạn">
            <Button
                icon={call === undefined ? Eye : Coins}
                variant="outline"
                disabled={
                    busy ||
                    shortCall ||
                    (call === undefined && game.actions.check === undefined)
                }
                onClick={() =>
                    void onPlay(call === undefined ? 'check' : 'call', call)
                }
            >
                {call === undefined
                    ? 'Xem'
                    : `Theo ${amountLabel(game.toCall)}`}
            </Button>
            <Button
                icon={Plus}
                disabled={busy || raise === undefined}
                onClick={() => {
                    form.reset({ amount: String(raise ?? '') });
                    setDialog('raise');
                }}
            >
                Tố
            </Button>
            <Button
                className="lieng-all-in"
                icon={Flame}
                variant="secondary"
                disabled={busy || allIn === undefined}
                onClick={() => setDialog('all-in')}
            >
                Tất tay
            </Button>
            <Button
                className="lieng-fold"
                icon={ArrowDown}
                variant="outline"
                disabled={busy || fold === undefined}
                onClick={() => void onPlay('fold')}
            >
                Úp bài
            </Button>
            {dialog && open && allIn !== undefined && (
                <Modal
                    open
                    onOpenChange={(value) => {
                        if (!value && !busy) setDialog(undefined);
                    }}
                    title={
                        dialog === 'raise' ? 'Tố tùy chọn' : 'Xác nhận tất tay'
                    }
                    size="sm"
                    className={paidGame ? 'game-money-dialog' : undefined}
                    footer={
                        dialog === 'raise' ? (
                            <Button form={id} type="submit" loading={busy}>
                                Xác nhận tố
                            </Button>
                        ) : (
                            <Button
                                icon={Flame}
                                loading={busy}
                                onClick={async () => {
                                    if (await onPlay('all-in', allIn))
                                        setDialog(undefined);
                                }}
                            >
                                {allIn > 0
                                    ? `Tất tay ${amountLabel(allIn)}`
                                    : 'Dùng phần đã góp'}
                            </Button>
                        )
                    }
                >
                    <div className={paidGame ? 'game-money-fields' : undefined}>
                        {paidGame && (
                            <div className="game-money-summary" role="status">
                                <span>Số dư</span>
                                <strong>{coinAmount(balance)}</strong>
                                {contribution !== undefined &&
                                    Number.isSafeInteger(contribution) &&
                                    contribution >=
                                        (dialog === 'raise'
                                            ? (raise ?? 0)
                                            : 0) &&
                                    contribution <=
                                        Math.min(balance, allIn) && (
                                        <>
                                            <span>Còn lại sau khi góp</span>
                                            <strong>
                                                {coinAmount(
                                                    balance - contribution,
                                                )}
                                            </strong>
                                        </>
                                    )}
                            </div>
                        )}
                        {dialog === 'raise' && raise !== undefined ? (
                            <form id={id} noValidate onSubmit={submit}>
                                <Stack gap="sm">
                                    <Controller
                                        name="amount"
                                        control={form.control}
                                        rules={{
                                            validate: (value) =>
                                                (/^\d+$/.test(value.trim()) &&
                                                    Number(value) >= raise &&
                                                    Number(value) <= allIn) ||
                                                `Nhập số nguyên từ ${raise} đến ${allIn}.`,
                                        }}
                                        render={({ field }) => (
                                            <MoneyInput
                                                label="Số tiền góp thêm"
                                                description={`Từ ${amountLabel(raise)} đến ${amountLabel(allIn)}. Đã gồm phần cần theo.`}
                                                error={
                                                    form.formState.errors.amount
                                                        ?.message
                                                }
                                                {...field}
                                                minimum={raise}
                                                maximum={allIn}
                                            />
                                        )}
                                    />
                                    <FormError message={error} />
                                </Stack>
                            </form>
                        ) : (
                            <Stack gap="sm">
                                <Text size="sm">
                                    {allIn > 0
                                        ? `Góp thêm ${amountLabel(allIn)} để tất tay. Bạn chỉ tranh phần cược tương ứng với số tiền đã góp. Phần vượt mức có người theo sẽ được hoàn.`
                                        : 'Bạn đã hết số dư khả dụng và sẽ so bài bằng phần đã góp.'}
                                </Text>
                                <FormError message={error} />
                            </Stack>
                        )}
                    </div>
                </Modal>
            )}
        </div>
    );
}
