import { Link, router, usePage } from '@inertiajs/react';
import {
    Bot,
    ChevronLeft,
    ChevronRight,
    LockKeyhole,
    LockKeyholeOpen,
    ReceiptText,
    Search,
    ShieldCheck,
    ShieldAlert,
    RefreshCw,
    UsersRound,
    Wallet,
} from 'lucide-react';
import { useState } from 'react';
import { useForm } from 'react-hook-form';
import {
    Button,
    Card,
    Grid,
    Input,
    Modal,
    Stack,
    Text,
    toast,
} from '@/components';
import { AdminLive } from '@/components/admin-live';
import { ArcadeLayout } from '@/components/arcade-layout';
import { UserAvatar } from '@/components/user-avatar';
import { coinAmount } from '@/components/vietcoin';
import { formatAccount } from '@/components/vietcoin/statement-types';
import type { Party } from '@/components/vietcoin/statement-types';
import { TransferDialog } from '@/components/vietcoin/transfer-dialog';
import { access, audit as runAudit, index, journal } from '@/routes/admin';
import { index as wallet } from '@/routes/vietcoin';

type Account = Party & { userId: number; accountNumber: string };
const gameNames = {
    chess: 'Cờ vua',
    xiangqi: 'Cờ tướng',
    pool: 'Bi-a 8 bóng',
    lieng: 'Liêng',
    phom: 'Phỏm',
} as const;
type BotSeat = {
    id: string;
    name: string;
    game: keyof typeof gameNames;
    performance: {
        wins: number;
        draws: number;
        losses: number;
        level: string;
        lossRate: number | null;
        focus: number;
    };
    reserved: number;
    cash: number;
    net: number;
    exposure: number;
    bps: number;
    limit: number;
};
type Player = Account & {
    email: string;
    balance: number;
    debt: number;
    blocked: boolean;
};
const auditLabels = {
    bot: 'Số dư hoặc quyết toán máy không khớp',
    treasury: 'Cấp vốn hoặc thu hồi không khớp',
    bonus: 'Thưởng chơi thử không khớp',
    balance: 'Số dư ví khác sao kê',
    ledger: 'Bút toán bất thường',
    transfer: 'Chuyển khoản không khớp',
    wager: 'Tiền giữ hoặc trả khác kết quả ván',
    cluster: 'Nhận tiền từ nhiều tài khoản mới trong 24 giờ',
};

type Props = {
    audit: {
        checkedAt: string;
        wallets: number;
        entries: number;
        total: number;
        findings: {
            reason: keyof typeof auditLabels;
            userId: number;
            reference: string | null;
            difference: number | null;
        }[];
    };
    account: Account;
    csrfToken: string;
    maxTransfer: number;
    transferBlocked: boolean;
    players: Player[];
    stats: {
        totals: { incoming: number; outgoing: number };
        total: number;
        blocked: number;
        reserved: number;
        legacyReserved: number;
        legacyHolds: {
            id: string;
            game: keyof typeof gameNames;
            reserved: number;
            expiresAt: string | null;
        }[];
        capital: number;
        botCash: number;
        botNet: number;
        bots: BotSeat[];
    };
    filters: { q: string; status: string };
    pagination: {
        current: number;
        last: number;
        total: number;
        previous: string | null;
        next: string | null;
    };
};

const statuses = [
    ['', 'Tất cả'],
    ['active', 'Đang hoạt động'],
    ['blocked', 'Đã khóa'],
] as const;

