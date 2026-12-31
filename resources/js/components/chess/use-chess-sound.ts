import { useSoundscape } from '@/components/arcade/use-soundscape';
import { chessAudioPreferences } from './audio-preferences';
import { chessSoundscape } from './soundscape';

export function useChessSound() {
    return useSoundscape(chessSoundscape, chessAudioPreferences);
}
