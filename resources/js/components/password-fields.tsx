import { useFormContext } from 'react-hook-form';
import { Input } from './input';

type PasswordValues = {
    password: string;
    password_confirmation: string;
};

export function PasswordFields({
    label = 'Mật khẩu mới',
    rules,
}: {
    label?: string;
    rules?: string;
}) {
    const {
        register,
        formState: { errors },
    } = useFormContext<PasswordValues>();
    const minLength = Number(rules?.match(/minlength:\s*(\d+)/)?.[1]);

    return (
        <>
            <Input
                label={label}
                type="password"
                autoComplete="new-password"
                passwordrules={rules}
                aria-required="true"
                error={errors.password?.message}
                {...register('password', {
                    required: 'Nhập mật khẩu.',
                    deps: 'password_confirmation',
                    minLength:
                        minLength > 0
                            ? {
                                  value: minLength,
                                  message: `Mật khẩu cần ít nhất ${minLength} ký tự.`,
                              }
                            : undefined,
                })}
            />
            <Input
                label="Nhập lại mật khẩu"
                type="password"
                autoComplete="new-password"
                aria-required="true"
                error={errors.password_confirmation?.message}
                {...register('password_confirmation', {
                    required: 'Nhập lại mật khẩu.',
                    validate: (value, fields) =>
                        value === fields.password ||
                        'Mật khẩu nhập lại không khớp.',
                })}
            />
        </>
    );
}
