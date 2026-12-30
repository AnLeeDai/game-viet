import { useEffect, useRef, useSyncExternalStore } from 'react';
import {
    defaultAudioPreferences,
    getAudioPreferences,
    setAudioPreferences,
    subscribeToAudioPreferences,
} from './audio-preferences';
import { chessSoundscape } from './soundscape';
import type { AudioCue, AudioScene } from './soundscape';

export function useChessSound(scene: AudioScene) {
    const active = useRef(false);
    const preferences = useSyncExternalStore(
        subscribeToAudioPreferences,
        getAudioPreferences,
        () => defaultAudioPreferences,
    );

    useEffect(() => {
        const detach = chessSoundscape.attach();
        active.current = true;
        return () => {
            active.current = false;
            detach();
        };
    }, []);

    useEffect(() => {
        chessSoundscape.setScene(scene);
    }, [scene]);

    useEffect(() => {
        chessSoundscape.setPreferences(preferences);
    }, [preferences]);

    function toggleMute() {
        setAudioPreferences({ muted: !getAudioPreferences().muted });
        chessSoundscape.setPreferences(getAudioPreferences());
    }

    function setVolume(channel: 'music' | 'effects', level: number) {
        setAudioPreferences({ [channel]: level });
    }

    function playSound(
        cue: AudioCue,
        options?: { pan?: number; delay?: number },
    ) {
        if (active.current) chessSoundscape.play(cue, options);
    }

    return {
        preferences,
        toggleMute,
        setVolume,
        playSound,
    };
}
