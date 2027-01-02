import { Bot, CircleHelp, Coins, Crown, UserRound } from 'lucide-react';
import type { CSSProperties } from 'react';
import { Button, Modal, Stack, Text } from '@/components';
import { sceneBackdrop } from '@/components/arcade/scene-backdrop';
import type { GraphicsPreferences } from '@/components/chess/graphics-preferences';
import { PlayingCard, TurnIndicator } from '@/components/lieng/table';
import { moveNames } from '@/components/lieng/types';
import type { LiengGame } from '@/components/lieng/types';
import { coinAmount } from '@/components/vietcoin';

export function PokerRules() {
    return (
        <Modal
            title="Poker · Texas Hold’em"
            trigger={
                <Button
                    size="sm"
                    variant="outline"
                    iconOnly
                    icon={CircleHelp}
                    aria-label="Luật Poker"
                />
            }
        >
            <Stack gap="sm">
                <Text size="sm">
                    Mỗi người nhận 2 lá riêng. Chọn 5 lá mạnh nhất từ bài riêng
                    và 5 lá chung. Bạn có thể dùng cả 5 lá chung. Người còn bài
                    cuối cùng thắng ngay.
                </Text>
                <Text size="sm">
                    Nút chia bài (D) xoay sau mỗi ván. Hai ghế sau D đặt cược
                    nhỏ (SB, nửa cọc làm tròn lên) và cược lớn (BB, một cọc).
                    Bàn 2 người thì D đặt SB. Đấu thử có 100 điểm mỗi ghế, SB 5
                    và BB 10.
                </Text>
                <Text size="sm">
                    Trước khi mở bài chung, ghế sau BB đi trước. Mở lần lượt 3
                    lá (Flop), 1 lá (Turn) và 1 lá (River). Từ Flop, ghế còn
                    chơi sau D đi trước. Online có 20 giây mỗi lượt. Hết giờ sẽ
                    xem nếu đã góp đủ, nếu còn thiếu sẽ úp bài.
                </Text>
                <Text size="sm">
                    Tố tối thiểu bằng lần tăng đủ gần nhất, đầu vòng là một BB.
                    Ô tố ghi số góp thêm, gồm cả phần cần theo. Bạn có thể tất
                    tay bằng số dư khả dụng. Máy vào bàn với quỹ 5 cọc.
                </Text>
                <Text size="sm">
                    Từ mạnh đến yếu gồm thùng phá sảnh, tứ quý, cù lũ, thùng,
                    sảnh, bộ ba, hai đôi, một đôi và mậu thầu. A có thể đứng đầu
                    sảnh A–2–3–4–5. Không phân thắng thua bằng chất.
                </Text>
                <Text size="sm">
                    Chỉ tranh phần quỹ mình đã góp. Mức vượt quá tạo quỹ phụ,
                    phần không ai theo được hoàn. Bằng bài thì chia đều, phần lẻ
                    ưu tiên người thắng đầu tiên sau D.
                </Text>
            </Stack>
        </Modal>
    );
}

export function pokerResult(game: LiengGame) {
    const winners = game.poker?.winners ?? [];
    if (winners.length > 1)
        return (
            'Các ghế nhận thưởng · ' +
            winners.map((i) => game.seats[i].name).join(', ')
        );
    if (game.winner == null) return '';
    const winner = game.seats[game.winner];
    return (
        winner.name +
        (game.showdown
            ? ' thắng với ' + winner.rank
            : ' thắng vì các ghế khác đã úp bài')
    );
}

function position(game: LiengGame, index: number) {
    const dealer = index === game.dealer;
    if (index === game.poker?.small) return dealer ? 'D · SB' : 'SB';
    if (index === game.poker?.big) return 'BB';
    return dealer ? 'D' : '';
}

function Pair({ cards }: { cards: number[] | null }) {
    return (
        <div className="poker-pair" key={cards ? 'face' : 'back'}>
            <PlayingCard card={cards?.[0] ?? null} />
            <PlayingCard card={cards?.[1] ?? null} />
        </div>
    );
}

