import effectsUrl from '../../audio/chess/effects.wav?url';

export { effectsUrl };

export const resultCues = {
    win: { offset: 7, length: 0.55 },
    loss: { offset: 8, length: 0.9 },
    draw: { offset: 9, length: 0.56 },
} as const;

export type GameOutcome = keyof typeof resultCues;
