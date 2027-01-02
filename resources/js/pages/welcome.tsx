import { Link } from '@inertiajs/react';
import {
    ArrowRight,
    ChevronLeft,
    ChevronRight,
    Compass,
    Globe2,
    Play,
    Search,
    UsersRound,
    X,
} from 'lucide-react';
import { useState } from 'react';
import { Button, Input, Text } from '@/components';
import { ArcadeLayout } from '@/components/arcade-layout';
import { index } from '@/routes/games';
import { index as poolRooms } from '@/routes/games/pool/rooms';
import { index as chessRooms } from '@/routes/games/chess/rooms';
import { index as xiangqiRooms } from '@/routes/games/xiangqi/rooms';
import { index as liengRooms } from '@/routes/games/lieng/rooms';
import { index as pokerRooms } from '@/routes/games/poker/rooms';
import { index as phomRooms } from '@/routes/games/phom/rooms';

type Game = {
    slug: string;
    title: string;
    category: string;
    description: string;
    cover: string;
    href: string;
};

type WelcomeProps = {
    games: Game[];
    catalogue: boolean;
};

// Load the code alongside the page request. Never prefetch a game URL:
// entering a solo game can close an earlier wager.
const gameModules: Record<string, () => Promise<unknown>> = {
    'co-vua': () => import('./chess'),
    'co-tuong': () => import('./xiangqi'),
    'bi-a': () => import('./pool'),
    lieng: () => import('./lieng'),
    phom: () => import('./lieng'),
    poker: () => import('./lieng'),
};

const rooms: Record<string, () => string> = {
    'bi-a': poolRooms.url,
    'co-vua': chessRooms.url,
    'co-tuong': xiangqiRooms.url,
    lieng: liengRooms.url,
    phom: phomRooms.url,
    poker: pokerRooms.url,
};

function GameLinks({
    game,
    compact = false,
}: {
    game: Game;
    compact?: boolean;
}) {
    function prepare() {
        void gameModules[game.slug]?.().catch(() => {});
    }
    return (
        <div className="game-links">
            <Button asChild icon={Play} variant={compact ? 'ghost' : 'primary'}>
                <Link
                    href={game.href}
                    aria-label={'Chơi ngay ' + game.title}
                    onPointerEnter={prepare}
                    onPointerDown={prepare}
                    onFocus={prepare}
                >
                    Chơi ngay
                </Link>
            </Button>
            <Button asChild variant="outline" icon={Globe2}>
                <Link
                    href={rooms[game.slug]()}
                    aria-label={'Vào sảnh ' + game.title}
                    title={'Vào sảnh ' + game.title}
                >
                    {compact ? 'Sảnh' : 'Vào sảnh'}
                </Link>
            </Button>
        </div>
    );
}

function GameGrid({
    games,
    compact = false,
}: {
    games: Game[];
    compact?: boolean;
}) {
    return (
        <div className="game-shelf" data-compact={compact || undefined}>
            {games.map((game) => (
                <article key={game.slug} className="shelf-item">
                    <div className="shelf-art">
                        <img
                            src={game.cover}
                            width={1000}
                            height={563}
                            loading="lazy"
                            alt=""
                        />
                        <span>
                            <UsersRound size={13} aria-hidden />
                            {game.slug === 'lieng' || game.slug === 'poker'
                                ? '2–6'
                                : game.slug === 'phom'
                                  ? '2–4'
                                  : '2'}
                        </span>
                    </div>
                    <div className="shelf-body">
                        <p className="shelf-category">{game.category}</p>
                        <h2>{game.title}</h2>
                        {!compact && (
                            <p className="shelf-description">
                                {game.description}
                            </p>
                        )}
                        <GameLinks game={game} compact={compact} />
                    </div>
                </article>
            ))}
        </div>
    );
}

