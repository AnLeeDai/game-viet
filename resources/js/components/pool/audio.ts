import foleyUrl from '../../../audio/pool/foley.wav?url';
import { effectsUrl, resultCues } from '@/components/game-result-audio';
import type { GameOutcome } from '@/components/game-result-audio';
import type { PoolSound } from './types';

const cues = {
    cue: [0, 0.36],
    contact: [0.6, 0.32],
    cushion: [1.2, 0.4],
    pocket: [1.8, 0.67],
    roll: [2.6, 1.65],
} as const;

let context: AudioContext | undefined;
let request: Promise<ArrayBuffer> | undefined;
let decoding = false;
let foley: AudioBuffer | undefined;
let resultAudio: Promise<AudioBuffer> | undefined;

export function preloadPoolAudio() {
    request ??= fetch(foleyUrl).then((response) => {
        if (!response.ok) throw new Error('Pool audio unavailable');
        return response.arrayBuffer();
    });
    void request.catch(() => {
        request = undefined;
    });
}

export function stopPoolAudio() {
    const previous = context;
    context = undefined;
    decoding = false;
    if (previous) void previous.close().catch(() => {});
}

export function unlockPoolAudio() {
    try {
        context ??= new AudioContext();
        const current = context;
        if (current.state === 'suspended')
            void current.resume().catch(() => {});
        if (!foley && !decoding) {
            preloadPoolAudio();
            decoding = true;
            void request
                ?.then((buffer) => current.decodeAudioData(buffer))
                .then((buffer) => {
                    if (context === current) foley = buffer;
                })
                .catch(() => {
                    if (context === current) request = undefined;
                })
                .finally(() => {
                    if (context === current) decoding = false;
                });
        }
    } catch {
        // Audio is optional on browsers without Web Audio support.
    }
}

export function playPoolJoin() {
    if (context?.state !== 'running') return;
    const time = context.currentTime;
    for (const [index, frequency] of [480, 660].entries()) {
        const start = time + index * 0.1;
        const tone = context.createOscillator();
        const gain = context.createGain();
        tone.frequency.value = frequency;
        gain.gain.setValueAtTime(0.06, start);
        gain.gain.exponentialRampToValueAtTime(0.001, start + 0.14);
        tone.connect(gain).connect(context.destination);
        tone.start(start);
        tone.stop(start + 0.15);
    }
}

export function playPoolResult(outcome: GameOutcome) {
    if (context?.state !== 'running') return;
    const audio = context;
    resultAudio ??= fetch(effectsUrl)
        .then((response) => {
            if (!response.ok) throw new Error('Game result audio unavailable');
            return response.arrayBuffer();
        })
        .then((bytes) => audio.decodeAudioData(bytes));

    void resultAudio
        .then((buffer) => {
            if (
                context !== audio ||
                audio.state !== 'running' ||
                document.hidden
            )
                return;
            const { offset, length } = resultCues[outcome];
            const source = audio.createBufferSource();
            const gain = audio.createGain();
            source.buffer = buffer;
            gain.gain.value = 0.72;
            source.connect(gain).connect(audio.destination);
            source.onended = () => {
                source.disconnect();
                gain.disconnect();
            };
            source.start(0, offset, length);
        })
        .catch(() => {
            resultAudio = undefined;
        });
}

export function createShotAudio() {
    if (context?.state !== 'running' || !foley) return null;
    const audio = context;
    const sample = foley;
    const mix = audio.createGain();
    const dynamics = audio.createDynamicsCompressor();
    dynamics.threshold.value = -15;
    dynamics.knee.value = 9;
    dynamics.ratio.value = 5;
    dynamics.attack.value = 0.002;
    dynamics.release.value = 0.14;
    mix.connect(dynamics).connect(audio.destination);

    const rolling = audio.createBufferSource();
    const rollLevel = audio.createGain();
    const rollPan = audio.createStereoPanner?.();
    const rollFilter = audio.createBiquadFilter();
    rollFilter.type = 'lowpass';
    rollFilter.frequency.value = 720;
    rollLevel.gain.value = 0;
    rolling.buffer = sample;
    rolling.loop = true;
    rolling.loopStart = cues.roll[0];
    rolling.loopEnd = cues.roll[0] + cues.roll[1];
    rolling.connect(rollFilter).connect(rollLevel);
    if (rollPan) rollLevel.connect(rollPan).connect(mix);
    else rollLevel.connect(mix);
    rolling.start(0, rolling.loopStart);

    let stopped = false;
    let recentContact = -Infinity;

    return {
        event([, kind, x, y, force]: PoolSound, delay: number) {
            if (stopped) return;
            const start = audio.currentTime + Math.max(0, delay) / 1000;
            const soft = Math.sqrt(Math.max(0.012, force));
            const [offset, length] = cues[kind];
            const source = audio.createBufferSource();
            const level = audio.createGain();
            const pan = audio.createStereoPanner?.();
            const filter = audio.createBiquadFilter();
            const rapidContact =
                kind === 'contact' && start - recentContact < 0.027;
            if (kind === 'contact') recentContact = start;
            source.buffer = sample;
            source.playbackRate.value =
                kind === 'contact'
                    ? 0.87 + soft * 0.23 + ((x + y) % 41) / 510
                    : 0.91 + soft * 0.13;
            if (pan) pan.pan.value = (x / 500 - 1) * 0.7;
            filter.type = 'lowpass';
            filter.frequency.value =
                kind === 'contact' ? 2900 + 9000 * soft : 8500;
            const base =
                kind === 'cue' ? 0.75 : kind === 'pocket' ? 0.65 : 0.85;
            level.gain.value =
                (0.12 + 0.88 * soft) * base * (rapidContact ? 0.56 : 1);
            source.connect(filter).connect(level);
            if (pan) level.connect(pan).connect(mix);
            else level.connect(mix);
            source.onended = () => {
                source.disconnect();
                filter.disconnect();
                level.disconnect();
                pan?.disconnect();
            };
            source.start(start, offset, length);
        },
        roll(energy: number, x: number) {
            const intensity = Math.min(1, Math.sqrt(energy / 1900));
            const time = audio.currentTime;
            rollLevel.gain.setTargetAtTime(intensity * 0.48, time, 0.042);
            rollPan?.pan.setTargetAtTime((x / 500 - 1) * 0.63, time, 0.05);
            rollFilter.frequency.setTargetAtTime(
                350 + 2650 * intensity,
                time,
                0.05,
            );
            rolling.playbackRate.setTargetAtTime(
                0.63 + 0.62 * intensity,
                time,
                0.08,
            );
        },
        stop(allowTail = false) {
            if (stopped) return;
            stopped = true;
            rollLevel.gain.setTargetAtTime(0, audio.currentTime, 0.035);
            if (!allowTail)
                mix.gain.setTargetAtTime(0, audio.currentTime, 0.025);
            rolling.stop(audio.currentTime + 0.14);
            window.setTimeout(
                () => {
                    mix.disconnect();
                    dynamics.disconnect();
                },
                allowTail ? 950 : 170,
            );
        },
    };
}
