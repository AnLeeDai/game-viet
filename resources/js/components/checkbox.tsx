import clsx from 'clsx';
import { Check } from 'lucide-react';
import type { ComponentPropsWithRef } from 'react';
import type { ControlLayoutProps } from './types';

type CheckboxProps = Omit<
    ComponentPropsWithRef<'input'>,
    'type' | 'children' | 'size'
> &
    ControlLayoutProps & {
        label: string;
    };

export function Checkbox({
    label,
    size = 'md',
    gap = 'sm',
    className,
    ...props
}: CheckboxProps) {
    return (
        <label className="ui-choice" data-size={size} data-gap={gap}>
            <input
                {...props}
                type="checkbox"
                className={clsx('ui-choice-control', className)}
            />
            <span className="ui-choice-indicator" aria-hidden="true">
                <Check strokeWidth={3} />
            </span>
            <span>{label}</span>
        </label>
    );
}
