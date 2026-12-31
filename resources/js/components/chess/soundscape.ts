import { chessAudioPreferences } from './audio-preferences';
import { Soundscape } from '@/components/arcade/soundscape';
import { effectsUrl, resultCues } from '@/components/game-result-audio';

// The effects sprite starts each recorded cue on a whole second.
const cues = {
    select: { offset: 0, length: 0.33 },
    move: { offset: 1, length: 0.57 },
    capture: { offset: 2, length: 0.54 },
    castle: { offset: 3, length: 0.55 },
    promote: { offset: 4, length: 0.55 },
    check: { offset: 5, length: 0.62 },
    ready: { offset: 6, length: 0.55 },
    ...resultCues,
    ui: { offset: 10, length: 0.49 },
} as const;

export type AudioCue = keyof typeof cues;

export const chessSoundscape = new Soundscape(
    effectsUrl,
    cues,
    chessAudioPreferences.defaults,
);
