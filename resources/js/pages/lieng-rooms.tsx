import { ArcadeRoomLobby } from '@/components/arcade-room-lobby';
import type { LobbyProps } from '@/components/arcade-room-lobby';
import { AudioControls } from '@/components/chess/audio-controls';
import { useLiengSound } from '@/components/lieng/use-lieng-sound';
import { play as pokerPlay } from '@/routes/games/poker';
import { play as phomPlay } from '@/routes/games/phom';
import { play } from '@/routes/games/lieng';

export default function LiengRooms(
    props: LobbyProps & {
        phom: boolean;
        poker: boolean;
        reserveMultiplier: number;
    },
) {
    const name = props.poker ? 'Poker' : props.phom ? 'Phỏm' : 'Liêng';
    const audio = useLiengSound();
    return (
        <ArcadeRoomLobby
            {...props}
            gameName={name}
            title={'Sảnh ' + name}
            playHref={
                props.poker
                    ? pokerPlay.url()
                    : props.phom
                      ? phomPlay.url()
                      : play.url()
            }
            tools={<AudioControls sound={audio} gameName={name} />}
            onJoin={() => audio.playSound('ready')}
        />
    );
}
