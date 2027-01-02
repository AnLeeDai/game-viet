import { router } from '@inertiajs/react';
import { useEffect } from 'react';
import coinSoundUrl from '../../audio/vietcoin/balance.wav?url';
import { toast } from '@/components/toast';
import { coinAmount } from '@/components/vietcoin';
import { balanceEvent } from '@/components/vietcoin/live-balance';
import { account } from '@/routes/session';
import type { Auth } from '@/types';

export function AccountSync({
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
        let lastBalance = initialBalance;
        let confirmedAccount = initialAuth.user?.id;
        let sound: HTMLAudioElement | undefined;
        let visits = 0;
        let lastGameUpdate = 0;

        function observe(auth: Auth, balance: number | null) {
            const id = auth.user?.id;
            if (
                id !== undefined &&
                id === confirmedAccount &&
                lastBalance !== null &&
                balance !== null &&
                lastBalance !== balance
            ) {
                const delta = balance - lastBalance;
                toast(
                    `${delta > 0 ? '+' : '−'}${coinAmount(Math.abs(delta))}`,
                    {
                        compact: Boolean(
                            document.querySelector('[data-board-page]'),
                        ),
                        variant: delta > 0 ? 'success' : 'info',
                        description: `Số dư khả dụng: ${coinAmount(balance)}`,
                    },
                );
                if (!document.hidden) {
                    sound ??= new Audio(coinSoundUrl);
                    sound.volume = 0.55;
                    sound.currentTime = 0;
                    void sound.play().catch(() => {});
                }
            }
            confirmedAccount = id;
            lastBalance = balance;
        }

        function fromGame(event: Event) {
            lastGameUpdate = Date.now();
            cancelRefresh();
            const { detail: balance } = event as CustomEvent<number | null>;
            observe(displayedAuth, balance);
            displayedBalance = balance;
        }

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
                const timeout = window.setTimeout(
                    () => controller.abort(),
                    8000,
                );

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
                            } else {
                                observe(auth, vietcoinBalance);
                                if (
                                    displayedAuth.user?.name !==
                                        auth.user?.name ||
                                    displayedBalance !== vietcoinBalance
                                ) {
                                    displayedAuth = auth;
                                    displayedBalance = vietcoinBalance;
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
                        }
                    })
                    .catch(() => {})
                    .finally(() => {
                        window.clearTimeout(timeout);
                        if (pending === controller) pending = undefined;
                    });
            });
        }

        function restoreDocument(event: PageTransitionEvent) {
            if (!event.persisted) return;
            if (restoreMatch()) return;
            refresh();
        }

        function restoreMatch() {
            if (
                !/^\/game-online\/(co-vua|co-tuong|bi-a|lieng|phom|poker)(?:\/phong\/[A-Z0-9]{8})?\/?$/.test(
                    window.location.pathname,
                )
            ) {
                return false;
            }
            window.location.reload();
            return true;
        }

        function refreshVisible() {
            if (!document.hidden && navigator.onLine && !visits) refresh();
        }

        document.addEventListener('visibilitychange', refreshVisible);
        window.addEventListener('online', refreshVisible);
        window.addEventListener('pageshow', restoreDocument);
        window.addEventListener('popstate', refresh);
        window.addEventListener(balanceEvent, fromGame);
        const interval = window.setInterval(() => {
            if (
                displayedAuth.user &&
                !pending &&
                Date.now() - lastGameUpdate >= 5000
            )
                refreshVisible();
        }, 8000);
        const stopOnVisit = router.on('start', () => {
            visits++;
            cancelRefresh();
        });
        const finishVisit = router.on('finish', () => {
            visits = Math.max(0, visits - 1);
        });
        function followProps(props: {
            auth: Auth;
            vietcoinBalance: number | null;
        }) {
            cancelRefresh();
            displayedAuth = props.auth;
            displayedBalance = props.vietcoinBalance;
        }
        const followPage = router.on('navigate', ({ detail }) => {
            followProps(detail.page.props);
            if (detail.type === 'history' && restoreMatch()) return;
            if (detail.type === 'history' || detail.cached) refresh();
            else observe(displayedAuth, displayedBalance);
        });
        const followSuccess = router.on('success', ({ detail }) => {
            followProps(detail.page.props);
            observe(displayedAuth, displayedBalance);
        });
        const navigation = performance.getEntriesByType('navigation')[0] as
            | PerformanceNavigationTiming
            | undefined;
        if (navigation?.type === 'back_forward') refresh();

        return () => {
            cancelRefresh();
            stopOnVisit();
            finishVisit();
            followPage();
            followSuccess();
            window.clearInterval(interval);
            window.removeEventListener(balanceEvent, fromGame);
            sound?.pause();
            document.removeEventListener('visibilitychange', refreshVisible);
            window.removeEventListener('online', refreshVisible);
            window.removeEventListener('pageshow', restoreDocument);
            window.removeEventListener('popstate', refresh);
        };
    }, [initialAuth, initialBalance]);

    return null;
}