function Spotlight({ games }: { games: Game[] }) {
    const [position, setPosition] = useState(0);
    const game = games[position];
    return (
        <section className="spotlight" aria-label="Trò chơi nổi bật">
            <img
                key={game.slug}
                className="game-art"
                src={game.cover}
                alt=""
                fetchPriority="high"
            />
            <div className="spotlight-copy" aria-live="polite">
                <span className="club-eyebrow">
                    <Compass size={16} aria-hidden />
                    Tiêu điểm
                </span>
                <h1>{game.title}</h1>
                <p>{game.description}</p>
                <GameLinks game={game} />
            </div>
            <div className="spotlight-controls">
                <div className="spotlight-steps" aria-hidden>
                    {games.map(({ slug }, i) => (
                        <span
                            key={slug}
                            data-current={i === position || undefined}
                        />
                    ))}
                </div>
                <Button
                    icon={ChevronLeft}
                    iconOnly
                    variant="outline"
                    aria-label="Game trước"
                    onClick={() =>
                        setPosition(
                            (position + games.length - 1) % games.length,
                        )
                    }
                />
                <Button
                    icon={ChevronRight}
                    iconOnly
                    variant="outline"
                    aria-label="Game tiếp theo"
                    onClick={() => setPosition((position + 1) % games.length)}
                />
            </div>
        </section>
    );
}

function Home({ games }: { games: Game[] }) {
    return (
        <>
            {games.length > 0 && <Spotlight games={games} />}
            <div className="club-title-row">
                <h2>Chọn trò chơi</h2>
                <Link className="club-text-link" href={index.url()}>
                    Tất cả game <ArrowRight size={16} aria-hidden />
                </Link>
            </div>
            <GameGrid games={games} compact />
        </>
    );
}

function searchKey(value: string) {
    return value
        .toLocaleLowerCase('vi')
        .normalize('NFD')
        .replace(/\p{Diacritic}/gu, '')
        .replaceAll('đ', 'd')
        .replace(/[^\p{Letter}\p{Number}]+/gu, '');
}

function Catalogue({ games }: { games: Game[] }) {
    const [query, setQuery] = useState('');
    const [category, setCategory] = useState('all');
    const categories = [...new Set(games.map((game) => game.category))];
    const search = searchKey(query);
    const visibleGames = games.filter(
        (game) =>
            (category === 'all' || game.category === category) &&
            searchKey(game.title).includes(search),
    );

    function reset() {
        setQuery('');
        setCategory('all');
    }

    return (
        <section
            className="portal-catalogue"
            aria-labelledby="portal-catalogue-title"
        >
            <div className="club-title-row">
                <h1 id="portal-catalogue-title">Game Online</h1>
                <Input
                    label="Tìm game"
                    icon={Search}
                    type="search"
                    placeholder="Tìm trò chơi…"
                    value={query}
                    onChange={(event) => setQuery(event.currentTarget.value)}
                />
            </div>
            <div
                className="catalogue-filters"
                role="group"
                aria-label="Thể loại"
            >
                {['all', ...categories].map((value) => (
                    <Button
                        key={value}
                        variant={category === value ? 'secondary' : 'ghost'}
                        aria-pressed={category === value}
                        onClick={() => setCategory(value)}
                    >
                        {value === 'all' ? 'Tất cả' : value}
                    </Button>
                ))}
            </div>
            {visibleGames.length > 0 ? (
                <GameGrid games={visibleGames} />
            ) : (
                <div className="portal-catalogue-empty">
                    <Text role="status" tone="muted">
                        Không tìm thấy game phù hợp.
                    </Text>
                    <Button
                        size="sm"
                        variant="outline"
                        icon={X}
                        onClick={reset}
                    >
                        Bỏ bộ lọc
                    </Button>
                </div>
            )}
        </section>
    );
}

export default function Welcome({ games, catalogue }: WelcomeProps) {
    return (
        <ArcadeLayout
            title={catalogue ? 'Game Online' : ''}
            activePage={catalogue ? 'games' : 'home'}
        >
            {catalogue ? <Catalogue games={games} /> : <Home games={games} />}
        </ArcadeLayout>
    );
}
