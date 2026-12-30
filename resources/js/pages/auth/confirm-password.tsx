import { LockKeyhole, ShieldCheck } from 'lucide-react';
import { store } from '@/actions/Laravel/Fortify/Http/Controllers/ConfirmablePasswordController';
import { Button, Input } from '@/components';
import { AccountPanel } from '@/components/account-panel';
import { FormError } from '@/components/form-error';
import { useValidatedForm } from '@/hooks/use-validated-form';

export default function ConfirmPassword() {
    const { form, formProps } = useValidatedForm<{ password: string }>(
        store(),
        { password: '' },
        { resetOnError: ['password'] },
    );
    const {
        register,
        formState: { errors, isSubmitting },
    } = form;

    return (
        <AccountPanel
            title="Xác nhận mật khẩu"
            icon={LockKeyhole}
            description="Nhập mật khẩu hiện tại để tiếp tục vào phần bảo mật."
        >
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
                    error={errors.password?.message}
                    {...register('password', {
                        required: 'Nhập mật khẩu hiện tại.',
                    })}
                />
                <Button
                    type="submit"
                    fullWidth
                    icon={ShieldCheck}
                    loading={isSubmitting}
                >
                    {isSubmitting ? 'Đang xác nhận…' : 'Xác nhận'}
                </Button>
            </form>
        </AccountPanel>
    );
}
