import {
    ArcadeRoomLobby,
    type LobbyProps,
} from '@/components/arcade-room-lobby';
import { AudioControls } from '@/components/chess/audio-controls';
import { useChessSound } from '@/components/chess/use-chess-sound';
import { play } from '@/routes/games';

export default function ChessRooms(props: LobbyProps) {
    const audio = useChessSound('lobby');

    return (
        <ArcadeRoomLobby
            {...props}
            gameName="Cờ vua"
            title="Sảnh cờ vua"
            playHref={play.url('co-vua')}
            tools={<AudioControls sound={audio} />}
            onJoin={(status) =>
                audio.playSound(
                    status === 'playing' || status === 'ready' ? 'ready' : 'ui',
                )
            }
        />
    );
}
