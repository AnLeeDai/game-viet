import { createInertiaApp } from '@inertiajs/react';
import { Container } from '@/components/container';
import { AccountSync } from '@/components/account-sync';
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
                <AccountSync
                    initialAuth={page.props.auth}
                    initialBalance={page.props.vietcoinBalance}
                />
                <ToastViewport />
            </>
        );
    },
});
