import clsx from 'clsx';
import {
    Eye,
    EyeOff,
    Link2,
    LockKeyhole,
    Mail,
    Phone,
    Search,
} from 'lucide-react';
import type { LucideIcon } from 'lucide-react';
import type { ComponentPropsWithRef } from 'react';
import { useState } from 'react';
import { Button } from './button';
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
    const [visible, setVisible] = useState(false);
    const password = type === 'password';

    return (
        <Field {...{ id, label, description, error, describedBy, size, gap }}>
            {(control) => {
                const input = (
                    <input
                        {...props}
                        {...control}
                        type={password && visible ? 'text' : type}
                        aria-invalid={
                            control['aria-invalid'] ?? props['aria-invalid']
                        }
                        className={clsx(
                            'ui-control',
                            password && 'ui-password',
                            className,
                        )}
                    />
                );

                return Icon ? (
                    <div className="ui-input-with-icon">
                        <Icon className="ui-input-icon" aria-hidden="true" />
                        {input}
                        {password && (
                            <Button
                                className="ui-password-toggle"
                                type="button"
                                variant="ghost"
                                iconOnly
                                icon={visible ? EyeOff : Eye}
                                aria-label={`${visible ? 'Ẩn' : 'Hiện'} ${label.toLowerCase()}`}
                                aria-controls={control.id}
                                aria-pressed={visible}
                                disabled={props.disabled}
                                onMouseDown={(event) => event.preventDefault()}
                                onClick={() => setVisible(!visible)}
                            />
                        )}
                    </div>
                ) : (
                    input
                );
            }}
        </Field>
    );
}
