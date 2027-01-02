import { updateVietcoinBalance } from '@/components/vietcoin/live-balance';
import { Link, usePage } from '@inertiajs/react';
import { Coins, Gift, Wallet } from 'lucide-react';
import { useState } from 'react';
import { Button, MoneyInput, Stack, Text } from '@/components';
import { index } from '@/routes/vietcoin';
import { moneySuggestions } from '@/components/money-input';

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

export function GameBalance() {
    const { vietcoinBalance } = usePage().props;
    if (vietcoinBalance == null) return null;
    const label = 'Số dư khả dụng ' + coinAmount(vietcoinBalance);
    return (
        <span
            className="game-balance"
            data-long={vietcoinBalance >= 10_000_000_000 || undefined}
            role="status"
            aria-label={label}
            title={label}
        >
            <Wallet aria-hidden size={17} />
            <span className="game-balance-label">Số dư</span>
            <strong>{viNumber.format(vietcoinBalance)}</strong>
            <span className="game-balance-unit">Vietcoin</span>
        </span>
    );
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

const commonStakes = [1000, 10000, 100000];

export function StakeInput({
    value,
    onChange,
    disabled,
    error,
    reserveMultiplier = 1,
    showBalance = true,
}: {
    value: string;
    onChange: (value: string) => void;
    disabled?: boolean;
    error?: string;
    reserveMultiplier?: number;
    showBalance?: boolean;
}) {
    const { vietcoinBalance } = usePage().props;
    const limit = useStakeLimit(reserveMultiplier);
    const suggestions = moneySuggestions(value, 1, limit);
    const current = Number(value);
    const selected = commonStakes.includes(current) ? [current] : [];
    const quickAmounts = suggestions.length
        ? [...selected, ...suggestions]
        : commonStakes;
    const stakes = [
        0,
        ...quickAmounts.filter((amount) => amount <= limit).slice(0, 3),
    ];
    const description = [
        reserveMultiplier > 1 &&
            'Giữ trước ' + reserveMultiplier + ' lần mức cọc mỗi ghế.',
        showBalance && 'Số dư ' + coinAmount(vietcoinBalance ?? 0),
    ]
        .filter(Boolean)
        .join(' ');
    return (
        <Stack gap="xs">
            <MoneyInput
                name="stake"
                label={
                    reserveMultiplier > 1
                        ? 'Mức cọc Vietcoin'
                        : 'Mức cược Vietcoin'
                }
                maximum={limit}
                value={value}
                onChange={onChange}
                disabled={disabled}
                placeholder="Nhập số Vietcoin"
                suggestionLimit={0}
                error={error}
                description={description || undefined}
            />
            <Stack direction="row" gap="xs" className="stake-options">
                {stakes.map((amount) => (
                    <Button
                        key={amount}
                        type="button"
                        size="sm"
                        variant={
                            value === String(amount) ? 'secondary' : 'outline'
                        }
                        aria-pressed={value === String(amount)}
                        disabled={disabled}
                        onClick={() => onChange(String(amount))}
                    >
                        {amount === 0
                            ? 'Không cược'
                            : amount.toLocaleString('en-US')}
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
                <Text weight="bold" size="sm" className="portal-inline-icon">
                    <Gift size={17} aria-hidden="true" /> Thưởng{' '}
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
                : `Đã thua ${coinAmount(wager.stake)}`;

    return (
        <div
            className="vietcoin-notice"
            role="status"
            data-status={wager.status}
        >
            <Text size="sm" weight="bold" className="portal-inline-icon">
                <Coins size={16} aria-hidden="true" /> {message}
            </Text>
        </div>
    );
}
