export type AudioPreferences = {
    muted: boolean;
    music: number;
    effects: number;
};

export const defaultAudioPreferences: AudioPreferences = {
    muted: false,
    music: 38,
    effects: 78,
};

const key = 'gameviet.chess.audio';
const previousKey = 'gameviet.chess.sound';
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
                ...defaultAudioPreferences,
                muted: localStorage.getItem(previousKey) === 'false',
            };
        }

        const parsed = JSON.parse(saved) as Partial<AudioPreferences> | null;
        return {
            muted: parsed?.muted === true,
            music: volume(parsed?.music, defaultAudioPreferences.music),
            effects: volume(parsed?.effects, defaultAudioPreferences.effects),
        };
    } catch {
        return current ?? defaultAudioPreferences;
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

export function subscribeToAudioPreferences(listener: () => void) {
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

export function getAudioPreferences() {
    current ??= readPreferences();
    return current;
}

export function setAudioPreferences(update: Partial<AudioPreferences>) {
    current = { ...getAudioPreferences(), ...update };
    try {
        localStorage.setItem(key, JSON.stringify(current));
    } catch {
        // Keep the preferences for the current page.
    }
    notify();
}
