import { Link } from '@inertiajs/react';
import {
    ArrowDownLeft,
    ArrowUpRight,
    ChevronLeft,
    ChevronRight,
    ReceiptText,
} from 'lucide-react';
import { useState } from 'react';
import { Button, Card, Modal, Stack, Text } from '@/components';
import { coinAmount } from '@/components/vietcoin';
import { index } from '@/routes/vietcoin';
import { formatAccount } from './statement-types';
import type { Party, StatementEntry, StatementPage } from './statement-types';

export const eventNames: Record<string, string> = {
    loan: 'Giải ngân khoản vay',
    repayment: 'Trả nợ',
    bot_grant: 'Cấp vốn cho máy',
    bot_return: 'Thu hồi vốn',
    bot_profit: 'Thu lãi từ máy',
    lock: 'Giữ cược của máy',
    unlock: 'Trả cược cho máy',
    payment: 'Máy trả tiền cược',
    receipt: 'Máy nhận tiền thắng',
    transfer: 'Chuyển khoản',
    opening: 'Số dư khởi tạo',
    welcome: 'Quà khởi nghiệp',
    funding: 'Bổ sung quỹ admin',
    guest_reward: 'Trả thưởng chơi thử',
    hold: 'Đặt cược',
    win: 'Tiền thắng',
    phom_loss: 'Thanh toán Phỏm',
    stake_return: 'Nhận lại tiền cược',
    refund: 'Hoàn cược',
    guest_win: 'Thưởng ván chơi thử',
};

const wagerStatuses: Record<string, string> = {
    held: 'Đang giữ cược',
    paid: 'Đã trả thưởng',
    refunded: 'Đã hoàn cược',
    lost: 'Đã quyết toán',
};

const games = {
    chess: 'Cờ vua',
    pool: 'Bi-a 8 bóng',
    xiangqi: 'Cờ tướng',
    lieng: 'Liêng',
    phom: 'Phỏm',
    poker: 'Poker',
};

const dateFormat = new Intl.DateTimeFormat('vi-VN', {
    day: '2-digit',
    month: '2-digit',
    year: 'numeric',
    hour: '2-digit',
    minute: '2-digit',
    second: '2-digit',
    timeZone: 'Asia/Ho_Chi_Minh',
});

const directions = [
    { value: 'all', label: 'Tất cả' },
    { value: 'in', label: 'Tiền vào' },
    { value: 'out', label: 'Tiền ra' },
] as const;

function dateText(date: string | null) {
    return date === null
        ? 'Không rõ thời điểm'
        : dateFormat.format(new Date(date));
}

function entryName(entry: StatementEntry) {
    if (entry.kind === 'transfer')
        return entry.delta > 0 ? 'Nhận chuyển khoản' : 'Chuyển khoản đi';
    if (entry.legacyPayout) return 'Tiền trả ván (bút toán cũ)';
    return eventNames[entry.kind] ?? 'Điều chỉnh Vietcoin';
}

export function PartyInfo({ party }: { party: Party }) {
    return (
        <span className="vietcoin-party">
            <Text as="span" weight="bold" size="sm">
                {party.name}
            </Text>
            {party.userId !== null && (
                <Text as="span" size="sm" tone="muted">
                    {party.botId && <span>{party.botId} · Quỹ máy · </span>}
                    {party.accountNumber && (
                        <span className="vietcoin-account-text">
                            {formatAccount(party.accountNumber)} ·{' '}
                        </span>
                    )}
                    ID {party.userId}
                </Text>
            )}
        </span>
    );
}

