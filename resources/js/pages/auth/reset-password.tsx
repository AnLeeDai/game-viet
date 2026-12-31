import { Link } from '@inertiajs/react';
import { KeyRound, LockKeyhole, RotateCcw } from 'lucide-react';
import { FormProvider } from 'react-hook-form';
import { Button, Input } from '@/components';
import { AccountPanel } from '@/components/account-panel';
import { FormError } from '@/components/form-error';
import { PasswordFields } from '@/components/password-fields';
import { useValidatedForm } from '@/hooks/use-validated-form';
import { emailRules } from '@/lib/validation';
import { request, update } from '@/routes/password';

type ResetPasswordProps = {
    email: string;
    token: string;
    passwordRules?: string;
};

type ResetPasswordValues = {
    email: string;
    token: string;
    password: string;
    password_confirmation: string;
};

export default function ResetPassword({
    email,
    token,
    passwordRules,
}: ResetPasswordProps) {
    const { form, formProps } = useValidatedForm<ResetPasswordValues>(
        update(),
        { email, token, password: '', password_confirmation: '' },
        { resetOnError: ['password', 'password_confirmation'] },
    );
    const {
        register,
        formState: { errors, isSubmitting },
    } = form;

    return (
        <AccountPanel title="Đặt lại mật khẩu" icon={LockKeyhole}>
            <FormProvider {...form}>
                <form
                    className="portal-form"
                    {...formProps}
                    aria-busy={isSubmitting}
                >
                    <FormError
                        message={
                            errors.root?.server?.message ??
                            errors.token?.message
                        }
                    />
                    <input type="hidden" value={token} {...register('token')} />
                    <Input
                        label="Email"
                        type="email"
                        autoComplete="email"
                        defaultValue={email}
                        aria-required="true"
                        error={errors.email?.message}
                        {...register('email', emailRules)}
                    />
                    <PasswordFields rules={passwordRules} />
                    <Button
                        type="submit"
                        fullWidth
                        icon={KeyRound}
                        loading={isSubmitting}
                    >
                        {isSubmitting ? 'Đang đặt lại…' : 'Đặt lại mật khẩu'}
                    </Button>
                </form>
            </FormProvider>
            <Link
                className="portal-text-link portal-inline-icon"
                href={request.url()}
            >
                <RotateCcw size={15} aria-hidden="true" />
                Yêu cầu liên kết mới
            </Link>
        </AccountPanel>
    );
}
