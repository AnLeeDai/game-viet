import { Link, router } from '@inertiajs/react';
import {
    ArrowLeft,
    ChevronLeft,
    ChevronRight,
    ReceiptText,
    Search,
} from 'lucide-react';
import { Controller, useForm } from 'react-hook-form';
import {
    Button,
    Card,
    Grid,
    Input,
    Modal,
    Select,
    Stack,
    Text,
} from '@/components';
import { AdminLive } from '@/components/admin-live';
import { ArcadeLayout } from '@/components/arcade-layout';
import { coinAmount } from '@/components/vietcoin';
import { eventNames } from '@/components/vietcoin/statement';
import { formatAccount } from '@/components/vietcoin/statement-types';
import { index, journal } from '@/routes/admin';

const games: Record<string, string> = {
    chess: 'Cờ vua',
    xiangqi: 'Cờ tướng',
    pool: 'Bi-a',
    lieng: 'Liêng',
    phom: 'Phỏm',
    poker: 'Poker',
};
const filtersList = {
    book: {
        label: 'Xem giao dịch của',
        items: { wallet: 'Ví tài khoản', bot: 'Quỹ bot' },
    },
    game: { label: 'Trò chơi', items: games },
    kind: { label: 'Loại giao dịch', items: eventNames },
} as const;
type Filters = { q: string; book: string; game: string; kind: string };
type Entry = {
    id: number;
    book: 'wallet' | 'bot';
    created_at: string;
    game: string | null;
    kind: string;
    event_key: string;
    owner: string;
    user_id: number | null;
    account: string | null;
    delta: number;
    balance_after: number;
    held_delta: number;
    held_after: number;
    bot_id: string | null;
    party: string | null;
    party_id: string | null;
    party_account: string | null;
    note: string | null;
    fund_id: string | null;
    credit_limit: number | null;
    limit_bps: number | null;
    room_id: number | null;
    player_id: number | null;
    loan_id: string | null;
};
const botEvents: Record<string, string> = {
    bot_grant: 'Bot nhận vốn',
    bot_return: 'Bot trả vốn về ví',
    bot_profit: 'Bot chuyển lãi về ví',
    lock: 'Bot đặt cược',
    unlock: 'Bot nhận lại tiền cược',
    payment: 'Bot trả tiền cược',
    receipt: 'Bot nhận tiền thắng',
};
type Props = {
    botNames: Record<string, string>;
    entries: Entry[];
    filters: Partial<Filters>;
    page: number;
    previous: string | null;
    next: string | null;
};
const when = new Intl.DateTimeFormat('vi-VN', {
    dateStyle: 'short',
    timeStyle: 'medium',
    timeZone: 'Asia/Ho_Chi_Minh',
});
function signed(value: number) {
    return (value > 0 ? '+' : '') + coinAmount(value);
}
function JournalEntry({
    entry: e,
    names,
}: {
    entry: Entry;
    names: Props['botNames'];
}) {
    const bot = e.book === 'bot';
    const amount = e.delta || e.held_delta;
    const date = when.format(new Date(e.created_at.replace(' ', 'T') + 'Z'));
    const title = (bot ? botEvents[e.kind] : eventNames[e.kind]) ?? e.kind;
    const ref = (bot ? 'BOT-' : 'VC-') + String(e.id).padStart(8, '0');
    const owner = bot
        ? 'Bot ' + (names[e.owner] ?? e.owner)
        : e.owner + (e.user_id ? ' · ID ' + e.user_id : '');
    const party =
        (amount > 0 ? 'Từ ' : 'Đến ') +
        e.party +
        (e.party_id ? ' · ID ' + e.party_id : '');
    const match = e.game ? e.event_key.split(':')[1] : null;
    return (
        <li className="py-4 wrap-anywhere first:pt-0 last:pb-0">
            <div className="grid gap-2 md:grid-cols-[1fr_1fr_auto] md:items-center">
                <Stack gap="xs">
                    <Text weight="semibold">
                        {title}
                        {e.game && ' · ' + games[e.game]}
                    </Text>
                    <Text size="sm" tone="muted">
                        {date} · {ref}
                    </Text>
                </Stack>
                <Stack gap="xs">
                    <Text size="sm">{owner}</Text>
                    {e.party && (
                        <Text size="sm" tone="muted">
                            {party}
                        </Text>
                    )}
                </Stack>
                <Stack direction="row" gap="sm" justify="between">
                    <Text
                        weight="bold"
                        className={
                            amount > 0
                                ? 'text-success tabular-nums'
                                : 'text-danger tabular-nums'
                        }
                    >
                        {signed(amount)}
                        {!e.delta && ' từ tiền cược'}
                    </Text>
                    <Modal
                        title={title}
                        description={date + ' · ' + ref}
                        trigger={
                            <Button
                                variant="outline"
                                size="sm"
                                icon={ReceiptText}
                            >
                                Chi tiết
                            </Button>
                        }
                    >
                        <Stack gap="sm" className="wrap-anywhere">
                            <Text weight="bold">
                                {owner}
                                {e.account && ' · ' + formatAccount(e.account)}
                            </Text>
                            {e.party && (
                                <Text>
                                    {party}
                                    {e.party_account &&
                                        ' · ' + formatAccount(e.party_account)}
                                </Text>
                            )}
                            {e.note && <Text>Nội dung · {e.note}</Text>}
                            <Text>Thay đổi số dư · {signed(e.delta)}</Text>
                            <Text size="sm" tone="muted">
                                {coinAmount(e.balance_after - e.delta)} →{' '}
                                {coinAmount(e.balance_after)}
                            </Text>
                            {bot && (
                                <>
                                    <Text>
                                        Thay đổi tiền đang cược ·{' '}
                                        {signed(e.held_delta)}
                                    </Text>
                                    <Text size="sm" tone="muted">
                                        {coinAmount(
                                            e.held_after - e.held_delta,
                                        )}{' '}
                                        → {coinAmount(e.held_after)}
                                    </Text>
                                </>
                            )}
                            {e.limit_bps !== null &&
                                e.credit_limit !== null && (
                                    <Text>
                                        Hạn mức khi cấp ·{' '}
                                        {coinAmount(e.credit_limit)} (
                                        {(e.limit_bps / 100).toLocaleString(
                                            'vi-VN',
                                        )}
                                        %)
                                    </Text>
                                )}
                            {e.room_id && <Text>Phòng · {e.room_id}</Text>}
                            {e.player_id && (
                                <Text>
                                    Đấu máy · ID người chơi {e.player_id}
                                </Text>
                            )}
                            <Text size="sm" tone="muted">
                                Mã đối soát · {e.event_key}
                            </Text>
                            {e.loan_id && (
                                <Link
                                    className="portal-text-link"
                                    href={journal.url({
                                        query: { q: e.loan_id },
                                    })}
                                >
                                    Khoản vay · {e.loan_id}
                                </Link>
                            )}
                            {e.fund_id && (
                                <Link
                                    className="portal-text-link"
                                    href={journal.url({
                                        query: { q: e.fund_id },
                                    })}
                                >
                                    Quỹ bot · {e.fund_id}
                                </Link>
                            )}
                            <Button asChild variant="outline" size="sm">
                                <Link
                                    href={journal.url({
                                        query: {
                                            q:
                                                match ??
                                                e.event_key.split(':')[1] ??
                                                e.event_key,
                                        },
                                    })}
                                >
                                    {match
                                        ? 'Xem toàn bộ giao dịch của ván'
                                        : 'Xem giao dịch liên quan'}
                                </Link>
                            </Button>
                        </Stack>
                    </Modal>
                </Stack>
            </div>
        </li>
    );
}
export default function AdminJournal({
    entries,
    botNames,
    filters,
    previous,
    next,
    page,
}: Props) {
    const { register, control, handleSubmit } = useForm<Filters>({
        defaultValues: {
            q: filters.q ?? '',
            book: filters.book ?? '',
            game: filters.game ?? '',
            kind: filters.kind ?? '',
        },
    });
    return (
        <ArcadeLayout title="Sổ giao dịch">
            <div className="admin-page">
                <header className="admin-between admin-header">
                    <div>
                        <Text as="h1" size="display" weight="bold">
                            Sổ giao dịch
                        </Text>
                        <AdminLive view="journal" />
                    </div>
                    <Button
                        asChild
                        variant="outline"
                        size="sm"
                        icon={ArrowLeft}
                    >
                        <Link href={index.url()}>Quản trị</Link>
                    </Button>
                </header>
                <Card>
                    <form
                        noValidate
                        onSubmit={handleSubmit((values) =>
                            router.get(journal.url(), {
                                ...values,
                                q: values.q.trim(),
                            }),
                        )}
                    >
                        <Stack gap="md">
                            <Input
                                type="search"
                                label="Tìm giao dịch"
                                placeholder="Tên, ID, số tài khoản, mã ván hoặc mã đối soát"
                                maxLength={100}
                                {...register('q')}
                            />
                            <Grid columns={3} breakpoint="md">
                                {(['book', 'game', 'kind'] as const).map(
                                    (name) => (
                                        <Controller
                                            key={name}
                                            name={name}
                                            control={control}
                                            render={({ field }) => (
                                                <Select
                                                    label={
                                                        filtersList[name].label
                                                    }
                                                    value={field.value}
                                                    onValueChange={
                                                        field.onChange
                                                    }
                                                    options={[
                                                        {
                                                            label: 'Tất cả',
                                                            value: '',
                                                        },
                                                        ...Object.entries(
                                                            filtersList[name]
                                                                .items,
                                                        ).map(
                                                            ([
                                                                value,
                                                                label,
                                                            ]) => ({
                                                                label,
                                                                value,
                                                            }),
                                                        ),
                                                    ]}
                                                />
                                            )}
                                        />
                                    ),
                                )}
                            </Grid>
                            <Stack direction="row" justify="between">
                                <Button asChild variant="outline" size="sm">
                                    <Link href={journal.url()}>Xóa bộ lọc</Link>
                                </Button>
                                <Button type="submit" icon={Search} size="sm">
                                    Tra cứu
                                </Button>
                            </Stack>
                        </Stack>
                    </form>
                </Card>
                <Card gap="md">
                    <div>
                        <h2>
                            {filters.book === 'bot' &&
                            filters.q &&
                            botNames[filters.q]
                                ? 'Giao dịch của bot ' + botNames[filters.q]
                                : 'Danh sách giao dịch'}
                        </h2>
                        <Text size="sm" tone="muted">
                            Dấu + là tiền vào, dấu − là tiền ra. Khi cấp hoặc
                            thu vốn, cùng một giao dịch xuất hiện ở cả ví quản
                            trị và quỹ bot.
                        </Text>
                    </div>
                    {entries.length === 0 ? (
                        <Text>Không có giao dịch phù hợp.</Text>
                    ) : (
                        <ul className="divide-y divide-current/10">
                            {entries.map((entry) => (
                                <JournalEntry
                                    key={entry.book + entry.id}
                                    entry={entry}
                                    names={botNames}
                                />
                            ))}
                        </ul>
                    )}
                    <Stack direction="row" justify="between" gap="xs">
                        <Button
                            size="sm"
                            variant="outline"
                            disabled={!previous}
                            icon={ChevronLeft}
                            onClick={() => previous && router.visit(previous)}
                        >
                            Trước
                        </Button>
                        <Text size="sm">Trang {page}</Text>
                        <Button
                            size="sm"
                            variant="outline"
                            disabled={!next}
                            icon={ChevronRight}
                            onClick={() => next && router.visit(next)}
                        >
                            Sau
                        </Button>
                    </Stack>
                </Card>
            </div>
        </ArcadeLayout>
    );
}
