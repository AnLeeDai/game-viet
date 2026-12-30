import {
    ArcadeRoomLobby,
    type LobbyProps,
} from '@/components/arcade-room-lobby';
import { unlockPoolAudio } from '@/components/pool/audio';
import { play } from '@/routes/games/pool';

export default function PoolRooms(props: LobbyProps) {
    return (
        <ArcadeRoomLobby
            {...props}
            gameName="Bi-a 8 bóng"
            title="Sảnh bi-a"
            playHref={play.url()}
            onInteract={unlockPoolAudio}
        />
    );
}
