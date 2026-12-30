import {
    ArcadeRoomLobby,
    type LobbyProps,
} from '@/components/arcade-room-lobby';
import { AudioControls } from '@/components/chess/audio-controls';
import { useChessSound } from '@/components/chess/use-chess-sound';
import { play } from '@/routes/games/xiangqi';

export default function XiangqiRooms(props: LobbyProps) {
    const audio = useChessSound('lobby');

    return (
        <ArcadeRoomLobby
            {...props}
            gameName="Cờ tướng"
            title="Sảnh cờ tướng"
            playHref={play.url()}
            tools={<AudioControls sound={audio} gameName="Cờ tướng" />}
            onJoin={(status) =>
                audio.playSound(
                    status === 'playing' || status === 'ready' ? 'ready' : 'ui',
                )
            }
        />
    );
}
