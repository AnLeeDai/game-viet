import { Link } from '@inertiajs/react';
import {
    ArrowDownLeft,
    ArrowUpRight,
    Bot,
    Castle,
    ChevronDown,
    CircleDot,
    CircleHelp,
    Club,
    Coins,
    Crown,
    Diamond,
    HandCoins,
    ReceiptText,
    Spade,
    TrendingDown,
    TrendingUp,
    Wallet,
} from 'lucide-react';
import { useState } from 'react';
import { Button, Card, Modal, Stack, Text } from '@/components';
import { coinAmount } from '@/components/vietcoin';
import { formatAccount } from '@/components/vietcoin/statement-types';
import { journal } from '@/routes/admin';
import { index as wallet } from '@/routes/vietcoin';

const games = {
    chess: { name: 'Cờ vua', icon: Crown },
    xiangqi: { name: 'Cờ tướng', icon: Castle },
    pool: { name: 'Bi-a 8 bóng', icon: CircleDot },
    lieng: { name: 'Liêng', icon: Spade },
    poker: { name: 'Poker', icon: Diamond },
    phom: { name: 'Phỏm', icon: Club },
};

type Results = {
    profit: number;
    loss: number;
    openProfit: number;
    openLoss: number;
    reserved: number;
};

type BotSeat = Results & {
    id: string;
    name: string;
    game: keyof typeof games;
    performance: {
        wins: number;
        draws: number;
        losses: number;
        level: string;
        lossRate: number | null;
    };
    cash: number;
    exposure: number;
    bps: number;
    limit: number;
};

export type AdminStats = Results & {
    totals: { incoming: number; outgoing: number };
    total: number;
    blocked: number;
    legacyReserved: number;
    legacyHolds: {
        id: string;
        game: keyof typeof games;
        reserved: number;
        expiresAt: string | null;
    }[];
    capital: number;
    botCash: number;
    bots: BotSeat[];
};

const numbers = new Intl.NumberFormat('vi-VN');
const amount = (value: number) => numbers.format(value);

function CalculationGuide() {
    return (
        <Modal
            title="Cách tính tiền của bot"
            description="Mỗi bot có một quỹ riêng ở mỗi bàn. Số liệu tính từ khi hệ thống bắt đầu cấp quỹ riêng."
            trigger={
                <Button
                    variant="ghost"
                    size="sm"
                    icon={CircleHelp}
                    aria-label="Cách tính tiền của bot"
                >
                    Cách tính
                </Button>
            }
        >
            <Stack gap="md">
                <p>
                    <strong>Khi đóng bàn,</strong> bot trả tiền về ví quản trị.
                    Phần vượt vốn đã cấp là{' '}
                    <strong className="text-success">lãi đã thu</strong>. Phần
                    vốn không thu lại được là{' '}
                    <strong className="text-danger">lỗ đã chốt</strong>.
                </p>
                <p>
                    <strong>Khi bàn còn mở,</strong> tạm lãi và tạm lỗ có thể
                    thay đổi sau mỗi ván. Tiền đang cược vẫn thuộc quỹ bot cho
                    đến khi có kết quả.
                </p>
                <p>
                    Ví dụ, một bot lãi 100.000 Vietcoin ở bàn này và lỗ 80.000
                    Vietcoin ở bàn khác. Hai khoản được ghi riêng để bạn thấy rõ
                    từng phần.
                </p>
                <Text tone="muted" size="sm">
                    Tiền vào và ra của ví còn bao gồm cấp vốn, thu hồi vốn và
                    chuyển khoản. Mỗi giao dịch giữa hai bot được tính cho cả
                    bên thắng và bên thua.
                </Text>
            </Stack>
        </Modal>
    );
}

function ResultPair({ values }: { values: Results }) {
    return (
        <div className="admin-results">
            <div className="admin-profit">
                <span>
                    <TrendingUp size={17} aria-hidden="true" />
                    Lãi đã thu
                </span>
                <strong>{amount(values.profit)}</strong>
                <small>
                    Tạm lãi <b>{amount(values.openProfit)}</b>
                </small>
            </div>
            <div className="admin-loss">
                <span>
                    <TrendingDown size={17} aria-hidden="true" />
                    Lỗ đã chốt
                </span>
                <strong>{amount(values.loss)}</strong>
                <small>
                    Tạm lỗ <b>{amount(values.openLoss)}</b>
                </small>
            </div>
        </div>
    );
}

