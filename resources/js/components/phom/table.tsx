import {
    ArrowDownToLine,
    ArrowUpFromLine,
    Bot,
    CircleHelp,
    Hand,
    Layers,
    UserRound,
} from 'lucide-react';
import { useLayoutEffect, useRef, useState } from 'react';
import type { CSSProperties } from 'react';
import { Button, Modal, Stack, Text } from '@/components';
import { sceneBackdrop } from '@/components/arcade/scene-backdrop';
import type { GraphicsPreferences } from '@/components/chess/graphics-preferences';
import { PlayingCard } from '@/components/lieng/table';
import type { LiengGame, PhomAction } from '@/components/lieng/types';
import { coinAmount } from '@/components/vietcoin';

export function PhomRules() {
    return (
        <Modal
            title="Luật Phỏm"
            trigger={
                <Button
                    size="sm"
                    variant="outline"
                    iconOnly
                    icon={CircleHelp}
                    aria-label="Luật Phỏm"
                />
            }
        >
            <Stack gap="sm">
                <Text size="sm">
                    Bàn 2–4 người. Người đi đầu cầm 10 lá và đánh trước, các ghế
                    khác nhận 9 lá. Đến lượt, ăn lá vừa đánh hoặc bốc một lá từ
                    nọc rồi chọn lá để đánh.
                </Text>
                <Text size="sm">
                    Phỏm gồm 3–4 lá cùng số hoặc ít nhất 3 lá liên tiếp cùng
                    chất. Át tính 1, J, Q, K tính 11, 12, 13. Mỗi lá ăn phải nằm
                    trong một phỏm riêng. Lá có chữ Ăn hoặc Giữ cần được giữ
                    lại.
                </Text>
                <Text size="sm">
                    Bàn 2 người đánh 17 lượt mỗi người, bàn 4 người đánh 4 lượt.
                    Bàn 3 người đánh 8 lượt và chỉ chơi lượt 9 khi nọc đủ cho cả
                    bàn. Lượt cuối tự hạ phỏm. Mỗi người tính điểm bài rác của
                    mình. Hết bài rác là ù. Nếu không ai ù, ít điểm rác nhất
                    thắng. Bằng điểm ưu tiên người hạ trước. Không có phỏm là
                    móm.
                </Text>
                <Text size="sm" weight="bold">
                    Cần đủ 1 cọc để vào ván. Không trừ tiền khi chia bài. Mỗi
                    khoản trả tối đa bằng số dư khả dụng, không tự vay. Máy bắt
                    đầu với 5 cọc. Hết quỹ thì máy nghỉ sau ván đó.
                </Text>
                <Text size="sm">
                    Hạng 2, 3, 4 trả người nhất lần lượt 1, 2, 3 cọc. Móm hoặc
                    bỏ ván trả 4 cọc thay tiền hạng. Khi có người ù, mỗi đối thủ
                    trả 5 cọc thay tiền hạng.
                </Text>
                <Text size="sm">
                    Người đánh trả ngay cho người ăn. Lá ăn thứ nhất, thứ hai và
                    thứ ba của mỗi người lần lượt được 1, 2 và 3 cọc. Ăn chốt
                    thêm 1 cọc. Nếu bàn 3 người dừng sau lượt 8, tiền chốt được
                    tính thêm khi xác định hết lượt.
                </Text>
                <Text size="sm">
                    Nếu người ù đã ăn chốt hoặc ăn 3 lá của cùng một người,
                    người đó đền 5 cọc cho mỗi ghế thua, tối đa 15 cọc, trừ đi
                    các khoản đã trả cho người ù khi bị ăn bài. Bàn không cược
                    chỉ tính điểm.
                </Text>
                <Text size="sm">
                    Mỗi thao tác online có 25 giây. Hết giờ, máy tự bốc hoặc
                    đánh. Bạn có 90 giây để kết nối lại phòng online. Tải lại
                    trang khi đang đấu máy có cược sẽ tính là bỏ ván.
                </Text>
            </Stack>
        </Modal>
    );
}