function Accountant({ audit }: Pick<Props, 'audit'>) {
    const [busy, setBusy] = useState(false);
    const Icon = audit.total ? ShieldAlert : ShieldCheck;
    return (
        <Card gap="sm">
            <Stack direction="row" justify="between">
                <Text as="h2" weight="bold" className="portal-inline-icon">
                    <Icon size={19} aria-hidden="true" /> Bot kế toán
                </Text>
                <Button
                    variant="outline"
                    size="sm"
                    icon={RefreshCw}
                    loading={busy}
                    onClick={() =>
                        router.post(
                            runAudit.url(),
                            {},
                            {
                                only: ['audit'],
                                preserveScroll: true,
                                onStart: () => setBusy(true),
                                onFinish: () => setBusy(false),
                            },
                        )
                    }
                >
                    Đối soát ngay
                </Button>
            </Stack>
            <Text size="sm" tone="muted">
                {new Date(audit.checkedAt).toLocaleString('vi-VN')} ·{' '}
                {audit.wallets.toLocaleString('vi-VN')} ví ·{' '}
                {audit.entries.toLocaleString('vi-VN')} bút toán · Đối soát khi
                có thay đổi
            </Text>
            <Text weight="semibold" role="status">
                {audit.total
                    ? `${audit.total} cảnh báo cần kiểm tra`
                    : 'Chưa phát hiện bất thường'}
            </Text>
            <Button asChild size="sm" variant="outline" icon={ReceiptText}>
                <Link href={journal.url()}>Sổ giao dịch</Link>
            </Button>
            {audit.findings.map(({ reason, userId, reference, difference }) => (
                <Text
                    key={`${reason}-${userId}-${reference}`}
                    size="sm"
                    className="wrap-anywhere"
                >
                    <Link
                        className="portal-text-link"
                        href={index.url({ query: { q: '#' + userId } })}
                    >
                        ID {userId}
                    </Link>
                    {' · '}
                    {auditLabels[reason]}
                    {reference &&
                        (reason === 'cluster'
                            ? ` · ${reference} người gửi`
                            : ` · #${reference}`)}
                    {difference !== null &&
                        difference !== 0 &&
                        ` · Lệch ${difference > 0 ? '+' : ''}${coinAmount(difference)}`}
                </Text>
            ))}
            {audit.total > audit.findings.length && (
                <Text tone="muted" size="sm">
                    Đang hiển thị {audit.findings.length} cảnh báo đầu tiên.
                </Text>
            )}
        </Card>
    );
}

