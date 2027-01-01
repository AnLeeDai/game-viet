import { KeyRound, ShieldCheck } from 'lucide-react';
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
    const minLength = Number(rules?.match(/minlength:\s*(\d+)/)?.[1] ?? 6);
    const hint = `Ít nhất ${minLength} ký tự.`;

    return (
        <>
            <Input
                label={label}
                icon={KeyRound}
                description={hint}
                type="password"
                autoComplete="new-password"
                passwordrules={rules}
                aria-required="true"
                error={errors.password?.message}
                {...register('password', {
                    required: 'Nhập mật khẩu.',
                    deps: 'password_confirmation',
                    validate: (value) =>
                        Array.from(value).length >= minLength || hint,
                })}
            />
            <Input
                label="Nhập lại mật khẩu"
                icon={ShieldCheck}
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
