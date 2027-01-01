import { Bot, Coins, Timer, UserRound } from 'lucide-react';
import type { CSSProperties } from 'react';
import { Text } from '@/components';
import { sceneBackdrop } from '@/components/arcade/scene-backdrop';
import type { GraphicsPreferences } from '@/components/chess/graphics-preferences';
import { coinAmount } from '@/components/vietcoin';
import type { LiengGame, Move, Seat } from './types';
import { moveNames } from './types';

const suits = ['♠', '♣', '♦', '♥'];
const suitNames = ['bích', 'tép', 'rô', 'cơ'];
const ranks = [
    '2',
    '3',
    '4',
    '5',
    '6',
    '7',
    '8',
    '9',
    '10',
    'J',
    'Q',
    'K',
    'A',
];

export function PlayingCard({
    card,
    aceLow = false,
}: {
    card: number | null;
    aceLow?: boolean;
}) {
    if (card === null)
        return <span className="lieng-card" data-back aria-hidden="true" />;

    const suit = card % 4;
    const rank = ranks[(Math.floor(card / 4) + (aceLow ? 12 : 0)) % 13];
    return (
        <span
            className="lieng-card"
            data-red={suit >= 2 || undefined}
            role="img"
            aria-label={`${rank} ${suitNames[suit]}`}
        >
            <span aria-hidden="true">{rank}</span>
            <span aria-hidden="true">{suits[suit]}</span>
        </span>
    );
}

function Cards({
    cards,
    reveal,
}: {
    cards: number[] | null;
    reveal?: boolean;
}) {
    return (
        <div
            className="lieng-cards"
            data-reveal={reveal && cards != null ? true : undefined}
            aria-label={cards ? 'Ba lá bài' : 'Ba lá bài úp'}
        >
            {Array.from({ length: 3 }, (_, slot) => (
                <PlayingCard key={slot} card={cards?.[slot] ?? null} />
            ))}
        </div>
    );
}

function MoveLabel({ action, revision }: { action: Move; revision: number }) {
    return (
        <span
            key={revision}
            className="lieng-action"
            data-action={action}
            data-recent={revision > 0 || undefined}
        >
            {moveNames[action]}
        </span>
    );
}

function Player({
    seat,
    active,
    won,
    paidLabel,
    reveal,
    revision,
}: {
    seat: Seat;
    active: boolean;
    won: boolean;
    paidLabel: string;
    reveal: boolean;
    revision: number;
}) {
    const Icon = seat.bot ? Bot : UserRound;
    return (
        <div
            className="lieng-player"
            data-turn={active || undefined}
            data-folded={seat.folded || undefined}
            data-winner={won || undefined}
        >
            <div className="lieng-player-name">
                <Icon size={14} aria-hidden="true" />
                <span>{seat.name}</span>
            </div>
            <Cards cards={seat.cards} reveal={reveal} />
            {seat.rank || !seat.action ? (
                <span className="lieng-action">
                    {seat.rank ?? 'Đã góp sàn'}
                </span>
            ) : (
                <MoveLabel action={seat.action} revision={revision} />
            )}
            <span className="lieng-paid">{paidLabel}</span>
        </div>
    );
}

function TurnIndicator({
    game,
    remaining,
    unavailable,
}: {
    game: LiengGame;
    remaining?: number;
    unavailable: boolean;
}) {
    const ownTurn = game.turn === game.viewer;
    const timed = game.deadline !== null && !unavailable;
    const urgent = remaining !== undefined && remaining <= 5;
    const label = unavailable
        ? 'Đã ngắt kết nối'
        : remaining === 0
          ? 'Đang chuyển lượt'
          : ownTurn
            ? 'Đến lượt bạn'
            : game.computerTurn
              ? `${game.seats[game.turn].name} đang suy nghĩ`
              : `Lượt ${game.seats[game.turn].name}`;

    return (
        <div
            className="lieng-turn-indicator"
            data-urgent={(timed && urgent) || undefined}
            data-own={ownTurn || undefined}
        >
            <div className="lieng-turn-caption">
                <span role="status">{label}</span>
                {timed && remaining !== undefined && (
                    <span className="lieng-turn-count" role="timer">
                        <Timer size={13} aria-hidden="true" /> {remaining}s
                    </span>
                )}
                {game.computerTurn && (
                    <span className="lieng-thinking" aria-hidden="true">
                        <i />
                        <i />
                        <i />
                    </span>
                )}
            </div>
            {timed && remaining !== undefined && (
                <div
                    className="lieng-turn-track"
                    role="progressbar"
                    aria-label="Thời gian còn lại"
                    aria-valuemax={game.turnSeconds}
                    aria-valuenow={Math.min(game.turnSeconds, remaining)}
                    aria-valuetext={`${remaining} giây`}
                >
                    <span
                        style={{
                            transform: `scaleX(${Math.min(1, remaining / game.turnSeconds)})`,
                        }}
                    />
                </div>
            )}
        </div>
    );
}

