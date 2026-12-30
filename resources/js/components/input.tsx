import clsx from 'clsx';
import { Link2, LockKeyhole, Mail, Phone, Search } from 'lucide-react';
import type { LucideIcon } from 'lucide-react';
import type { ComponentPropsWithRef } from 'react';
import { Field } from './field';
import type { FieldText } from './field';
import type { ControlLayoutProps } from './types';

type InputProps = Omit<ComponentPropsWithRef<'input'>, 'type' | 'size'> &
    FieldText &
    ControlLayoutProps & {
        icon?: LucideIcon;
        type?:
            | 'text'
            | 'email'
            | 'password'
            | 'search'
            | 'tel'
            | 'url'
            | 'number';
    };

const inputIcons: Partial<Record<NonNullable<InputProps['type']>, LucideIcon>> =
    {
        email: Mail,
        password: LockKeyhole,
        search: Search,
        tel: Phone,
        url: Link2,
    };

export function Input({
    className,
    id,
    label,
    description,
    error,
    size,
    gap,
    type = 'text',
    icon,
    'aria-describedby': describedBy,
    ...props
}: InputProps) {
    const Icon = icon ?? inputIcons[type];

    return (
        <Field {...{ id, label, description, error, describedBy, size, gap }}>
            {(control) => {
                const input = (
                    <input
                        {...props}
                        {...control}
                        type={type}
                        aria-invalid={
                            control['aria-invalid'] ?? props['aria-invalid']
                        }
                        className={clsx('ui-control', className)}
                    />
                );

                return Icon ? (
                    <div className="ui-input-with-icon">
                        <Icon className="ui-input-icon" aria-hidden="true" />
                        {input}
                    </div>
                ) : (
                    input
                );
            }}
        </Field>
    );
}
