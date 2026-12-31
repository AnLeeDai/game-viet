import { Link, Form, usePage } from '@inertiajs/react';
import { Mail, MailCheck, Send } from 'lucide-react';
import { Button } from '@/components';
import { AccountPanel, AccountStatus } from '@/components/account-panel';
import { edit as editProfile } from '@/routes/profile';

export default function VerifyEmail({
    status,
    sendUrl,
}: {
    status?: string | null;
    sendUrl: string;
}) {
    const { user } = usePage().props.auth;

    return (
        <AccountPanel title="Xác nhận email" icon={MailCheck}>
            <p className="portal-muted">
                Mở liên kết xác nhận được gửi đến <strong>{user?.email}</strong>{' '}
                để hoàn tất tài khoản.
            </p>
            {status === 'verification-link-sent' && (
                <AccountStatus>Đã gửi lại email xác nhận.</AccountStatus>
            )}
            <Form action={sendUrl} method="post" disableWhileProcessing>
                {({ processing }) => (
                    <Button
                        type="submit"
                        fullWidth
                        icon={Send}
                        loading={processing}
                    >
                        {processing ? 'Đang gửi…' : 'Gửi lại email xác nhận'}
                    </Button>
                )}
            </Form>
            <Link
                className="portal-text-link portal-inline-icon"
                href={editProfile.url()}
            >
                <Mail size={15} aria-hidden="true" />
                Đổi địa chỉ email
            </Link>
        </AccountPanel>
    );
}
