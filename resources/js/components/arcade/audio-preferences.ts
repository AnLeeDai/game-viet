export type AudioPreferences = {
    muted: boolean;
    effects: number;
};

const defaultAudioPreferences: AudioPreferences = {
    muted: false,
    effects: 78,
};

export function createAudioPreferences(
    key: string,
    defaults = defaultAudioPreferences,
    previousKey?: string,
) {
    const listeners = new Set<() => void>();
    let current: AudioPreferences | undefined;

    function volume(value: unknown, fallback: number) {
        return typeof value === 'number' && Number.isFinite(value)
            ? Math.min(100, Math.max(0, Math.round(value)))
            : fallback;
    }

    function readPreferences(): AudioPreferences {
        try {
            const saved = localStorage.getItem(key);
            if (!saved) {
                return {
                    ...defaults,
                    muted: previousKey
                        ? localStorage.getItem(previousKey) === 'false'
                        : defaults.muted,
                };
            }

            const parsed = JSON.parse(
                saved,
            ) as Partial<AudioPreferences> | null;
            return {
                muted: parsed?.muted === true,
                effects: volume(parsed?.effects, defaults.effects),
            };
        } catch {
            return current ?? defaults;
        }
    }

    function notify() {
        listeners.forEach((listener) => listener());
    }

    function handleStorage(event: StorageEvent) {
        if (event.key !== key && event.key !== null) return;
        current = readPreferences();
        notify();
    }

    function subscribeToAudioPreferences(listener: () => void) {
        if (!listeners.size) {
            current = readPreferences();
            window.addEventListener('storage', handleStorage);
        }
        listeners.add(listener);

        return () => {
            listeners.delete(listener);
            if (!listeners.size)
                window.removeEventListener('storage', handleStorage);
        };
    }

    function getAudioPreferences() {
        current ??= readPreferences();
        return current;
    }

    function setAudioPreferences(update: Partial<AudioPreferences>) {
        current = { ...getAudioPreferences(), ...update };
        try {
            localStorage.setItem(key, JSON.stringify(current));
        } catch {
            // Keep the preferences for the current page.
        }
        notify();
    }

    return {
        defaults,
        subscribe: subscribeToAudioPreferences,
        get: getAudioPreferences,
        set: setAudioPreferences,
    };
}

export type AudioPreferenceStore = ReturnType<typeof createAudioPreferences>;
