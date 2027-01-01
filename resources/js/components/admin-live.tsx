import { router } from '@inertiajs/react';
import { Radio, RefreshCw, WifiOff } from 'lucide-react';
import { useEffect, useState } from 'react';
import { Text } from '@/components';
import { events } from '@/routes/admin';

const liveProps = {
    admin: [
        'account',
        'players',
        'stats',
        'pagination',
        'transferBlocked',
        'audit',
        'vietcoinBalance',
    ],
    journal: ['entries', 'previous', 'next', 'page', 'vietcoinBalance'],
};

export function AdminLive({ view }: { view: keyof typeof liveProps }) {
    const [mode, setMode] = useState<'connecting' | 'live' | 'poll' | 'lost'>(
        'connecting',
    );
    useEffect(() => {
        let stream: EventSource | undefined;
        let scheduled = 0;
        let fallback = 0;
        let retry = 0;
        let attempts = 0;
        let pending = false;
        let dirty = false;
        let stopped = false;
        let navigating = 0;
        let cancel: (() => void) | undefined;
        const visible = () => !stopped && !document.hidden && navigator.onLine;

        function schedule() {
            if (!visible()) return;
            dirty = true;
            if (pending || scheduled || navigating) return;
            scheduled = window.setTimeout(() => {
                scheduled = 0;
                if (!visible() || navigating) return;
                pending = true;
                dirty = false;
                router.reload({
                    only: liveProps[view],
                    showProgress: false,
                    headers: { 'X-Admin-Refresh': '1' },
                    onCancelToken: (token) => {
                        cancel = () => token.cancel();
                    },
                    onSuccess: () => {
                        if (visible())
                            setMode(stream?.readyState === 1 ? 'live' : 'poll');
                    },
                    onNetworkError: () => {
                        if (!stopped) setMode('lost');
                        return false;
                    },
                    onHttpException: (response) => {
                        if (!stopped) {
                            if ([401, 403, 419].includes(response.status))
                                window.location.reload();
                            else setMode('lost');
                        }
                        return false;
                    },
                    onFinish: () => {
                        pending = false;
                        cancel = undefined;
                        if (dirty) schedule();
                    },
                });
            }, 180);
        }
        function disconnect() {
            stream?.close();
            stream = undefined;
            window.clearInterval(fallback);
            window.clearTimeout(retry);
            window.clearTimeout(scheduled);
            scheduled = 0;
            cancel?.();
        }
        function poll() {
            stream?.close();
            stream = undefined;
            window.clearInterval(fallback);
            window.clearTimeout(retry);
            if (!visible()) return;
            setMode('poll');
            schedule();
            fallback = window.setInterval(schedule, 3000);
            if (window.EventSource)
                retry = window.setTimeout(
                    connect,
                    attempts++ === 0 ? 4500 : 30000,
                );
        }
        function connect() {
            disconnect();
            if (!visible()) {
                if (!navigator.onLine) setMode('lost');
                return;
            }
            if (!window.EventSource) {
                poll();
                return;
            }
            setMode('connecting');
            const source = new EventSource(events.url());
            stream = source;
            retry = window.setTimeout(poll, 4500);
            source.onmessage = ({ data }) => {
                if (source !== stream) return;
                if (data === 'poll') {
                    poll();
                    return;
                }
                window.clearTimeout(retry);
                attempts = 0;
                setMode('live');
                schedule();
                // A half-open stream must not leave an apparently live dashboard.
                retry = window.setTimeout(poll, 29000);
            };
            source.onerror = () => {
                if (source !== stream) return;
                if (source.readyState === EventSource.CONNECTING) {
                    window.clearTimeout(retry);
                    retry = window.setTimeout(poll, 4500);
                } else poll();
            };
        }
        const before = router.on('start', ({ detail }) => {
            if (detail.visit.headers['X-Admin-Refresh']) return;
            navigating++;
            cancel?.();
        });
        const after = router.on('finish', ({ detail }) => {
            if (detail.visit.headers['X-Admin-Refresh']) return;
            navigating = Math.max(0, navigating - 1);
            if (dirty) schedule();
        });
        document.addEventListener('visibilitychange', connect);
        window.addEventListener('online', connect);
        window.addEventListener('offline', connect);
        const restored = (event: PageTransitionEvent) => {
            if (event.persisted) connect();
        };
        window.addEventListener('pageshow', restored);
        connect();
        return () => {
            stopped = true;
            before();
            after();
            document.removeEventListener('visibilitychange', connect);
            window.removeEventListener('online', connect);
            window.removeEventListener('offline', connect);
            window.removeEventListener('pageshow', restored);
            disconnect();
        };
    }, [view]);
    const Icon =
        mode === 'live' ? Radio : mode === 'lost' ? WifiOff : RefreshCw;
    return (
        <Text
            size="sm"
            tone={mode === 'live' ? 'highlight' : 'muted'}
            className="portal-inline-icon admin-live"
            data-mode={mode}
            role="status"
        >
            <Icon size={15} aria-hidden="true" />
            {
                {
                    live: 'Trực tiếp',
                    connecting: 'Đang kết nối',
                    poll: 'Tự cập nhật mỗi 3 giây',
                    lost: 'Mất kết nối · Đang thử lại',
                }[mode]
            }
        </Text>
    );
}