export function PhomPayments({ game }: { game: LiengGame }) {
    const p = game.phom;
    const mine = game.viewer;
    if (!p || mine === null || !p.payments.length) return null;
    const amount = (n: number) => (game.stake ? coinAmount(n) : n + ' điểm');
    return (
        <Stack gap="xs">
            {p.payments.map(({ from, to, amount: value, reason, due }, i) => (
                <Text
                    key={i}
                    size="sm"
                    weight={from === mine || to === mine ? 'bold' : 'regular'}
                >
                    {from === mine ? 'Bạn' : game.seats[from].name} →{' '}
                    {to === mine ? 'Bạn' : game.seats[to].name} · {reason} ·{' '}
                    {amount(value)}
                    {due !== undefined &&
                        ' (mức tính ' +
                            amount(due) +
                            ', đã giới hạn theo số dư)'}
                </Text>
            ))}
            {game.stake > 0 && (
                <Text size="sm" tone="muted">
                    Đã trả{' '}
                    {amount(game.seats[mine].paid - game.seats[mine].returned)}{' '}
                    · Đã nhận {amount(game.seats[mine].awarded)}
                </Text>
            )}
        </Stack>
    );
}

function MiniCards({
    cards,
    muted = [],
}: {
    cards: number[];
    muted?: number[];
}) {
    const row = useRef<HTMLSpanElement>(null);
    useLayoutEffect(() => {
        const el = row.current;
        if (!el || cards.length <= 4) return;
        const history = el.closest('.phom-history') ?? el;
        const showLatest = () => {
            history.scrollLeft = history.scrollWidth;
        };
        showLatest();
        const resize = new ResizeObserver(showLatest);
        resize.observe(history);
        return () => resize.disconnect();
    }, [cards.length]);
    return (
        <span ref={row} className="phom-mini">
            {cards.map((c) => (
                <span key={c} data-taken={muted.includes(c) || undefined}>
                    <PlayingCard card={c} aceLow />
                </span>
            ))}
        </span>
    );
}

