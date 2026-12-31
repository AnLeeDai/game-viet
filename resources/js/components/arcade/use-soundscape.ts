import { useEffect, useRef, useSyncExternalStore } from 'react';
import type { AudioPreferenceStore } from './audio-preferences';
import type { Soundscape } from './soundscape';

export function useSoundscape<Cue extends string>(
    soundscape: Soundscape<Cue>,
    store: AudioPreferenceStore,
) {
    const active = useRef(false);
    const preferences = useSyncExternalStore(
        store.subscribe,
        store.get,
        () => store.defaults,
    );

    useEffect(() => {
        soundscape.setPreferences(store.get());
        const detach = soundscape.attach();
        active.current = true;
        return () => {
            active.current = false;
            detach();
        };
    }, [soundscape, store]);

    useEffect(() => {
        soundscape.setPreferences(preferences);
    }, [preferences, soundscape]);

    function toggleMute() {
        store.set({ muted: !store.get().muted });
        soundscape.setPreferences(store.get());
    }

    function setVolume(level: number) {
        store.set({ effects: level });
    }

    function playSound(cue: Cue, options?: { pan?: number; delay?: number }) {
        if (active.current) soundscape.play(cue, options);
    }

    return {
        preferences,
        toggleMute,
        setVolume,
        playSound,
    };
}
