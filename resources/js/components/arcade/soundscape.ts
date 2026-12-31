import type { AudioPreferences } from './audio-preferences';

type SoundCue = { offset: number; length: number };

type Mix = {
    context: AudioContext;
    effects: GainNode;
    buffer?: Promise<AudioBuffer>;
};

export class Soundscape<Cue extends string> {
    private mix?: Mix;
    private attached = false;
    private activated = false;
    private restTimer = 0;

    constructor(
        private readonly effectsUrl: string,
        private readonly cues: Record<Cue, SoundCue>,
        private preferences: AudioPreferences,
    ) {}

    attach() {
        this.attached = true;
        window.addEventListener('keydown', this.onGesture, true);
        window.addEventListener('pointerdown', this.onGesture, true);
        window.addEventListener('click', this.onGesture, true);
        window.addEventListener('pagehide', this.release);
        window.addEventListener('pageshow', this.refresh);
        document.addEventListener('visibilitychange', this.refresh);
        if (navigator.userActivation?.hasBeenActive) this.activated = true;
        this.refresh();

        return () => {
            this.attached = false;
            window.removeEventListener('keydown', this.onGesture, true);
            window.removeEventListener('pointerdown', this.onGesture, true);
            window.removeEventListener('click', this.onGesture, true);
            window.removeEventListener('pagehide', this.release);
            window.removeEventListener('pageshow', this.refresh);
            document.removeEventListener('visibilitychange', this.refresh);
            this.release();
        };
    }

    setPreferences(preferences: AudioPreferences) {
        this.preferences = preferences;
        this.refresh();
    }

    private async unlock() {
        if (!this.audible()) return;
        this.activated = true;
        try {
            const mix = (this.mix ??= this.createMix());
            if (!mix) return;
            if (mix.context.state !== 'running') await mix.context.resume();
            if (!this.audible() || this.mix !== mix) return;

            this.updateLevel();
            await this.loadEffects(mix);
        } catch {
            // A browser that cannot start audio still allows the game to run.
        }
    }

    readonly play = (
        cue: Cue,
        options: { pan?: number; delay?: number } = {},
    ) => {
        const mix = this.mix;
        if (!mix || !this.audible()) return;

        void this.loadEffects(mix)
            .then((buffer) => {
                if (
                    !this.audible() ||
                    this.mix !== mix ||
                    mix.context.state !== 'running'
                )
                    return;

                const { offset, length } = this.cues[cue];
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
                source.start(at, offset, length);
            })
            .catch(() => {});
    };

    private createMix(): Mix | undefined {
        if (!window.AudioContext) return;
        const context = new AudioContext();
        const effects = context.createGain();
        const limiter = context.createDynamicsCompressor();
        effects.gain.value = this.preferences.effects / 100;
        limiter.threshold.value = -6;
        limiter.ratio.value = 8;
        effects.connect(limiter).connect(context.destination);
        return { context, effects };
    }

    private loadEffects(mix: Mix) {
        mix.buffer ??= fetch(this.effectsUrl)
            .then((response) => {
                if (!response.ok)
                    throw new Error('Game audio asset could not load');
                return response.arrayBuffer();
            })
            .then((data) => mix.context.decodeAudioData(data))
            .catch((error: unknown) => {
                mix.buffer = undefined;
                throw error;
            });
        return mix.buffer;
    }

    private audible() {
        return (
            this.attached &&
            !document.hidden &&
            !this.preferences.muted &&
            this.preferences.effects > 0
        );
    }

    private updateLevel() {
        const mix = this.mix;
        if (!mix) return;

        mix.effects.gain.setTargetAtTime(
            this.audible() ? this.preferences.effects / 100 : 0,
            mix.context.currentTime,
            0.06,
        );
    }

    private readonly release = () => {
        window.clearTimeout(this.restTimer);
        if (this.mix) {
            this.mix.effects.disconnect();
            void this.mix.context.close().catch(() => {});
            this.mix = undefined;
        }
    };

    private readonly onGesture = () => {
        this.activated = true;
        if (this.mix?.context.state !== 'running') void this.unlock();
    };

    private readonly refresh = () => {
        window.clearTimeout(this.restTimer);
        this.updateLevel();
        if (this.audible()) {
            if (this.activated) void this.unlock();
        } else if (this.mix) {
            this.restTimer = window.setTimeout(() => {
                void this.mix?.context.suspend().catch(() => {});
            }, 330);
        }
    };
}
