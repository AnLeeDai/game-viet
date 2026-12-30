import clsx from 'clsx';
import type { ComponentPropsWithRef } from 'react';
import type { ControlLayoutProps } from './types';

type FieldGroupProps = ComponentPropsWithRef<'fieldset'> &
    ControlLayoutProps & {
        label: string;
    };

export function FieldGroup({
    label,
    size = 'md',
    gap = 'xs',
    className,
    children,
    ...props
}: FieldGroupProps) {
    return (
        <fieldset
            {...props}
            className={clsx('ui-field-group', className)}
            data-size={size}
            data-gap={gap}
        >
            <legend className="ui-label">{label}</legend>
            {children}
        </fieldset>
    );
}
