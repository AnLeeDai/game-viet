import { Link } from '@inertiajs/react';
import { ArrowRight, Play, Search, X } from 'lucide-react';
import { useState } from 'react';
import { Button, Card, Input, Select, Stack, Text } from '@/components';
import { ArcadeLayout } from '@/components/arcade-layout';
import { index } from '@/routes/games';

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
};

function PlayLink({ game }: { game: Game }) {
    function prepare() {
        void gameModules[game.slug]?.().catch(() => {});
    }
    return (
        <Button asChild icon={Play}>
            <Link
                href={game.href}
                aria-label={`Chơi ngay ${game.title}`}
                onPointerEnter={prepare}
                onPointerDown={prepare}
                onFocus={prepare}
            >
                Chơi ngay
            </Link>
        </Button>
    );
}

function GameCard({ game }: { game: Game }) {
    return (
        <Card
            className="portal-game-card"
            padding="none"
            gap="none"
            aria-labelledby={`game-${game.slug}`}
        >
            <div className="portal-cover">
                <img
                    src={game.cover}
                    alt=""
                    width={1000}
                    height={563}
                    loading="lazy"
                />
            </div>
            <Stack className="portal-game-body" gap="sm">
                <Text
                    as="span"
                    size="sm"
                    tone="muted"
                    className="portal-game-category"
                >
                    {game.category}
                </Text>
                <Text as="h2" size="xl" weight="bold" id={`game-${game.slug}`}>
                    {game.title}
                </Text>
                <Text
                    tone="muted"
                    size="sm"
                    className="portal-game-description"
                >
                    {game.description}
                </Text>
                <div className="portal-card-action">
                    <PlayLink game={game} />
                </div>
            </Stack>
        </Card>
    );
}

function GameGrid({ games }: { games: Game[] }) {
    return (
        <div className="portal-catalogue-grid" aria-label="Danh sách game">
            {games.map((game) => (
                <GameCard key={game.slug} game={game} />
            ))}
        </div>
    );
}

function Home({ games }: { games: Game[] }) {
    return (
        <section
            className="portal-catalogue"
            aria-labelledby="portal-home-title"
        >
            <div className="portal-catalogue-top">
                <Text
                    as="h1"
                    id="portal-home-title"
                    className="portal-catalogue-title"
                    weight="bold"
                >
                    Chọn game
                </Text>
                <Button asChild variant="outline">
                    <Link href={index.url()}>
                        Tất cả game <ArrowRight size={16} aria-hidden="true" />
                    </Link>
                </Button>
            </div>
            <GameGrid games={games} />
        </section>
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
            <div className="portal-catalogue-top">
                <Text
                    as="h1"
                    id="portal-catalogue-title"
                    className="portal-catalogue-title"
                    weight="bold"
                >
                    Game Online
                </Text>
                <div className="portal-catalogue-tools">
                    <Input
                        label="Tìm game"
                        icon={Search}
                        type="search"
                        placeholder="Nhập tên game"
                        value={query}
                        onChange={(event) =>
                            setQuery(event.currentTarget.value)
                        }
                    />
                    <Select
                        label="Thể loại"
                        value={category}
                        onValueChange={setCategory}
                        options={[
                            { value: 'all', label: 'Tất cả thể loại' },
                            ...categories.map((label) => ({
                                value: label,
                                label,
                            })),
                        ]}
                    />
                </div>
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
