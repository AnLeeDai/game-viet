import effectsUrl from '../../../audio/lieng/effects.wav?url';
import { createAudioPreferences } from '@/components/arcade/audio-preferences';
import { Soundscape } from '@/components/arcade/soundscape';
import { useSoundscape } from '@/components/arcade/use-soundscape';

const preferences = createAudioPreferences('gameviet.lieng.audio');

// Each cue starts on its own second in the foley sprite.
const check = { offset: 6, length: 0.2 };
const call = { offset: 2, length: 0.4 };
const cues = {
    deal: { offset: 0, length: 0.25 },
    fold: { offset: 1, length: 0.35 },
    call,
    raise: { offset: 3, length: 0.65 },
    reveal: { offset: 4, length: 0.51 },
    tick: { offset: 5, length: 0.18 },
    check,
    ready: { offset: 7, length: 0.94 },
    win: { offset: 8, length: 0.82 },
    loss: { offset: 9, length: 0.78 },
    ui: check,
    capture: call,
};
const soundscape = new Soundscape(effectsUrl, cues, preferences.defaults);

export function useLiengSound() {
    return useSoundscape(soundscape, preferences);
}
