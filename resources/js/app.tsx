import { HttpNetworkError } from '@inertiajs/core';
import { createInertiaApp, http, router } from '@inertiajs/react';
import { Container } from '@/components/container';
import { AccountSync } from '@/components/account-sync';
import { toast, ToastViewport } from '@/components/toast';

const client = http.getClient();
http.setClient({
    async request(config) {
        const deadline = AbortSignal.timeout(30000);
        const signal = config.signal
            ? AbortSignal.any([config.signal, deadline])
            : deadline;
        try {
            return await client.request({ ...config, signal });
        } catch (error) {
            if (deadline.aborted && !config.signal?.aborted)
                throw new HttpNetworkError('Request timed out', config.url);
            throw error;
        }
    },
});

router.on('networkError', () => {
    toast('Kết nối bị gián đoạn. Hãy kiểm tra mạng rồi thử lại.', {
        variant: 'warning',
    });
    return false;
});
router.on('httpException', ({ detail }) => {
    if (detail.response.status < 500) return;
    toast('Máy chủ đang bận. Vui lòng thử lại sau ít giây.', {
        variant: 'warning',
    });
    return false;
});

void createInertiaApp({
    title: (title) => (title ? `${title} · game việt` : 'game việt'),
    strictMode: true,
    progress: {
        delay: 200,
        color: 'var(--palette-primary)',
        showSpinner: false,
    },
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
