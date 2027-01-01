import { router, usePage } from '@inertiajs/react';
import {
    ArrowDown,
    ArrowDownLeft,
    ArrowUpRight,
    Copy,
    Gift,
    Wallet,
} from 'lucide-react';
import { useState } from 'react';
import { Button, Card, GameLogo, Stack, Text, toast } from '@/components';
import { ArcadeLayout } from '@/components/arcade-layout';
import { coinAmount } from '@/components/vietcoin';
import { LiengWalletLoans } from '@/components/vietcoin/lieng-loans';
import type { LiengWalletLoan } from '@/components/vietcoin/lieng-loans';
import { VietcoinStatement } from '@/components/vietcoin/statement';
import { formatAccount } from '@/components/vietcoin/statement-types';
import type {
    Party,
    StatementEntry,
    StatementPage,
} from '@/components/vietcoin/statement-types';
import { TransferDialog } from '@/components/vietcoin/transfer-dialog';
import { claim } from '@/routes/vietcoin';

export default function VietcoinWallet({
    account,
    csrfToken,
    maxTransfer,
    openingBalance,
    totals,
    guestReward,
    claimStatus,
    entries,
    statement,
    liengLoans,
    debtBalance,
}: {
    account: Party & { accountNumber: string };
    csrfToken: string;
    maxTransfer: number;
    openingBalance: number;
    totals: { incoming: number; outgoing: number };
    guestReward: number | null;
    claimStatus: string | null;
    entries: StatementEntry[];
    statement: StatementPage;
    liengLoans: LiengWalletLoan[];
    debtBalance: number;
}) {
    const { vietcoinBalance, errors } = usePage().props;
    const [processing, setProcessing] = useState(false);

    function claimReward() {
        router.post(
            claim.url(),
            {},
            {
                preserveScroll: true,
                onStart: () => setProcessing(true),
                onFinish: () => setProcessing(false),
            },
        );
    }

    async function copyAccount() {
        try {
            await navigator.clipboard.writeText(account.accountNumber);
            toast('Đã sao chép số tài khoản', { variant: 'success' });
        } catch {
            toast('Hãy chọn và sao chép số trên thẻ.');
        }
    }

    return (
        <ArcadeLayout title="Ví Vietcoin">
            <div className="vietcoin-page">
                <header className="vietcoin-title-bar">
                    <Text as="h1" size="display" weight="bold">
                        Ví Vietcoin
                    </Text>
                    <Button
                        asChild
                        variant="outline"
                        size="sm"
                        icon={ArrowDown}
                    >
                        <a href="#vietcoin-statement-title">Xem sao kê</a>
                    </Button>
                </header>

                <div className="vietcoin-overview">
                    <Card
                        className="vietcoin-bank-card"
                        padding="none"
                        gap="none"
                        aria-label="Thẻ tài khoản Vietcoin"
                    >
                        <div className="vietcoin-bank-top">
                            <GameLogo />
                            <span className="vietcoin-bank-mark">Vietcoin</span>
                        </div>
                        <div className="vietcoin-bank-number">
                            <Text size="sm">Số tài khoản</Text>
                            <div>
                                <span className="vietcoin-account-text">
                                    {formatAccount(account.accountNumber)}
                                </span>
                                <Button
                                    variant="outline"
                                    size="sm"
                                    iconOnly
                                    icon={Copy}
                                    aria-label="Sao chép số tài khoản"
                                    title="Sao chép số tài khoản"
                                    onClick={() => void copyAccount()}
                                />
                            </div>
                        </div>
                        <div className="vietcoin-bank-holder">
                            <Text size="sm">Chủ tài khoản</Text>
                            <Text weight="bold">{account.name}</Text>
                        </div>
                    </Card>
                    <Card className="vietcoin-wallet-overview">
                        <Stack gap="xs">
                            <Text
                                className="portal-inline-icon"
                                size="sm"
                                tone="muted"
                                weight="bold"
                            >
                                <Wallet size={17} aria-hidden="true" /> Số dư
                                khả dụng
                            </Text>
                            <Text
                                weight="bold"
                                className="vietcoin-wallet-balance"
                            >
                                {coinAmount(vietcoinBalance ?? 0)}
                            </Text>
                        </Stack>
                        <Stack gap="xs">
                            <Stack direction="row" justify="between">
                                <Text size="sm" className="portal-inline-icon">
                                    <ArrowDownLeft
                                        size={16}
                                        aria-hidden="true"
                                    />{' '}
                                    Tổng tiền vào
                                </Text>
                                <Text
                                    weight="bold"
                                    className="wrap-anywhere tabular-nums"
                                >
                                    {coinAmount(totals.incoming)}
                                </Text>
                            </Stack>
                            <Stack direction="row" justify="between">
                                <Text size="sm" className="portal-inline-icon">
                                    <ArrowUpRight
                                        size={16}
                                        aria-hidden="true"
                                    />{' '}
                                    Tổng tiền ra
                                </Text>
                                <Text
                                    weight="bold"
                                    className="wrap-anywhere tabular-nums"
                                >
                                    {coinAmount(totals.outgoing)}
                                </Text>
                            </Stack>
                            <Text size="sm" tone="muted">
                                Toàn bộ sao kê, gồm cả tiền giữ và hoàn cược.
                            </Text>
                        </Stack>
                        <TransferDialog
                            account={account}
                            csrfToken={csrfToken}
                            maxTransfer={maxTransfer}
                            blocked={debtBalance > 0}
                        />
                        <Text size="sm" tone="muted">
                            Vietcoin dùng trong Game Việt.
                        </Text>
                    </Card>
                </div>

                {guestReward !== null && (
                    <Card title="Thưởng ván chơi thử">
                        <Stack gap="sm">
                            <Text>
                                Nhận một lần {coinAmount(guestReward)} cho ván
                                thắng máy khi chơi thử.
                            </Text>
                            <Button
                                icon={Gift}
                                loading={processing}
                                onClick={claimReward}
                            >
                                Nhận {coinAmount(guestReward)}
                            </Button>
                        </Stack>
                    </Card>
                )}
                {claimStatus && <Text role="status">{claimStatus}</Text>}
                {errors.reward && <Text role="alert">{errors.reward}</Text>}
                <Card title="Dư nợ">
                    <Stack gap="xs">
                        <Text weight="bold">{coinAmount(debtBalance)}</Text>
                        {debtBalance > 0 && (
                            <Text size="sm" tone="muted">
                                Ví tự trả khi có tiền vào và đủ số dư trả khoản
                                vay. Chuyển khoản mở lại sau khi hết dư nợ.
                            </Text>
                        )}
                    </Stack>
                </Card>
                <LiengWalletLoans
                    loans={liengLoans}
                    balance={vietcoinBalance ?? 0}
                />
                <VietcoinStatement entries={entries} statement={statement} />
                <Text size="sm" tone="muted">
                    ID tài khoản {account.userId} · Số dư khởi tạo{' '}
                    {coinAmount(openingBalance)}
                </Text>
            </div>
        </ArcadeLayout>
    );
}