function BotFunding({ stats }: Pick<Props, 'stats'>) {
    return (
        <Modal
            title="Quỹ và phong độ máy"
            size="lg"
            description="Bot kế toán cấp vốn riêng cho từng máy theo kết quả từ 10 ván có cược. Hạn mức áp dụng trên tất cả các bàn. Vốn còn lại và lãi được thu khi rời bàn hoặc hết phiên."
            trigger={
                <Button size="sm" variant="outline" icon={Bot}>
                    Xem {stats.bots.length} máy
                </Button>
            }
        >
            <Stack gap="lg">
                <Text weight="semibold">
                    Vốn tính hạn mức · {coinAmount(stats.capital)}
                </Text>
                {Object.entries(gameNames).map(([game, title]) => {
                    const bots = stats.bots.filter((bot) => bot.game === game);
                    const total = bots.reduce(
                        (sum, bot) => sum + bot.reserved,
                        0,
                    );
                    return (
                        <Stack key={game} gap="sm">
                            <Stack direction="row" justify="between" gap="xs">
                                <Text weight="bold">{title}</Text>
                                <Text weight="bold">{coinAmount(total)}</Text>
                            </Stack>
                            {bots.map((bot) => (
                                <Stack key={bot.id} gap="xs">
                                    <Stack
                                        direction="row"
                                        justify="between"
                                        gap="xs"
                                    >
                                        <Text size="sm">
                                            <Link
                                                className="portal-text-link"
                                                href={journal.url({
                                                    query: { q: bot.id },
                                                })}
                                            >
                                                {bot.name} · {bot.id}
                                            </Link>
                                        </Text>
                                        <Text
                                            size="sm"
                                            tone={
                                                bot.reserved
                                                    ? 'highlight'
                                                    : 'muted'
                                            }
                                        >
                                            Đang cược {coinAmount(bot.reserved)}
                                        </Text>
                                    </Stack>
                                    <Text size="sm" tone="muted">
                                        Đã dùng {coinAmount(bot.exposure)} /{' '}
                                        {coinAmount(bot.limit)} (
                                        {(bot.bps / 100).toLocaleString(
                                            'vi-VN',
                                        )}
                                        %)
                                    </Text>
                                    <Text size="sm">
                                        Khả dụng {coinAmount(bot.cash)} · Lãi/lỗ{' '}
                                        {coinAmount(bot.net)}
                                    </Text>
                                    <Text size="sm" tone="muted">
                                        {bot.performance.wins} thắng ·{' '}
                                        {bot.performance.draws} hòa ·{' '}
                                        {bot.performance.losses} thua
                                    </Text>
                                    <Text size="sm" weight="semibold">
                                        Tỷ lệ thua{' '}
                                        {bot.performance.lossRate === null
                                            ? '—'
                                            : bot.performance.lossRate.toLocaleString(
                                                  'vi-VN',
                                              ) + '%'}{' '}
                                        · {bot.performance.level}
                                    </Text>
                                </Stack>
                            ))}
                        </Stack>
                    );
                })}
                {stats.legacyReserved > 0 && (
                    <Stack gap="sm">
                        <Text weight="bold">
                            Cọc từ ván cũ chờ quyết toán ·{' '}
                            {coinAmount(stats.legacyReserved)}
                        </Text>
                        <Text tone="muted" size="sm">
                            Khoản này được giữ trực tiếp từ ví quản trị trước
                            khi tách quỹ máy. Chọn mã ván để xem sao kê.
                        </Text>
                        {stats.legacyHolds.map((hold) => (
                            <Stack key={hold.id} gap="xs">
                                <Text size="sm">
                                    <Link
                                        className="portal-text-link"
                                        href={journal.url({
                                            query: { q: hold.id },
                                        })}
                                    >
                                        {gameNames[hold.game]} ·{' '}
                                        {hold.id.slice(0, 8)}
                                    </Link>{' '}
                                    · {coinAmount(hold.reserved)}
                                </Text>
                                <Text size="sm" tone="muted">
                                    {hold.expiresAt
                                        ? 'Hạn phiên · ' +
                                          new Date(
                                              hold.expiresAt,
                                          ).toLocaleString('vi-VN')
                                        : 'Chờ phòng online quyết toán'}
                                </Text>
                            </Stack>
                        ))}
                    </Stack>
                )}
                <Stack direction="row" justify="between" gap="xs">
                    <Text weight="bold">Tổng cược quỹ máy</Text>
                    <Text weight="bold">{coinAmount(stats.reserved)}</Text>
                </Stack>
            </Stack>
        </Modal>
    );
}

function AccountAccess({ player }: { player: Player }) {
    const [open, setOpen] = useState(false);
    const [busy, setBusy] = useState(false);
    const action = player.blocked ? 'Mở khóa' : 'Khóa';
    function confirm() {
        router.patch(
            access.url(player.userId),
            { blocked: !player.blocked },
            {
                preserveScroll: true,
                onStart: () => setBusy(true),
                onFinish: () => setBusy(false),
                onSuccess: () => {
                    setOpen(false);
                    toast(
                        player.blocked
                            ? 'Đã mở khóa tài khoản'
                            : 'Đã khóa tài khoản',
                        { variant: 'success' },
                    );
                },
            },
        );
    }
    return (
        <Modal
            open={open}
            onOpenChange={(value) => {
                if (!busy) setOpen(value);
            }}
            title={action + ' tài khoản?'}
            trigger={
                <Button
                    size="sm"
                    variant="outline"
                    icon={player.blocked ? LockKeyholeOpen : LockKeyhole}
                >
                    {action}
                </Button>
            }
            footer={
                <>
                    <Button
                        variant="outline"
                        disabled={busy}
                        onClick={() => setOpen(false)}
                    >
                        Hủy
                    </Button>
                    <Button
                        variant={player.blocked ? 'primary' : 'danger'}
                        loading={busy}
                        onClick={confirm}
                    >
                        {action} tài khoản
                    </Button>
                </>
            }
        >
            <Stack gap="sm">
                <Text weight="bold">
                    {player.name} · ID {player.userId}
                </Text>
                <Text tone="muted">
                    {player.blocked
                        ? 'Người chơi có thể đăng nhập lại và sử dụng ví.'
                        : 'Người chơi sẽ bị đăng xuất và không thể đăng nhập lại cho tới khi bạn mở khóa. Số dư được giữ nguyên.'}
                </Text>
            </Stack>
        </Modal>
    );
}