export function FinanceOverview({
    stats,
    balance,
    account,
}: {
    stats: AdminStats;
    balance: number;
    account: { name: string; accountNumber: string };
}) {
    return (
        <>
            <div className="admin-overview">
                <Card className="admin-wallet" aria-labelledby="admin-balance">
                    <div className="admin-between">
                        <h2 id="admin-balance">
                            <Wallet size={19} aria-hidden="true" />
                            Ví quản trị
                        </h2>
                        <Link href={wallet.url()}>
                            Sao kê ví{' '}
                            <ArrowUpRight size={16} aria-hidden="true" />
                        </Link>
                    </div>
                    <div>
                        <span>Số dư khả dụng</span>
                        <p>
                            {amount(balance)} <small>Vietcoin</small>
                        </p>
                        <span>
                            {account.name} ·{' '}
                            {formatAccount(account.accountNumber)}
                        </span>
                    </div>
                    <dl>
                        <div>
                            <dt>
                                <ArrowDownLeft size={16} aria-hidden="true" />
                                Tổng tiền vào
                            </dt>
                            <dd>{amount(stats.totals.incoming)}</dd>
                        </div>
                        <div>
                            <dt>
                                <ArrowUpRight size={16} aria-hidden="true" />
                                Tổng tiền ra
                            </dt>
                            <dd>{amount(stats.totals.outgoing)}</dd>
                        </div>
                    </dl>
                </Card>
                <Card
                    className="admin-performance"
                    aria-labelledby="bot-result"
                >
                    <div className="admin-between">
                        <h2 id="bot-result">
                            <Bot size={20} aria-hidden="true" />
                            Kết quả của bot <small>(Vietcoin)</small>
                        </h2>
                        <CalculationGuide />
                    </div>
                    <ResultPair values={stats} />
                    <dl className="admin-stakes">
                        <div>
                            <dt>
                                <Coins size={16} aria-hidden="true" />
                                Đang cược
                            </dt>
                            <dd>{amount(stats.reserved)}</dd>
                        </div>
                        <div>
                            <dt>
                                <HandCoins size={16} aria-hidden="true" />
                                Chưa đặt cược
                            </dt>
                            <dd>{amount(stats.botCash)}</dd>
                        </div>
                    </dl>
                </Card>
            </div>
            {stats.legacyReserved > 0 && (
                <Card gap="sm">
                    <Text weight="bold">
                        Cọc ván cũ chờ quyết toán ·{' '}
                        {coinAmount(stats.legacyReserved)}
                    </Text>
                    <Text tone="muted" size="sm">
                        Đây là tiền giữ trực tiếp từ ví quản trị trước khi tách
                        quỹ bot. Chọn mã ván để xem sao kê.
                    </Text>
                    {stats.legacyHolds.map((h) => (
                        <div key={h.id} className="admin-between text-sm">
                            <Link
                                className="portal-text-link"
                                href={journal.url({ query: { q: h.id } })}
                            >
                                {games[h.game].name} · {h.id.slice(0, 8)} ·{' '}
                                {coinAmount(h.reserved)}
                            </Link>
                            <span>
                                {h.expiresAt
                                    ? 'Hết hạn ' +
                                      new Date(h.expiresAt).toLocaleString(
                                          'vi-VN',
                                      )
                                    : 'Chờ phòng online quyết toán'}
                            </span>
                        </div>
                    ))}
                </Card>
            )}
        </>
    );
}

function BotDetails({ bot }: { bot: BotSeat }) {
    const { performance: form } = bot;
    return (
        <li className="admin-bot">
            <div className="admin-between">
                <h3>{bot.name}</h3>
                <Button asChild size="sm" variant="outline" icon={ReceiptText}>
                    <Link
                        href={journal.url({
                            query: { book: 'bot', game: bot.game, q: bot.id },
                        })}
                        aria-label={'Giao dịch của ' + bot.name}
                    >
                        Giao dịch
                    </Link>
                </Button>
            </div>
            <div className="my-2 flex flex-wrap items-center gap-2 text-sm text-muted">
                <span className="admin-chip">{form.level}</span>
                <span>
                    {form.wins} thắng · {form.draws} hòa · {form.losses} thua
                    {form.lossRate !== null &&
                        ' · Tỷ lệ thua ' + amount(form.lossRate) + '%'}
                </span>
            </div>
            <ResultPair values={bot} />
            <dl className="admin-fund-details">
                <div>
                    <dt>Đang cược</dt>
                    <dd>{amount(bot.reserved)}</dd>
                </div>
                <div>
                    <dt>Chưa đặt cược</dt>
                    <dd>{amount(bot.cash)}</dd>
                </div>
                <div>
                    <dt>Hạn mức đã dùng</dt>
                    <dd>{amount(bot.exposure)}</dd>
                </div>
                <div>
                    <dt>Hạn mức tối đa ({amount(bot.bps / 100)}%)</dt>
                    <dd>{amount(bot.limit)}</dd>
                </div>
            </dl>
        </li>
    );
}

