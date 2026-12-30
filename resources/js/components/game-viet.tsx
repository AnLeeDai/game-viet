import { GameBanner } from './game-banner';
import { GameLogo } from './game-logo';

export default function GameViet() {
    return <GameBanner title={<GameLogo variant="hero" />} fill />;
}