type Props = {
    game: LiengGame | null;
    graphics: GraphicsPreferences;
    busy: boolean;
    remaining?: number;
    nextSeconds?: number;
    onPlay: (action: PhomAction, card?: number) => void;
};
export function PhomTable({
    game,
    graphics,
    busy,
    remaining,
    nextSeconds,
    onPlay,
}: Props) {
    const [selected, select] = useState<number>();
    const [grouped, setGrouped] = useState(true);
    const p = game?.phom;
    const viewer = game?.viewer ?? 0;
    const own = game?.seats[viewer];
    const mine = p?.details[viewer];
    const sets = grouped && p ? p.groups.flat() : [];
    const cards = [
        ...sets,
        ...(own?.cards ?? []).filter((c) => !sets.includes(c)),
    ];
    const completed = game?.winner != null;
    const active = game && !completed && game.turn === game.viewer;
    const discard = Boolean(p?.discardable.length);
    const canDiscard =
        selected !== undefined && p?.discardable.includes(selected);
    const taken = p?.details.flatMap((s) => s.taken);
    const instruction = !game
        ? 'Chờ chia bài'
        : completed
          ? nextSeconds === undefined
              ? 'Đã kết thúc ván'
              : 'Ván mới sau ' + nextSeconds + ' giây'
          : !active
            ? 'Đến lượt ' + game.seats[game.turn].name
            : discard
              ? p && mine?.discards.length === p.rounds - 1
                  ? 'Đánh chốt · Tự hạ phỏm'
                  : 'Chọn một lá để đánh'
              : p?.canTake
                ? game.stake > 0
                    ? `Ăn (${p.takeUnits} cọc) hoặc bốc bài`
                    : 'Ăn bài hoặc bốc bài'
                : 'Bốc bài';
    return (
        <>
            <section
                className="lieng-stage phom-stage"
                aria-label="Bàn Phỏm"
                data-board={graphics.board}
                data-pieces={graphics.pieces}
                data-detail={graphics.detail}
                style={
                    {
                        '--arcade-scene': sceneBackdrop(graphics.backdrop),
                    } as CSSProperties
                }
            >
                <div className="lieng-felt" />
                {game && p && mine ? (
                    <>
                        <div className="phom-opponents">
                            {game.seats.map((_, offset) => {
                                const index =
                                    (viewer + offset + 1) % game.seats.length;
                                if (index === viewer) return null;
                                const seat = game.seats[index];
                                const info = p.details[index];
                                const Icon = seat.bot ? Bot : UserRound;
                                return (
                                    <section
                                        key={index}
                                        className="phom-seat"
                                        data-active={
                                            (!completed &&
                                                game.turn === index) ||
                                            index === game.winner ||
                                            undefined
                                        }
                                    >
                                        <strong>
                                            <Icon aria-hidden size={14} />
                                            <span>{seat.name}</span>
                                        </strong>
                                        <span className="phom-seat-status">
                                            {seat.folded
                                                ? 'Bỏ ván'
                                                : completed
                                                  ? '#' +
                                                    info.place +
                                                    ' · ' +
                                                    seat.rank
                                                  : info.melds.length
                                                    ? 'Đã hạ'
                                                    : info.discards.length ===
                                                        p.rounds
                                                      ? 'Đã đánh chốt'
                                                      : info.count +
                                                        ' lá · ' +
                                                        info.discards.length +
                                                        '/' +
                                                        p.rounds}
                                        </span>
                                        <div className="phom-history">
                                            {!completed &&
                                                !seat.folded &&
                                                info.discards.length === 0 && (
                                                    <span
                                                        className="phom-backs"
                                                        aria-hidden="true"
                                                    >
                                                        {Array.from(
                                                            {
                                                                length: info.count,
                                                            },
                                                            (_, n) => (
                                                                <PlayingCard
                                                                    key={n}
                                                                    card={null}
                                                                />
                                                            ),
                                                        )}
                                                    </span>
                                                )}
                                            {!completed && (
                                                <MiniCards
                                                    cards={info.discards}
                                                    muted={taken}
                                                />
                                            )}
                                            {!completed &&
                                                info.taken.length > 0 && (
                                                    <span className="phom-row">
                                                        Ăn{' '}
                                                        <MiniCards
                                                            cards={info.taken}
                                                        />
                                                    </span>
                                                )}
                                            {info.melds.map((group) => (
                                                <MiniCards
                                                    key={group[0]}
                                                    cards={group}
                                                />
                                            ))}
                                            {completed &&
                                                info.dead.length > 0 && (
                                                    <MiniCards
                                                        cards={info.dead}
                                                    />
                                                )}
                                        </div>
                                    </section>
                                );
                            })}
                        </div>
                        <div className="phom-center">
                            <div>
                                <button
                                    type="button"
                                    className="phom-pile"
                                    aria-label="Bốc bài"
                                    disabled={busy || !p.canDraw}
                                    onClick={() => onPlay('draw')}
                                >
                                    <PlayingCard card={null} />
                                </button>
                                <span>Nọc · {p.stock}</span>
                            </div>
                            <div>
                                <button
                                    type="button"
                                    className="phom-pile"
                                    aria-label="Ăn lá vừa đánh"
                                    disabled={busy || !p.canTake}
                                    onClick={() => onPlay('take')}
                                >
                                    {p.top === null ? (
                                        <Layers size={26} aria-hidden />
                                    ) : (
                                        <PlayingCard
                                            key={p.top}
                                            card={p.top}
                                            aceLow
                                        />
                                    )}
                                </button>
                                <span>
                                    {p.from === null
                                        ? 'Bài đánh'
                                        : p.details[p.from].discards.length ===
                                            p.rounds
                                          ? 'Lá chốt'
                                          : 'Vừa đánh'}
                                </span>
                            </div>
                        </div>
                        <div
                            className="phom-hint"
                            role="status"
                            data-active={active || undefined}
                        >
                            {instruction}
                            {remaining !== undefined && !completed
                                ? ' · ' + remaining + 's'
                                : ''}
                        </div>
                        <div className="phom-hand" aria-label="Bài của bạn">
                            {cards.map((card) => {
                                const locked =
                                    discard && !p.discardable.includes(card);
                                const captured = mine.taken.includes(card);
                                return (
                                    <button
                                        type="button"
                                        key={card}
                                        disabled={busy || !discard || locked}
                                        aria-pressed={
                                            discard && selected === card
                                        }
                                        onClick={() =>
                                            select(
                                                selected === card
                                                    ? undefined
                                                    : card,
                                            )
                                        }
                                        data-meld={
                                            sets.includes(card) || undefined
                                        }
                                        data-picked={
                                            p.picked === card || undefined
                                        }
                                        data-locked={locked || undefined}
                                        data-dead={
                                            mine.dead.includes(card) ||
                                            undefined
                                        }
                                    >
                                        <PlayingCard card={card} aceLow />
                                        {(captured || locked) && (
                                            <small>
                                                {captured ? 'Ăn' : 'Giữ'}
                                            </small>
                                        )}
                                    </button>
                                );
                            })}
                        </div>
                        <div className="phom-row phom-own">
                            <strong>
                                {completed
                                    ? 'Hạng ' + mine.place + ' · ' + own?.rank
                                    : 'Đã đánh ' +
                                      mine.discards.length +
                                      '/' +
                                      p.rounds}
                            </strong>
                            {p.groups.length > 0 && !completed && (
                                <button
                                    type="button"
                                    className="phom-sort"
                                    aria-pressed={grouped}
                                    onClick={() => setGrouped(!grouped)}
                                >
                                    {grouped ? 'Xếp theo số' : 'Xếp phỏm'}
                                </button>
                            )}
                            <MiniCards cards={mine.discards} muted={taken} />
                            {game.stake > 0 && (
                                <span className="phom-stake">
                                    Cọc {game.stake.toLocaleString('vi-VN')}
                                    <span> Vietcoin</span>
                                </span>
                            )}
                        </div>
                        {mine.melds.length > 0 && (
                            <div className="phom-row phom-melds">
                                Phỏm{' '}
                                {mine.melds.map((group) => (
                                    <MiniCards key={group[0]} cards={group} />
                                ))}
                            </div>
                        )}
                    </>
                ) : (
                    <div className="phom-preview">
                        <div>
                            {[19, 23, 27].map((card) => (
                                <PlayingCard key={card} card={card} aceLow />
                            ))}
                        </div>
                        <strong>Phỏm</strong>
                        <span>2 – 4 người · Số lượt theo số ghế</span>
                    </div>
                )}
            </section>
            {game && p && !completed && (
                <div className="phom-actions">
                    <Button
                        size="sm"
                        variant={p.canDraw ? 'primary' : 'outline'}
                        disabled={!p.canDraw || busy}
                        icon={ArrowDownToLine}
                        onClick={() => onPlay('draw')}
                    >
                        Bốc bài
                    </Button>
                    <Button
                        size="sm"
                        variant={p.canTake ? 'secondary' : 'outline'}
                        disabled={!p.canTake || busy}
                        icon={Hand}
                        onClick={() => onPlay('take')}
                    >
                        Ăn bài
                    </Button>
                    <Button
                        size="sm"
                        disabled={!canDiscard || busy}
                        icon={ArrowUpFromLine}
                        onClick={() => onPlay('discard', selected)}
                    >
                        Đánh
                    </Button>
                </div>
            )}
        </>
    );
}
