import { ArcadeRoomLobby } from '@/components/arcade-room-lobby';
import type { LobbyProps } from '@/components/arcade-room-lobby';
import { AudioControls } from '@/components/chess/audio-controls';
import { useLiengSound } from '@/components/lieng/use-lieng-sound';
import { play } from '@/routes/games/lieng';

export default function LiengRooms(props: LobbyProps) {
    const audio = useLiengSound();
    return (
        <ArcadeRoomLobby
            {...props}
            gameName="Liêng"
            title="Sảnh Liêng"
            playHref={play.url()}
            tools={<AudioControls sound={audio} gameName="Liêng" />}
            onJoin={() => audio.playSound('ready')}
        />
    );
}
