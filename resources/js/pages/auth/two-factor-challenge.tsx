import { Link } from '@inertiajs/react';
import { ArrowLeft, KeyRound, ShieldCheck, Smartphone } from 'lucide-react';
import { useState } from 'react';
import { store } from '@/actions/Laravel/Fortify/Http/Controllers/TwoFactorAuthenticatedSessionController';
import { Button, Input } from '@/components';
import { AccountPanel } from '@/components/account-panel';
import { FormError } from '@/components/form-error';
import { useValidatedForm } from '@/hooks/use-validated-form';
import { login } from '@/routes';

type TwoFactorValues = {
    code: string;
    recovery_code: string;
};

export default function TwoFactorChallenge() {
    const [usingRecoveryCode, setUsingRecoveryCode] = useState(false);
    const { form, formProps } = useValidatedForm<TwoFactorValues>(
        store(),
        { code: '', recovery_code: '' },
        { resetOnError: ['code', 'recovery_code'] },
    );
    const {
        register,
        reset,
        formState: { errors, isSubmitting },
    } = form;

    return (
        <AccountPanel
            title="Xác thực hai bước"
            icon={ShieldCheck}
            description={
                usingRecoveryCode
                    ? 'Nhập một mã khôi phục đã lưu của tài khoản.'
                    : 'Nhập mã từ ứng dụng xác thực của bạn.'
            }
        >
            <form
                className="portal-form"
                {...formProps}
                aria-busy={isSubmitting}
            >
                <FormError message={errors.root?.server?.message} />
                {usingRecoveryCode ? (
                    <Input
                        key="recovery"
                        label="Mã khôi phục"
                        icon={KeyRound}
                        autoComplete="off"
                        aria-required="true"
                        error={
                            errors.recovery_code?.message ??
                            errors.code?.message
                        }
                        {...register('recovery_code', {
                            required: 'Nhập mã khôi phục.',
                            setValueAs: (value: string) => value.trim(),
                        })}
                    />
                ) : (
                    <Input
                        key="authenticator"
                        label="Mã xác thực"
                        icon={Smartphone}
                        inputMode="numeric"
                        autoComplete="one-time-code"
                        aria-required="true"
                        error={errors.code?.message}
                        {...register('code', {
                            required: 'Nhập mã xác thực.',
                            pattern: {
                                value: /^[0-9]{6}$/,
                                message: 'Mã xác thực gồm 6 chữ số.',
                            },
                            setValueAs: (value: string) => value.trim(),
                        })}
                    />
                )}
                <Button
                    type="submit"
                    fullWidth
                    icon={ShieldCheck}
                    loading={isSubmitting}
                >
                    {isSubmitting ? 'Đang xác thực…' : 'Xác nhận'}
                </Button>
                <Button
                    variant="outline"
                    fullWidth
                    icon={usingRecoveryCode ? Smartphone : KeyRound}
                    disabled={isSubmitting}
                    onClick={() => {
                        reset();
                        setUsingRecoveryCode(!usingRecoveryCode);
                    }}
                >
                    {usingRecoveryCode
                        ? 'Dùng mã xác thực'
                        : 'Dùng mã khôi phục'}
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
