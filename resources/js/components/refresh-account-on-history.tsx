import { router } from '@inertiajs/react';
import { useEffect } from 'react';
import { account } from '@/routes/session';
import type { Auth } from '@/types';

export function RefreshAccountOnHistory({
    initialAuth,
    initialBalance,
}: {
    initialAuth: Auth;
    initialBalance: number | null;
}) {
    useEffect(() => {
        let queued = 0;
        let pending: AbortController | undefined;
        let displayedAuth = initialAuth;
        let displayedBalance = initialBalance;

        function cancelRefresh() {
            window.cancelAnimationFrame(queued);
            pending?.abort();
        }

        function refresh() {
            cancelRefresh();
            queued = window.requestAnimationFrame(() => {
                const controller = new AbortController();
                const restoredUrl = window.location.href;
                pending = controller;

                void fetch(account.url(), {
                    headers: {
                        Accept: 'application/json',
                        'X-Requested-With': 'XMLHttpRequest',
                    },
                    signal: controller.signal,
                })
                    .then(async (response) => {
                        if (!response.ok) return;
                        const { vietcoinBalance, ...auth } =
                            (await response.json()) as Auth & {
                                vietcoinBalance: number | null;
                            };
                        if (
                            !controller.signal.aborted &&
                            window.location.href === restoredUrl
                        ) {
                            if (displayedAuth.user?.id !== auth.user?.id) {
                                window.location.reload();
                            } else if (
                                displayedAuth.user?.name !== auth.user?.name ||
                                displayedBalance !== vietcoinBalance
                            ) {
                                router.replace({
                                    props: (current) => ({
                                        ...current,
                                        auth,
                                        vietcoinBalance,
                                    }),
                                    preserveScroll: true,
                                    preserveState: true,
                                });
                            }
                        }
                    })
                    .catch(() => {});
            });
        }

        function restoreDocument(event: PageTransitionEvent) {
            if (event.persisted) refresh();
        }

        function refreshVisible() {
            if (document.visibilityState === 'visible') refresh();
        }

        document.addEventListener('visibilitychange', refreshVisible);
        window.addEventListener('pageshow', restoreDocument);
        window.addEventListener('popstate', refresh);
        const stopOnVisit = router.on('start', cancelRefresh);
        const followPage = router.on('navigate', ({ detail }) => {
            displayedAuth = detail.page.props.auth;
            displayedBalance = detail.page.props.vietcoinBalance;
        });
        const navigation = performance.getEntriesByType('navigation')[0] as
            | PerformanceNavigationTiming
            | undefined;
        if (navigation?.type === 'back_forward') refresh();

        return () => {
            cancelRefresh();
            stopOnVisit();
            followPage();
            document.removeEventListener('visibilitychange', refreshVisible);
            window.removeEventListener('pageshow', restoreDocument);
            window.removeEventListener('popstate', refresh);
        };
    }, [initialAuth, initialBalance]);

    return null;
}