function EntryDetails({
    entry,
    onClose,
}: {
    entry: StatementEntry;
    onClose: () => void;
}) {
    const incoming = entry.delta > 0;
    return (
        <Modal
            title={entryName(entry)}
            open
            onOpenChange={(open) => {
                if (!open) onClose();
            }}
            footer={<Button onClick={onClose}>Đóng</Button>}
        >
            <Stack gap="md">
                <Text
                    size="xl"
                    weight="bold"
                    className="vietcoin-amount"
                    data-incoming={incoming || undefined}
                >
                    {incoming ? '+' : ''}
                    {coinAmount(entry.delta)}
                </Text>
                <dl className="vietcoin-details">
                    <div>
                        <dt>Mã giao dịch</dt>
                        <dd className="vietcoin-reference">
                            {entry.reference}
                        </dd>
                    </div>
                    <div>
                        <dt>ID bút toán</dt>
                        <dd>{entry.id}</dd>
                    </div>
                    <div>
                        <dt>Thời gian</dt>
                        <dd>{dateText(entry.date)}</dd>
                    </div>
                    <div>
                        <dt>
                            {entry.kind === 'win'
                                ? 'Nguồn tiền thắng'
                                : 'Bên gửi'}
                        </dt>
                        <dd>
                            <PartyInfo party={entry.from} />
                        </dd>
                    </div>
                    <div>
                        <dt>Bên nhận</dt>
                        <dd>
                            <PartyInfo party={entry.to} />
                        </dd>
                    </div>
                    {entry.game && (
                        <div>
                            <dt>Tựa game</dt>
                            <dd>{games[entry.game]}</dd>
                        </div>
                    )}
                    {entry.opponent && (
                        <div>
                            <dt>Đối thủ</dt>
                            <dd>
                                <PartyInfo party={entry.opponent} />
                            </dd>
                        </div>
                    )}
                    {entry.wagerStatus && (
                        <div>
                            <dt>Trạng thái cược</dt>
                            <dd>
                                {wagerStatuses[entry.wagerStatus] ??
                                    entry.wagerStatus}
                            </dd>
                        </div>
                    )}
                    {entry.winner && (
                        <div>
                            <dt>Người nhận thưởng</dt>
                            <dd>
                                <PartyInfo party={entry.winner} />
                            </dd>
                        </div>
                    )}
                    {entry.matchId && (
                        <div>
                            <dt>Mã ván đấu</dt>
                            <dd className="vietcoin-reference">
                                {entry.matchId}
                            </dd>
                        </div>
                    )}
                    {entry.note && (
                        <div>
                            <dt>Nội dung</dt>
                            <dd>{entry.note}</dd>
                        </div>
                    )}
                    <div>
                        <dt>Số dư sau giao dịch</dt>
                        <dd>{coinAmount(entry.balanceAfter)}</dd>
                    </div>
                </dl>
            </Stack>
        </Modal>
    );
}

