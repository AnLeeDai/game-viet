import { Link } from '@inertiajs/react';
import { ArrowLeft, KeyRound, ShieldCheck } from 'lucide-react';
import { FormProvider } from 'react-hook-form';
import { Button, Input } from '@/components';
import { AccountPanel, AccountStatus } from '@/components/account-panel';
import { FormError } from '@/components/form-error';
import { PasswordFields } from '@/components/password-fields';
import { useValidatedForm } from '@/hooks/use-validated-form';
import { edit as profile } from '@/routes/profile';
import { update } from '@/routes/user-password';

type SecurityValues = {
    current_password: string;
    password: string;
    password_confirmation: string;
};

const passwordFields = [
    'current_password',
    'password',
    'password_confirmation',
] as const;

export default function Security({
    passwordRules,
}: {
    passwordRules?: string;
}) {
    const { form, formProps } = useValidatedForm<SecurityValues>(
        update(),
        { current_password: '', password: '', password_confirmation: '' },
        {
            resetOnSuccess: passwordFields,
            resetOnError: passwordFields,
        },
    );
    const {
        register,
        formState: { errors, isSubmitting, isSubmitSuccessful },
    } = form;

    return (
        <AccountPanel title="Đổi mật khẩu" icon={ShieldCheck}>
            <FormProvider {...form}>
                <form
                    className="portal-form"
                    {...formProps}
                    aria-busy={isSubmitting}
                >
                    <FormError message={errors.root?.server?.message} />
                    <Input
                        label="Mật khẩu hiện tại"
                        type="password"
                        autoComplete="current-password"
                        aria-required="true"
                        error={errors.current_password?.message}
                        {...register('current_password', {
                            required: 'Nhập mật khẩu hiện tại.',
                        })}
                    />
                    <PasswordFields rules={passwordRules} />
                    <Button
                        type="submit"
                        fullWidth
                        icon={KeyRound}
                        loading={isSubmitting}
                    >
                        {isSubmitting ? 'Đang lưu…' : 'Đổi mật khẩu'}
                    </Button>
                    {isSubmitSuccessful && !isSubmitting && (
                        <AccountStatus>Đã đổi mật khẩu.</AccountStatus>
                    )}
                </form>
            </FormProvider>
            <Link
                className="portal-text-link portal-inline-icon"
                href={profile.url()}
            >
                <ArrowLeft size={15} aria-hidden="true" />
                Quay lại hồ sơ
            </Link>
        </AccountPanel>
    );
}
