import scoreUrl from '../../../audio/chess/score.mp3?url';
import { effectsUrl, resultCues } from '@/components/game-result-audio';
import {
    defaultAudioPreferences,
    getAudioPreferences,
} from './audio-preferences';
import type { AudioPreferences } from './audio-preferences';

export type AudioScene = 'lobby' | 'waiting' | 'board' | 'result';

const scenes: Record<AudioScene, { gain: number; cutoff: number }> = {
    lobby: { gain: 0.83, cutoff: 6300 },
    waiting: { gain: 0.7, cutoff: 4400 },
    board: { gain: 1, cutoff: 16000 },
    result: { gain: 0.64, cutoff: 6500 },
};

// The effects sprite starts each recorded cue on a whole second.
const cues = {
    select: { offset: 0, length: 0.33, duck: 0 },
    move: { offset: 1, length: 0.57, duck: 0 },
    capture: { offset: 2, length: 0.54, duck: 0.12 },
    castle: { offset: 3, length: 0.55, duck: 0.1 },
    promote: { offset: 4, length: 0.55, duck: 0.22 },
    check: { offset: 5, length: 0.62, duck: 0.2 },
    ready: { offset: 6, length: 0.55, duck: 0.26 },
    win: { ...resultCues.win, duck: 0.48 },
    loss: { ...resultCues.loss, duck: 0.5 },
    draw: { ...resultCues.draw, duck: 0.35 },
    ui: { offset: 10, length: 0.49, duck: 0 },
} as const;

export type AudioCue = keyof typeof cues;

type Mix = {
    context: AudioContext;
    master: GainNode;
    music: GainNode;
    tone: BiquadFilterNode;
    duck: GainNode;
    effects: GainNode;
};

class ChessSoundscape {
    private preferences = defaultAudioPreferences;
    private scene: AudioScene = 'lobby';
    private mix?: Mix;
    private score?: AudioBufferSourceNode;
    private readonly buffers = new Map<string, Promise<AudioBuffer>>();
    private attached = false;
    private activated = false;
    private restTimer = 0;

    attach() {
        this.attached = true;
        this.preferences = getAudioPreferences();
        window.addEventListener('keydown', this.onGesture, true);
        window.addEventListener('pointerdown', this.onGesture, true);
        window.addEventListener('click', this.onGesture, true);
        document.addEventListener('visibilitychange', this.refresh);
        if (navigator.userActivation?.hasBeenActive) this.activated = true;
        this.refresh();

        return () => {
            this.attached = false;
            window.removeEventListener('keydown', this.onGesture, true);
            window.removeEventListener('pointerdown', this.onGesture, true);
            window.removeEventListener('click', this.onGesture, true);
            document.removeEventListener('visibilitychange', this.refresh);
            this.refresh();
        };
    }

    setScene(scene: AudioScene) {
        this.scene = scene;
        this.updateLevels();
    }

    setPreferences(preferences: AudioPreferences) {
        this.preferences = preferences;
        this.refresh();
    }

    async unlock() {
        if (!this.audible()) return;
        this.activated = true;
        try {
            const mix = (this.mix ??= this.createMix());
            if (!mix) return;
            if (mix.context.state !== 'running') await mix.context.resume();
            if (!this.audible()) return;

            this.updateLevels();
            if (this.preferences.effects > 0) {
                void this.load(effectsUrl, mix.context).catch(() => {});
            }
            if (this.preferences.music > 0 && !this.score) {
                const buffer = await this.load(scoreUrl, mix.context);
                if (
                    !this.audible() ||
                    this.preferences.music === 0 ||
                    this.score
                )
                    return;

                this.score = mix.context.createBufferSource();
                this.score.buffer = buffer;
                this.score.loop = true;
                this.score.connect(mix.tone);
                this.score.start();
            }
        } catch {
            // A browser that cannot start audio still allows the game to run.
        }
    }

    readonly play = (
        cue: AudioCue,
        options: { pan?: number; delay?: number } = {},
    ) => {
        const mix = this.mix;
        if (!mix || !this.audible() || this.preferences.effects === 0) return;

        void this.load(effectsUrl, mix.context)
            .then((buffer) => {
                if (
                    !this.audible() ||
                    this.preferences.effects === 0 ||
                    mix.context.state !== 'running'
                )
                    return;

                const { offset, length, duck } = cues[cue];
                const source = mix.context.createBufferSource();
                source.buffer = buffer;
                const position = mix.context.createStereoPanner();
                position.pan.value = options.pan ?? 0;
                source.connect(position).connect(mix.effects);
                source.onended = () => {
                    source.disconnect();
                    position.disconnect();
                };

                const at = mix.context.currentTime + (options.delay ?? 0);
                if (duck > 0) {
                    mix.duck.gain.cancelScheduledValues(at);
                    mix.duck.gain.setTargetAtTime(1 - duck, at, 0.025);
                    mix.duck.gain.setTargetAtTime(1, at + length, 0.3);
                }
                source.start(at, offset, length);
            })
            .catch(() => {});
    };

    private createMix(): Mix | undefined {
        if (!window.AudioContext) return;
        const context = new AudioContext();
        const master = context.createGain();
        const music = context.createGain();
        const tone = context.createBiquadFilter();
        const duck = context.createGain();
        const effects = context.createGain();
        const limiter = context.createDynamicsCompressor();
        tone.type = 'lowpass';
        tone.Q.value = 0.15;
        master.gain.value = 0;
        limiter.threshold.value = -6;
        limiter.ratio.value = 8;
        tone.connect(music).connect(duck).connect(master);
        effects.connect(master);
        master.connect(limiter).connect(context.destination);
        return { context, master, music, tone, duck, effects };
    }

    private load(url: string, context: AudioContext) {
        let buffer = this.buffers.get(url);
        if (!buffer) {
            buffer = fetch(url)
                .then((response) => {
                    if (!response.ok)
                        throw new Error('Chess audio asset could not load');
                    return response.arrayBuffer();
                })
                .then((data) => context.decodeAudioData(data))
                .catch((error: unknown) => {
                    this.buffers.delete(url);
                    throw error;
                });
            this.buffers.set(url, buffer);
        }
        return buffer;
    }

    private audible() {
        return this.attached && !document.hidden && !this.preferences.muted;
    }

    private updateLevels() {
        const mix = this.mix;
        if (!mix) return;

        const now = mix.context.currentTime;
        const scene = scenes[this.scene];
        mix.master.gain.setTargetAtTime(this.audible() ? 1 : 0, now, 0.065);
        mix.tone.frequency.setTargetAtTime(scene.cutoff, now, 0.35);
        mix.music.gain.setTargetAtTime(
            (scene.gain * this.preferences.music) / 100,
            now,
            0.28,
        );
        mix.effects.gain.setTargetAtTime(
            this.preferences.effects / 100,
            now,
            0.06,
        );
    }

    private readonly onGesture = () => {
        this.activated = true;
        if (this.mix?.context.state !== 'running') void this.unlock();
    };

    private readonly refresh = () => {
        window.clearTimeout(this.restTimer);
        this.updateLevels();
        if (
            this.audible() &&
            (this.preferences.music > 0 || this.preferences.effects > 0)
        ) {
            if (this.activated) void this.unlock();
        } else if (this.mix) {
            this.restTimer = window.setTimeout(() => {
                if (!this.attached) {
                    this.score?.stop();
                    this.score?.disconnect();
                    this.score = undefined;
                }
                void this.mix?.context.suspend().catch(() => {});
            }, 330);
        }
    };
}

export const chessSoundscape = new ChessSoundscape();
