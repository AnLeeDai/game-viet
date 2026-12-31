import { Link } from '@inertiajs/react';
import { ArrowLeft, KeyRound, Send } from 'lucide-react';
import { Button, Input } from '@/components';
import { AccountPanel, AccountStatus } from '@/components/account-panel';
import { FormError } from '@/components/form-error';
import { useValidatedForm } from '@/hooks/use-validated-form';
import { emailRules } from '@/lib/validation';
import { login } from '@/routes';
import { email } from '@/routes/password';

export default function ForgotPassword({ status }: { status?: string | null }) {
    const { form, formProps } = useValidatedForm<{ email: string }>(email(), {
        email: '',
    });
    const {
        register,
        formState: { errors, isSubmitting },
    } = form;

    return (
        <AccountPanel
            title="Quên mật khẩu"
            icon={KeyRound}
            description="Nhập email đăng ký để nhận liên kết đặt lại mật khẩu."
        >
            {status && (
                <AccountStatus>
                    Liên kết đặt lại mật khẩu đã được gửi. Hãy kiểm tra hộp thư
                    của bạn.
                </AccountStatus>
            )}
            <form
                className="portal-form"
                {...formProps}
                aria-busy={isSubmitting}
            >
                <FormError message={errors.root?.server?.message} />
                <Input
                    label="Email"
                    type="email"
                    autoComplete="email"
                    aria-required="true"
                    error={errors.email?.message}
                    {...register('email', emailRules)}
                />
                <Button
                    type="submit"
                    fullWidth
                    icon={Send}
                    loading={isSubmitting}
                >
                    {isSubmitting ? 'Đang gửi…' : 'Gửi liên kết đặt lại'}
                </Button>
            </form>
            <Link
                className="portal-text-link portal-inline-icon"
                href={login.url()}
            >
                <ArrowLeft size={15} aria-hidden="true" />
                Quay lại đăng nhập
            </Link>
        </AccountPanel>
    );
}