export function LiengTable({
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
    const mine =
        game?.viewer === null || game === null ? null : game.seats[game.viewer];
    const occupied =
        game?.seats
            .map((seat, index) => ({ seat, index }))
            .filter(({ index }) => index !== game.viewer) ?? [];
    const balanceText =
        game && (game.stake > 0 ? coinAmount(game.pot) : `${game.pot} điểm`);

    return (
        <section
            className="lieng-stage"
            aria-label="Bàn Liêng"

            data-board={graphics.board}
            data-pieces={graphics.pieces}

            data-detail={graphics.detail}
            style={
                {
                    '--arcade-scene': sceneBackdrop(graphics.backdrop),
                } as CSSProperties
            }
        >
            <div className="lieng-felt" aria-hidden="true" />
            <div className="lieng-table-content" key={game?.id ?? 'waiting'}>
                {game ? (
                    <>
                        <div
                            className="lieng-opponents"
                            data-seats={occupied.length}
                        >
                            {occupied.map(({ seat, index }) => (
                                <Player
                                    key={index}
                                    seat={seat}
                                    active={
                                        game.winner === null &&
                                        game.turn === index
                                    }
                                    won={game.winner === index}
                                    reveal={game.showdown}
                                    revision={
                                        game.lastMove?.seat === index
                                            ? game.version
                                            : 0
                                    }
                                    paidLabel={
                                        game.stake
                                            ? coinAmount(seat.paid)
                                            : `${seat.paid} điểm`
                                    }
                                />
                            ))}
                        </div>
                        <div className="lieng-pot">
                            <span className="lieng-pot-icon" key={game.pot}>
                                <Coins size={19} aria-hidden="true" />
                            </span>
                            <div>
                                <Text as="span" size="sm">
                                    Tổng cược
                                    {game.stake > 0 &&
                                        (game.balanced
                                            ? ' · Cân bằng'
                                            : ' · Theo ví')}
                                </Text>
                                <Text weight="bold">{balanceText}</Text>
                            </div>
                        </div>
                        {mine && (
                            <div
                                className="lieng-hand"
                                data-folded={mine.folded || undefined}
                                data-winner={
                                    game.winner === game.viewer || undefined
                                }
                            >
                                <Cards cards={mine.cards} />
                                <div className="lieng-hand-caption">
                                    <Text size="sm" weight="bold">
                                        Bài của bạn
                                        {mine.rank ? ` · ${mine.rank}` : ''}
                                    </Text>
                                    <span className="lieng-own-paid">
                                        Đã góp{' '}
                                        {game.stake
                                            ? coinAmount(mine.paid)
                                            : mine.paid + ' điểm'}
                                    </span>
                                    {mine.action && (
                                        <MoveLabel
                                            action={mine.action}
                                            revision={
                                                game.lastMove?.seat ===
                                                game.viewer
                                                    ? game.version
                                                    : 0
                                            }
                                        />
                                    )}
                                </div>
                            </div>
                        )}
                        <div className="lieng-turn-slot">
                            {game.winner === null ? (
                                <TurnIndicator
                                    game={game}
                                    remaining={remaining}
                                    unavailable={unavailable}
                                />
                            ) : (
                                nextSeconds !== undefined && (
                                    <div
                                        className="lieng-turn-indicator"
                                        role="timer"
                                    >
                                        <div className="lieng-turn-caption">
                                            {nextSeconds > 0
                                                ? `Ván mới sau ${nextSeconds} giây`
                                                : 'Đang chờ chia bài'}
                                        </div>
                                    </div>
                                )
                            )}
                        </div>
                    </>
                ) : (
                    <div className="lieng-preview">
                        <Cards cards={null} />
                        <Text weight="bold">Chờ chia bài</Text>
                    </div>
                )}
            </div>
        </section>
    );
}
