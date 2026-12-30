import { createInertiaApp } from '@inertiajs/react';
import { Container } from '@/components/container';
import { RefreshAccountOnHistory } from '@/components/refresh-account-on-history';
import { ToastViewport } from '@/components/toast';

void createInertiaApp({
    title: (title) => (title ? `${title} · game việt` : 'game việt'),
    strictMode: true,
    progress: false,
    withApp(app, { page }) {
        return (
            <>
                <Container as="main" size="full" gutter={false} fill>
                    {app}
                </Container>
                <RefreshAccountOnHistory
                    initialAuth={page.props.auth}
                    initialBalance={page.props.vietcoinBalance}
                />
                <ToastViewport />
            </>
        );
    },
});