function GameSummary({
    game,
    bots,
}: {
    game: keyof typeof games;
    bots: BotSeat[];
}) {
    const [expanded, setExpanded] = useState(false);
    const { icon: Icon, name } = games[game];
    const open = bots.some((bot) => bot.openProfit || bot.openLoss);
    const sum = (key: keyof Results) =>
        amount(bots.reduce((value, bot) => value + bot[key], 0));
    return (
        <section className="admin-game">
            <Button
                variant="ghost"
                className="admin-game-row"
                aria-controls={'bots-' + game}
                aria-expanded={expanded}
                onClick={() => setExpanded(!expanded)}
            >
                <span className="admin-game-title">
                    <span className="admin-symbol">
                        <Icon size={20} aria-hidden="true" />
                    </span>
                    <span>
                        {name}
                        <small>{bots.length} bot</small>
                    </span>
                </span>
                <span>
                    <small>Đang cược</small>
                    {sum('reserved')}
                </span>
                <span className="text-success">
                    <small>Lãi đã thu</small>
                    {sum('profit')}
                    {open && <small>Tạm lãi {sum('openProfit')}</small>}
                </span>
                <span className="text-danger">
                    <small>Lỗ đã chốt</small>
                    {sum('loss')}
                    {open && <small>Tạm lỗ {sum('openLoss')}</small>}
                </span>
                <ChevronDown
                    size={18}
                    aria-hidden="true"
                    className={expanded ? 'rotate-180' : ''}
                />
            </Button>
            <ul
                id={'bots-' + game}
                hidden={!expanded}
                className="admin-bot-grid"
            >
                {expanded &&
                    bots.map((bot) => <BotDetails key={bot.id} bot={bot} />)}
            </ul>
        </section>
    );
}

export function BotDirectory({ stats }: { stats: AdminStats }) {
    const active = stats.bots.filter((bot) => bot.reserved > 0).length;
    return (
        <div>
            <div className="admin-between pb-4">
                <div>
                    <h2>
                        {active
                            ? active + ' bot đang cược'
                            : 'Chưa có bot nào đang cược'}
                    </h2>
                    <Text size="sm" tone="muted">
                        Chọn trò chơi để xem từng bot. Đơn vị Vietcoin.
                    </Text>
                </div>
                <Modal
                    title="Hạn mức của từng bot"
                    trigger={
                        <Button variant="outline" icon={CircleHelp} size="sm">
                            Hạn mức
                        </Button>
                    }
                >
                    <p>
                        Vốn dùng để tính hạn mức là{' '}
                        <strong>{coinAmount(stats.capital)}</strong>, gồm số dư
                        khả dụng của ví và vốn gốc còn thu được ở các bàn.
                    </p>
                    <p>
                        Bot mới được dùng tối đa 1% vốn. Sau 10 ván có cược, bot
                        kế toán điều chỉnh theo trình độ.
                    </p>
                    <dl className="admin-fund-details">
                        <div>
                            <dt>Cần cải thiện</dt>
                            <dd>0,5%</dd>
                        </div>
                        <div>
                            <dt>Ổn định</dt>
                            <dd>1%</dd>
                        </div>
                        <div>
                            <dt>Giỏi</dt>
                            <dd>2%</dd>
                        </div>
                        <div>
                            <dt>Cao thủ</dt>
                            <dd>4%</dd>
                        </div>
                    </dl>
                    <p>
                        Hạn mức áp dụng cho tất cả bàn của cùng một bot. Tại mỗi
                        bàn, hệ thống tính số lớn hơn giữa tiền đang cược và
                        phần vốn gốc còn lại.
                    </p>
                </Modal>
            </div>
            {(Object.keys(games) as (keyof typeof games)[]).map((game) => (
                <GameSummary
                    key={game}
                    game={game}
                    bots={stats.bots.filter((b) => b.game === game)}
                />
            ))}
        </div>
    );
}
