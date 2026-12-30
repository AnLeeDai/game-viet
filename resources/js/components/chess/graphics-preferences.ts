import { useSyncExternalStore } from 'react';

export const graphicsOptions = {
    view: [
        { value: '2d', label: '2D · Từ trên xuống' },
        { value: '3d', label: '3D · Phối cảnh' },
    ],
    backdrop: [
        { value: 'lantern', label: 'Thư phòng đèn lồng' },
        { value: 'moon', label: 'Vọng lâu dưới trăng' },
        { value: 'plain', label: 'Than chì' },
    ],
    board: [
        { value: 'walnut', label: 'Gỗ óc chó' },
        { value: 'marble', label: 'Cẩm thạch' },
        { value: 'slate', label: 'Phiến đá đêm' },
    ],
    pieces: [
        { value: 'classic', label: 'Ngà và mun' },
        { value: 'alloy', label: 'Bạc và đồng' },
        { value: 'jade', label: 'Ngọc lam và hổ phách' },
    ],
    camera: [
        { value: 'table', label: 'Thấp' },
        { value: 'classic', label: 'Tiêu chuẩn' },
        { value: 'tactical', label: 'Toàn cảnh' },
    ],
    detail: [
        { value: 'balanced', label: 'Cân bằng' },
        { value: 'high', label: 'Cao · Bóng đổ động' },
    ],
} as const;

export type GraphicsPreferences = {
    [
        Key in keyof typeof graphicsOptions
    ]: (typeof graphicsOptions)[Key][number]['value'];
};

const defaults: GraphicsPreferences = {
    view: '2d',
    backdrop: 'lantern',
    board: 'walnut',
    pieces: 'classic',
    camera: 'classic',
    detail: 'balanced',
};

export type GraphicsGame = 'chess' | 'xiangqi' | 'pool';

function parseValue<Key extends keyof GraphicsPreferences>(
    setting: Key,
    value: unknown,
): GraphicsPreferences[Key] {
    return graphicsOptions[setting].some((entry) => entry.value === value)
        ? (value as GraphicsPreferences[Key])
        : defaults[setting];
}

function graphicsStore(game: GraphicsGame) {
    const key = `gameviet.${game}.graphics`;
    const listeners = new Set<() => void>();
    let current: GraphicsPreferences | undefined;

    function read(): GraphicsPreferences {
        try {
            const saved = JSON.parse(
                localStorage.getItem(key) ?? '{}',
            ) as Partial<GraphicsPreferences> | null;
            return {
                view: parseValue('view', saved?.view),
                backdrop: parseValue('backdrop', saved?.backdrop),
                board: parseValue('board', saved?.board),
                pieces: parseValue('pieces', saved?.pieces),
                camera: parseValue('camera', saved?.camera),
                detail: parseValue('detail', saved?.detail),
            };
        } catch {
            return current ?? defaults;
        }
    }

    function notify() {
        listeners.forEach((listener) => listener());
    }

    function onStorage(event: StorageEvent) {
        if (event.key === key || event.key === null) {
            current = read();
            notify();
        }
    }

    function subscribe(listener: () => void) {
        if (!listeners.size) {
            current = read();
            window.addEventListener('storage', onStorage);
        }
        listeners.add(listener);
        return () => {
            listeners.delete(listener);
            if (!listeners.size)
                window.removeEventListener('storage', onStorage);
        };
    }

    function snapshot() {
        current ??= read();
        return current;
    }

    function set(setting: keyof GraphicsPreferences, value: string) {
        current = { ...snapshot(), [setting]: parseValue(setting, value) };
        try {
            localStorage.setItem(key, JSON.stringify(current));
        } catch {
            // Keep the current view in memory when storage is restricted.
        }
        notify();
    }

    return { subscribe, snapshot, set };
}

const stores = {
    chess: graphicsStore('chess'),
    xiangqi: graphicsStore('xiangqi'),
    pool: graphicsStore('pool'),
};

export function setGraphicsPreference(
    game: GraphicsGame,
    setting: keyof GraphicsPreferences,
    value: string,
) {
    stores[game].set(setting, value);
}

export function useGameGraphics(game: GraphicsGame) {
    const { subscribe, snapshot } = stores[game];
    return useSyncExternalStore(subscribe, snapshot, () => defaults);
}
