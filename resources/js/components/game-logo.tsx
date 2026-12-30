type GameLogoProps = {
    variant?: 'compact' | 'hero';
};

export function GameLogo({ variant = 'compact' }: GameLogoProps) {
    return (
        <span className="game-logo" data-variant={variant}>
            <span className="game-logo-mark" aria-hidden="true">
                <span className="game-logo-g" />
                <span className="game-logo-v" />
            </span>
            <span>game việt</span>
        </span>
    );
}
