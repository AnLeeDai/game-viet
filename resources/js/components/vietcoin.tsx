import { updateVietcoinBalance } from '@/components/vietcoin/live-balance';
import { Link, usePage } from '@inertiajs/react';
import { Coins, Gift, Wallet } from 'lucide-react';
import { useState } from 'react';
import { Button, Input, Stack, Text } from '@/components';
import { index } from '@/routes/vietcoin';

export type Wager = {
    stake: number;
    status: 'held' | 'paid' | 'lost' | 'refunded';
    payout: number;
};

export type VietcoinPlayProps = {
    wager: Wager | null;
    walletBalance: number | null;
    guestReward: number | null;
    needsStakeChoice?: boolean;
};

const viNumber = new Intl.NumberFormat('vi-VN');

export function coinAmount(amount: number) {
    return `${viNumber.format(amount)} Vietcoin`;
}

export function usePlayVietcoin(initial: VietcoinPlayProps) {
    const [wager, setWager] = useState(initial.wager);
    const [guestReward, setGuestReward] = useState(initial.guestReward);
    const [awaitingStart, setAwaitingStart] = useState(
        initial.needsStakeChoice ?? false,
    );
    const balance = usePage().props.vietcoinBalance;

    function update(reply: Partial<VietcoinPlayProps>) {
        if (reply.wager !== undefined) setWager(reply.wager);
        if (reply.guestReward !== undefined) setGuestReward(reply.guestReward);
        if (
            reply.walletBalance !== undefined &&
            reply.walletBalance !== balance
        ) {
            updateVietcoinBalance(reply.walletBalance);
        }
    }

    return {
        wager,
        guestReward,
        awaitingStart,
        markStarted: () => setAwaitingStart(false),
        update,
    };
}

export function VietcoinBalance({ balance }: { balance: number }) {
    return (
        <Button
            asChild
            size="sm"
            icon={Coins}
            variant="outline"
            className="portal-wallet"
        >
            <Link
                href={index.url()}
                aria-label={`Ví Vietcoin · ${coinAmount(balance)}`}
                title={`Ví Vietcoin · ${coinAmount(balance)}`}
            >
                {viNumber.format(balance)}{' '}
                <span className="portal-wallet-unit">Vietcoin</span>
            </Link>
        </Button>
    );
}

export function useStakeLimit(reserveMultiplier = 1) {
    const { vietcoinBalance, vietcoinMaxStake } = usePage().props;
    return Math.min(
        Math.floor((vietcoinBalance ?? 0) / reserveMultiplier),
        vietcoinMaxStake,
    );
}

export function validateStake(value: string, limit: number): string | true {
    if (!/^\d+$/.test(value.trim()))
        return 'Nhập số Vietcoin nguyên từ 0 trở lên.';
    if (Number(value) > limit)
        return `Bạn có thể cược tối đa ${coinAmount(limit)}.`;
    return true;
}

export function StakeInput({
    value,
    onChange,
    disabled,
    error,
    reserveMultiplier = 1,
}: {
    value: string;
    onChange: (value: string) => void;
    disabled?: boolean;
    error?: string;
    reserveMultiplier?: number;
}) {
    const { vietcoinBalance } = usePage().props;
    const limit = useStakeLimit(reserveMultiplier);
    return (
        <Stack gap="xs">
            <Input
                name="stake"
                label={
                    reserveMultiplier > 1
                        ? 'Mức cọc Vietcoin'
                        : 'Mức cược Vietcoin'
                }
                icon={Coins}
                inputMode="numeric"
                autoComplete="off"
                value={value}
                onChange={(event) => onChange(event.currentTarget.value)}
                disabled={disabled}
                placeholder="Nhập số Vietcoin"
                error={error}
                description={
                    reserveMultiplier > 1
                        ? `Tất tay tối đa ${reserveMultiplier} lần mức cọc. Số dư ${coinAmount(vietcoinBalance ?? 0)}.`
                        : `Số dư ${coinAmount(vietcoinBalance ?? 0)}`
                }
            />
            <Stack direction="row" gap="xs">
                {[0, 500, 1000, 2000]
                    .filter((amount) => amount <= limit)
                    .map((amount) => (
                        <Button
                            key={amount}
                            type="button"
                            size="sm"
                            variant={
                                value === String(amount)
                                    ? 'secondary'
                                    : 'outline'
                            }
                            aria-pressed={value === String(amount)}
                            disabled={disabled}
                            onClick={() => onChange(String(amount))}
                        >
                            {amount === 0
                                ? 'Không cược'
                                : viNumber.format(amount)}
                        </Button>
                    ))}
            </Stack>
        </Stack>
    );
}

export function VietcoinMatchNotice({
    wager,
    guestReward,
}: {
    wager: Wager | null;
    guestReward: number | null;
}) {
    const user = usePage().props.auth.user;
    if (guestReward && !user) {
        return (
            <div className="vietcoin-notice" role="status">
                <Text weight="bold" className="portal-inline-icon">
                    <Gift size={17} aria-hidden="true" /> Bạn thắng ·{' '}
                    {coinAmount(guestReward)}
                </Text>
                <Button asChild size="sm" icon={Wallet}>
                    <Link href={index.url()}>Đăng nhập để nhận thưởng</Link>
                </Button>
            </div>
        );
    }

    if (!wager) return null;

    const message =
        wager.status === 'held'
            ? `Đang giữ ${coinAmount(wager.stake)}`
            : wager.status === 'refunded'
              ? `Đã hoàn ${coinAmount(wager.payout)}`
              : wager.payout > 0
                ? `Đã nhận ${coinAmount(wager.payout)}`
                : `Đã quyết toán cược ${coinAmount(wager.stake)}`;

    return (
        <div className="vietcoin-notice" role="status">
            <Text size="sm" weight="bold" className="portal-inline-icon">
                <Coins size={16} aria-hidden="true" /> {message}
            </Text>
        </div>
    );
}
