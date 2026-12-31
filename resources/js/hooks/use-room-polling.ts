import { useEffect, useEffectEvent } from 'react';

// Only sync requests can be repeated. Never replay a move or a wager.
export function useRoomPolling(
    endpoint: string | undefined,
    interval: number,
    sync: (endpoint: string, signal: AbortSignal) => Promise<void>,
    onLost: () => void,
) {
    const read = useEffectEvent(sync);
    const lost = useEffectEvent(onLost);

    useEffect(() => {
        if (!endpoint) return;
        const url = endpoint;
        let timer = 0;
        let pending: AbortController | undefined;
        let failures = 0;
        let stopped = false;

        async function poll() {
            if (stopped || pending || !navigator.onLine) return;
            const controller = new AbortController();
            pending = controller;
            const started = performance.now();
            const timeout = window.setTimeout(() => controller.abort(), 8000);
            try {
                await read(url, controller.signal);
                failures = 0;
            } catch {
                if (stopped || !navigator.onLine) return;
                failures++;
                if (failures >= 2 || controller.signal.aborted) lost();
            } finally {
                window.clearTimeout(timeout);
                pending = undefined;
                if (!stopped && navigator.onLine) {
                    const retry =
                        Math.min(8000, 1000 * 2 ** (failures - 1)) +
                        Math.random() * 300;
                    // Count the network trip towards the interval. Leave a
                    // gap on slow networks and never overlap two room reads.
                    const delay = Math.max(
                        400,
                        interval - (performance.now() - started),
                    );
                    timer = window.setTimeout(
                        poll,
                        document.hidden ? 15000 : failures ? retry : delay,
                    );
                }
            }
        }

        function reconnect() {
            if (document.hidden || !navigator.onLine) return;
            window.clearTimeout(timer);
            void poll();
        }

        function offline() {
            window.clearTimeout(timer);
            pending?.abort();
            lost();
        }

        window.addEventListener('online', reconnect);
        window.addEventListener('offline', offline);
        document.addEventListener('visibilitychange', reconnect);
        if (navigator.onLine) timer = window.setTimeout(poll, interval);
        else offline();
        return () => {
            stopped = true;
            window.clearTimeout(timer);
            pending?.abort();
            window.removeEventListener('online', reconnect);
            window.removeEventListener('offline', offline);
            document.removeEventListener('visibilitychange', reconnect);
        };
    }, [endpoint, interval]);
}
