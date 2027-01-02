const art: Record<string, string> = {
    'Cờ vua': 'co-vua.jpg',
    'Cờ tướng': 'co-tuong.jpg',
    'Bi-a 8 bóng': 'bi-a.jpg',
    Liêng: 'lieng.jpg',
    Poker: 'poker.svg',
    Phỏm: 'phom.svg',
};

export function GameArt({ name }: { name: string }) {
    return (
        <img
            className="game-art"
            src={'/images/games/' + art[name]}
            width="1000"
            height="563"
            alt=""
            aria-hidden
        />
    );
}