export default function Admin({
    audit,
    account,
    csrfToken,
    maxTransfer,
    transferBlocked,
    players,
    stats,
    filters,
    pagination,
}: Props) {
    const { vietcoinBalance } = usePage().props;
    const { register, handleSubmit, getValues } = useForm({
        defaultValues: { q: filters.q },
    });
    function filter(status: string) {
        router.get(
            index.url(),
            { q: getValues('q').trim(), status },
            { preserveScroll: true },
        );
    }

    return (
        <ArcadeLayout title="Quản trị">
            <div className="vietcoin-page">
                <header className="vietcoin-title-bar">
                    <div>
                        <Text as="h1" size="display" weight="bold">
                            Quản trị
                        </Text>
                        <AdminLive view="admin" />
                    </div>
                    <Button
                        asChild
                        size="sm"
                        variant="outline"
                        icon={ReceiptText}
                    >
                        <Link href={wallet.url()}>Sao kê Vietcoin</Link>
                    </Button>
                </header>
                <Grid columns={3} breakpoint="lg">
                    <Card gap="sm" className="h-full">
                        <Stack direction="row" gap="sm">
                            <Wallet size={18} />
                            <Text weight="semibold">Số dư khả dụng</Text>
                        </Stack>
                        <Text
                            size="lg"
                            weight="bold"
                            className="wrap-anywhere tabular-nums"
                        >
                            {coinAmount(vietcoinBalance ?? 0)}
                        </Text>
                        <Text size="sm" className="wrap-anywhere tabular-nums">
                            Tổng tiền vào · {coinAmount(stats.totals.incoming)}
                        </Text>
                        <Text size="sm" className="wrap-anywhere tabular-nums">
                            Tổng tiền ra · {coinAmount(stats.totals.outgoing)}
                        </Text>
                        <Text tone="muted" size="sm">
                            {account.name} ·{' '}
                            {formatAccount(account.accountNumber)}
                        </Text>
                    </Card>
                    <Card gap="sm" className="h-full">
                        <Stack direction="row" gap="sm">
                            <Bot size={18} />
                            <Text weight="semibold">Cược đang giữ cho máy</Text>
                        </Stack>
                        <Text
                            size="lg"
                            weight="bold"
                            className="wrap-anywhere tabular-nums"
                        >
                            {coinAmount(stats.reserved)}
                        </Text>
                        <Text size="sm">
                            Máy còn giữ · {coinAmount(stats.botCash)}
                        </Text>
                        <Text size="sm">
                            Lãi/lỗ chưa thu · {coinAmount(stats.botNet)}
                        </Text>
                        {stats.legacyReserved > 0 && (
                            <Text size="sm" weight="semibold">
                                Cọc ván cũ chờ quyết toán ·{' '}
                                {coinAmount(stats.legacyReserved)}
                            </Text>
                        )}
                        <BotFunding stats={stats} />
                    </Card>
                    <Card gap="sm" className="h-full">
                        <Stack direction="row" gap="sm">
                            <UsersRound size={18} />
                            <Text weight="semibold">Người chơi</Text>
                        </Stack>
                        <Text
                            size="lg"
                            weight="bold"
                            className="wrap-anywhere tabular-nums"
                        >
                            {stats.total.toLocaleString('vi-VN')}
                        </Text>
                        <Text tone="muted" size="sm">
                            {stats.total - stats.blocked} đang hoạt động ·{' '}
                            {stats.blocked} đã khóa
                        </Text>
                    </Card>
                </Grid>
                <Accountant audit={audit} />
                <Card gap="lg">
                    <Stack direction="row" justify="between">
                        <Text as="h2" size="lg" weight="bold">
                            Tài khoản người chơi
                        </Text>
                        <Text tone="muted" size="sm">
                            {pagination.total} kết quả
                        </Text>
                    </Stack>
                    <form
                        className="grid grid-cols-[minmax(0,1fr)_auto] items-end gap-2"
                        noValidate
                        onSubmit={handleSubmit(() => filter(filters.status))}
                    >
                        <Input
                            type="search"
                            label="Tìm người chơi"
                            placeholder="Tên, email, ID, số TK"
                            maxLength={100}
                            {...register('q')}
                        />
                        <Button icon={Search} type="submit">
                            Tìm
                        </Button>
                    </form>
                    <Stack direction="row" gap="xs">
                        {statuses.map(([key, label]) => (
                            <Button
                                key={key}
                                size="sm"
                                aria-pressed={filters.status === key}
                                variant={
                                    filters.status === key ? 'primary' : 'ghost'
                                }
                                onClick={() => filter(key)}
                            >
                                {label}
                            </Button>
                        ))}
                    </Stack>
                    {transferBlocked && (
                        <Text role="status">
                            Hãy trả hết dư nợ để mở lại chuyển khoản.
                        </Text>
                    )}
                    {players.length === 0 && (
                        <Text tone="muted" align="center">
                            Không tìm thấy người chơi phù hợp.
                        </Text>
                    )}
                    <ul className="divide-y divide-line">
                        {players.map((player) => (
                            <li
                                className="grid items-center gap-4 py-5 first:pt-0 last:pb-0 lg:grid-cols-[minmax(0,1fr)_minmax(0,0.8fr)_auto]"
                                key={player.userId}
                            >
                                <div className="flex min-w-0 items-center gap-3">
                                    <UserAvatar name={player.name} size="lg" />
                                    <Stack
                                        gap="xs"
                                        className="min-w-0 wrap-anywhere"
                                    >
                                        <Text weight="bold">
                                            {player.name}{' '}
                                            <span className="text-sm text-muted">
                                                #{player.userId}
                                            </span>
                                        </Text>
                                        <Text tone="muted" size="sm">
                                            {player.email}
                                        </Text>
                                        <Text size="sm">
                                            {formatAccount(
                                                player.accountNumber,
                                            )}
                                        </Text>
                                    </Stack>
                                </div>
                                <Stack gap="xs">
                                    <Text weight="bold">
                                        {coinAmount(player.balance)}
                                    </Text>
                                    <Text size="sm" tone="muted">
                                        Dư nợ {coinAmount(player.debt)}
                                    </Text>
                                    <span
                                        className={
                                            player.blocked
                                                ? 'text-sm text-danger'
                                                : 'text-sm text-success'
                                        }
                                    >
                                        {player.blocked
                                            ? 'Đã khóa'
                                            : 'Đang hoạt động'}
                                    </span>
                                </Stack>
                                <Stack direction="row" gap="sm">
                                    <TransferDialog
                                        account={account}
                                        recipient={player}
                                        csrfToken={csrfToken}
                                        maxTransfer={maxTransfer}
                                        blocked={transferBlocked}
                                    />
                                    <AccountAccess player={player} />
                                </Stack>
                            </li>
                        ))}
                    </ul>
                    {pagination.last > 1 && (
                        <Stack direction="row" justify="between">
                            <Button
                                variant="outline"
                                icon={ChevronLeft}
                                size="sm"
                                disabled={!pagination.previous}
                                onClick={() =>
                                    pagination.previous &&
                                    router.visit(pagination.previous)
                                }
                            >
                                Trước
                            </Button>
                            <Text size="sm">
                                Trang {pagination.current} / {pagination.last}
                            </Text>
                            <Button
                                variant="outline"
                                icon={ChevronRight}
                                size="sm"
                                disabled={!pagination.next}
                                onClick={() =>
                                    pagination.next &&
                                    router.visit(pagination.next)
                                }
                            >
                                Sau
                            </Button>
                        </Stack>
                    )}
                </Card>
            </div>
        </ArcadeLayout>
    );
}