export function VietcoinStatement({
    entries,
    statement,
}: {
    entries: StatementEntry[];
    statement: StatementPage;
}) {
    const [selected, setSelected] = useState<StatementEntry | null>(null);

    return (
        <Card
            className="vietcoin-statement"
            padding="none"
            gap="none"
            aria-labelledby="vietcoin-statement-title"
        >
            <div className="vietcoin-statement-head">
                <Text
                    as="h2"
                    size="lg"
                    weight="bold"
                    id="vietcoin-statement-title"
                >
                    Sao kê Vietcoin
                </Text>
                <Stack direction="row" gap="xs" aria-label="Lọc giao dịch">
                    {directions.map(({ value, label }) => (
                        <Button
                            key={value}
                            size="sm"
                            asChild
                            variant={
                                statement.direction === value
                                    ? 'secondary'
                                    : 'ghost'
                            }
                        >
                            <Link
                                href={index.url({
                                    query:
                                        value === 'all'
                                            ? {}
                                            : { direction: value },
                                })}
                                aria-current={
                                    statement.direction === value
                                        ? 'page'
                                        : undefined
                                }
                                preserveScroll
                                preserveState
                            >
                                {label}
                            </Link>
                        </Button>
                    ))}
                </Stack>
            </div>
            {entries.length === 0 ? (
                <div className="vietcoin-statement-empty">
                    <ReceiptText size={28} aria-hidden="true" />
                    <Text weight="bold">Chưa có giao dịch</Text>
                    {statement.direction !== 'all' && (
                        <Button asChild variant="outline" size="sm">
                            <Link href={index.url()} preserveScroll>
                                Xem tất cả
                            </Link>
                        </Button>
                    )}
                </div>
            ) : (
                <>
                    <div
                        className="vietcoin-statement-columns"
                        aria-hidden="true"
                    >
                        <span>Giao dịch</span>
                        <span>Đối tác</span>
                        <span>Thời gian</span>
                        <span>Số tiền</span>
                        <span>Số dư sau GD</span>
                        <span />
                    </div>
                    <ul className="vietcoin-entries">
                        {entries.map((entry) => {
                            const incoming = entry.delta > 0;
                            const counterparty = incoming
                                ? entry.from
                                : entry.to;
                            return (
                                <li key={entry.id}>
                                    <Button
                                        className="vietcoin-entry"
                                        variant="ghost"
                                        onClick={() => setSelected(entry)}
                                    >
                                        <span className="vietcoin-entry-name">
                                            <span
                                                className="vietcoin-entry-icon"
                                                aria-hidden="true"
                                                data-incoming={
                                                    incoming || undefined
                                                }
                                            >
                                                {incoming ? (
                                                    <ArrowDownLeft size={18} />
                                                ) : (
                                                    <ArrowUpRight size={18} />
                                                )}
                                            </span>
                                            <span>
                                                <Text
                                                    as="span"
                                                    size="sm"
                                                    weight="bold"
                                                >
                                                    {entryName(entry)}
                                                </Text>
                                                <Text
                                                    as="span"
                                                    size="sm"
                                                    tone="muted"
                                                >
                                                    #{entry.id}
                                                    {entry.game
                                                        ? ` · ${games[entry.game]}`
                                                        : ''}
                                                </Text>
                                            </span>
                                        </span>
                                        <span className="vietcoin-entry-party">
                                            <PartyInfo party={counterparty} />
                                        </span>
                                        <Text
                                            as="span"
                                            size="sm"
                                            tone="muted"
                                            className="vietcoin-entry-date"
                                        >
                                            {dateText(entry.date)}
                                        </Text>
                                        <Text
                                            as="span"
                                            size="sm"
                                            weight="bold"
                                            className="vietcoin-amount"
                                            data-incoming={
                                                incoming || undefined
                                            }
                                        >
                                            {incoming ? '+' : ''}
                                            {coinAmount(entry.delta)}
                                        </Text>
                                        <Text
                                            as="span"
                                            size="sm"
                                            tone="muted"
                                            className="vietcoin-entry-balance"
                                        >
                                            <span>Số dư </span>
                                            {coinAmount(entry.balanceAfter)}
                                        </Text>
                                        <ChevronRight
                                            size={16}
                                            className="vietcoin-entry-chevron"
                                            aria-hidden="true"
                                        />
                                    </Button>
                                </li>
                            );
                        })}
                    </ul>
                </>
            )}
            {(statement.previous || statement.next) && (
                <Stack
                    direction="row"
                    justify="end"
                    gap="xs"
                    className="vietcoin-statement-pages"
                    aria-label="Trang sao kê"
                >
                    {statement.previous && (
                        <Button
                            asChild
                            size="sm"
                            variant="outline"
                            icon={ChevronLeft}
                        >
                            <Link
                                href={statement.previous}
                                preserveScroll
                                preserveState
                            >
                                Mới hơn
                            </Link>
                        </Button>
                    )}
                    {statement.next && (
                        <Button
                            asChild
                            size="sm"
                            variant="outline"
                            icon={ChevronRight}
                        >
                            <Link
                                href={statement.next}
                                preserveScroll
                                preserveState
                            >
                                Cũ hơn
                            </Link>
                        </Button>
                    )}
                </Stack>
            )}
            {selected && (
                <EntryDetails
                    entry={selected}
                    onClose={() => setSelected(null)}
                />
            )}
        </Card>
    );
}
