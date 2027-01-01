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
} from 'lucide-react';
import { useState } from 'react';
import { useForm } from 'react-hook-form';
import { Button, Card, Input, Modal, Stack, Text, toast } from '@/components';
import { BotDirectory, FinanceOverview } from '@/components/admin-finance';
import type { AdminStats } from '@/components/admin-finance';
import { AdminLive } from '@/components/admin-live';
import { ArcadeLayout } from '@/components/arcade-layout';
import { UserAvatar } from '@/components/user-avatar';
import { coinAmount } from '@/components/vietcoin';
import { formatAccount } from '@/components/vietcoin/statement-types';
import type { Party } from '@/components/vietcoin/statement-types';
import { TransferDialog } from '@/components/vietcoin/transfer-dialog';
import { access, audit as runAudit, index, journal } from '@/routes/admin';

type Account = Party & { userId: number; accountNumber: string };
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
    stats: AdminStats;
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
    ['active', 'Đang mở'],
    ['blocked', 'Đã khóa'],
] as const;

function Accountant({ audit }: Pick<Props, 'audit'>) {
    const [busy, setBusy] = useState(false);
    const Icon = audit.total ? ShieldAlert : ShieldCheck;
    return (
        <Card gap="sm" className="admin-audit" data-alert={audit.total > 0}>
            <div className="admin-between">
                <div className="admin-check">
                    <span className="admin-symbol">
                        <Icon size={21} aria-hidden="true" />
                    </span>
                    <div>
                        <h2 role="status">
                            {audit.total
                                ? `Có ${audit.total} cảnh báo cần kiểm tra`
                                : 'Số liệu khớp'}
                        </h2>
                        <Text size="sm" tone="muted">
                            Bot kế toán đã kiểm tra{' '}
                            {audit.wallets.toLocaleString('vi-VN')} ví và{' '}
                            {audit.entries.toLocaleString('vi-VN')} dòng sao kê
                            ·{' '}
                            {new Date(audit.checkedAt).toLocaleTimeString(
                                'vi-VN',
                            )}
                        </Text>
                    </div>
                </div>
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
                    Kiểm tra lại
                </Button>
            </div>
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
    const [showBots, setShowBots] = useState(false);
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
            <div className="admin-page">
                <header className="admin-between admin-header">
                    <div>
                        <Text as="h1" weight="bold">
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
                        <Link href={journal.url()}>Sổ giao dịch</Link>
                    </Button>
                </header>
                <FinanceOverview
                    stats={stats}
                    balance={vietcoinBalance ?? 0}
                    account={account}
                />
                <Accountant audit={audit} />
                <Card gap="lg" className="admin-directory">
                    <div
                        className="admin-tabs"
                        role="group"
                        aria-label="Danh sách quản lý"
                    >
                        <Button
                            variant="ghost"
                            icon={UsersRound}
                            aria-pressed={!showBots}
                            onClick={() => setShowBots(false)}
                        >
                            Người chơi{' '}
                            <span>{stats.total.toLocaleString('vi-VN')}</span>
                        </Button>
                        <Button
                            variant="ghost"
                            icon={Bot}
                            aria-pressed={showBots}
                            onClick={() => setShowBots(true)}
                        >
                            Bot <span>{stats.bots.length}</span>
                        </Button>
                    </div>
                    {showBots ? (
                        <BotDirectory stats={stats} />
                    ) : (
                        <>
                            <div className="admin-between admin-search">
                                <form
                                    noValidate
                                    onSubmit={handleSubmit(() =>
                                        filter(filters.status),
                                    )}
                                >
                                    <Input
                                        type="search"
                                        label="Tìm người chơi"
                                        placeholder="Tên, email, ID hoặc số tài khoản"
                                        maxLength={100}
                                        {...register('q')}
                                    />
                                    <Button icon={Search} type="submit">
                                        Tìm
                                    </Button>
                                </form>
                                <div
                                    role="group"
                                    aria-label="Trạng thái tài khoản"
                                    className="admin-filters"
                                >
                                    {statuses.map(([key, label]) => (
                                        <Button
                                            key={key}
                                            size="sm"
                                            aria-pressed={
                                                filters.status === key
                                            }
                                            variant={
                                                filters.status === key
                                                    ? 'primary'
                                                    : 'ghost'
                                            }
                                            onClick={() => filter(key)}
                                        >
                                            {label}{' '}
                                            <span>
                                                {(key === 'blocked'
                                                    ? stats.blocked
                                                    : key === 'active'
                                                      ? stats.total -
                                                        stats.blocked
                                                      : stats.total
                                                ).toLocaleString('vi-VN')}
                                            </span>
                                        </Button>
                                    ))}
                                </div>
                            </div>
                            {filters.q && (
                                <div className="admin-between text-sm wrap-anywhere">
                                    <span>
                                        {pagination.total} kết quả cho “
                                        {filters.q}”
                                    </span>
                                    <Link
                                        className="portal-text-link"
                                        href={index.url({
                                            query: { status: filters.status },
                                        })}
                                    >
                                        Xóa tìm kiếm
                                    </Link>
                                </div>
                            )}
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
                            <ul className="admin-players divide-y divide-line">
                                {players.map((player) => (
                                    <li
                                        className="admin-player"
                                        key={player.userId}
                                    >
                                        <div className="flex min-w-0 items-center gap-3">
                                            <UserAvatar
                                                name={player.name}
                                                size="lg"
                                            />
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
                                            </Stack>
                                        </div>
                                        <div>
                                            <Text size="sm" tone="muted">
                                                Số tài khoản
                                            </Text>
                                            <Text
                                                weight="semibold"
                                                className="tabular-nums"
                                            >
                                                {formatAccount(
                                                    player.accountNumber,
                                                )}
                                            </Text>
                                        </div>
                                        <div>
                                            <Text size="sm" tone="muted">
                                                Số dư Vietcoin
                                            </Text>
                                            <Text
                                                weight="bold"
                                                className="wrap-anywhere tabular-nums"
                                            >
                                                {player.balance.toLocaleString(
                                                    'vi-VN',
                                                )}
                                            </Text>
                                            {player.debt > 0 && (
                                                <span className="text-sm text-danger">
                                                    Còn nợ{' '}
                                                    {coinAmount(player.debt)}
                                                </span>
                                            )}
                                        </div>
                                        <span
                                            className={
                                                player.blocked
                                                    ? 'admin-chip text-danger'
                                                    : 'admin-chip text-success'
                                            }
                                        >
                                            {player.blocked
                                                ? 'Đã khóa'
                                                : 'Đang mở'}
                                        </span>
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
                                        Trang {pagination.current} /{' '}
                                        {pagination.last}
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
                        </>
                    )}
                </Card>
            </div>
        </ArcadeLayout>
    );
}