export function PokerTable({
    game,
    graphics,
    remaining,
    nextSeconds,
    unavailable,
}: {
    game: LiengGame | null;
    graphics: GraphicsPreferences;
    remaining?: number;
    nextSeconds?: number;
    unavailable: boolean;
}) {
    const poker = game?.poker;
    const viewer = game?.viewer;
    const mine = viewer != null ? game?.seats[viewer] : null;
    const money = (n: number) =>
        game?.stake ? coinAmount(n) : n.toLocaleString('vi-VN') + ' điểm';
    const finished = game?.winner != null;
    return (
        <section
            className="lieng-stage poker-stage"
            aria-label="Bàn Poker"
            data-board={graphics.board}
            data-pieces={graphics.pieces}
            data-detail={graphics.detail}
            style={
                {
                    '--arcade-scene': sceneBackdrop(graphics.backdrop),
                } as CSSProperties
            }
        >
            <div className="lieng-felt" aria-hidden />
            {game && poker ? (
                <div className="poker-layout" key={game.id}>
                    <div className="poker-seats">
                        {Array.from(
                            {
                                length:
                                    game.seats.length -
                                    (viewer == null ? 0 : 1),
                            },
                            (_, offset) => {
                                const index =
                                    ((viewer ?? -1) + offset + 1) %
                                    game.seats.length;
                                const seat = game.seats[index];
                                const won = poker.winners.includes(index);
                                const Icon = won
                                    ? Crown
                                    : seat.bot
                                      ? Bot
                                      : UserRound;
                                const role = position(game, index);
                                const label =
                                    finished && seat.rank
                                        ? seat.rank
                                        : seat.action
                                          ? moveNames[seat.action]
                                          : 'Chờ lượt';
                                return (
                                    <div
                                        className="poker-seat"
                                        key={index}
                                        data-folded={seat.folded || undefined}
                                        data-active={
                                            (!finished &&
                                                index === game.turn) ||
                                            undefined
                                        }
                                        data-won={won || undefined}
                                    >
                                        <div className="poker-name">
                                            <Icon aria-hidden />
                                            <strong>{seat.name}</strong>
                                            {role && <b>{role}</b>}
                                        </div>
                                        <Pair cards={seat.cards} />
                                        <span>{label}</span>
                                        <strong
                                            title={
                                                won
                                                    ? 'Nhận từ quỹ'
                                                    : 'Tổng đã góp'
                                            }
                                        >
                                            {won ? '+' : ''}
                                            {(won
                                                ? seat.awarded
                                                : seat.paid
                                            ).toLocaleString('vi-VN')}
                                        </strong>
                                    </div>
                                );
                            },
                        )}
                    </div>
                    <div className="poker-center">
                        <div className="poker-pot">
                            <span>{poker.street}</span>
                            <Coins aria-hidden />{' '}
                            <strong aria-label={'Tổng cược ' + money(game.pot)}>
                                {money(game.pot)}
                            </strong>
                        </div>
                        <div className="poker-board" aria-label="Năm lá chung">
                            {Array.from({ length: 5 }, (_, i) =>
                                poker.board[i] != null ? (
                                    <PlayingCard
                                        key={poker.board[i]}
                                        card={poker.board[i]}
                                    />
                                ) : (
                                    <i key={'blank' + i} aria-hidden />
                                ),
                            )}
                        </div>
                    </div>
                    <div className="poker-bottom">
                        {mine && viewer != null && (
                            <div
                                className="poker-own"
                                data-folded={mine.folded || undefined}
                            >
                                <Pair cards={mine.cards} />
                                <div>
                                    <div className="poker-name">
                                        {position(game, viewer) && (
                                            <b>{position(game, viewer)}</b>
                                        )}
                                        <strong>
                                            {mine.folded
                                                ? 'Đã úp bài'
                                                : mine.rank}
                                        </strong>
                                    </div>
                                    <span>Đã góp {money(mine.paid)}</span>
                                    {finished ? (
                                        <span>
                                            Nhận{' '}
                                            {money(
                                                mine.awarded + mine.returned,
                                            )}
                                        </span>
                                    ) : mine.allIn ? (
                                        <span>Tất tay</span>
                                    ) : poker.remaining != null ? (
                                        <span>
                                            Còn {money(poker.remaining)}
                                        </span>
                                    ) : null}
                                </div>
                            </div>
                        )}
                        <div className="poker-status">
                            {finished ? (
                                <strong role="status">
                                    {nextSeconds != null
                                        ? 'Ván mới sau ' + nextSeconds + ' giây'
                                        : 'Đã kết thúc ván'}
                                </strong>
                            ) : (
                                <TurnIndicator
                                    game={game}
                                    remaining={remaining}
                                    unavailable={unavailable}
                                />
                            )}
                            {!finished && (
                                <span>
                                    {game.actions.call != null &&
                                    game.actions.call < game.toCall
                                        ? 'Theo hết ' + money(game.actions.call)
                                        : game.viewer === game.turn &&
                                            game.toCall > 0
                                          ? 'Cần theo ' + money(game.toCall)
                                          : 'Cược vòng này ' +
                                            money(poker.price)}
                                </span>
                            )}
                        </div>
                    </div>
                </div>
            ) : (
                <div className="poker-waiting">Poker · Texas Hold’em</div>
            )}
        </section>
    );
}
