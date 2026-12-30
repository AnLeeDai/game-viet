import { Slot, Slottable } from '@radix-ui/react-slot';
import clsx from 'clsx';
import { LoaderCircle } from 'lucide-react';
import type { LucideIcon } from 'lucide-react';
import type { ComponentPropsWithRef } from 'react';
import type { ControlLayoutProps } from './types';

type ButtonProps = ComponentPropsWithRef<'button'> &
    ControlLayoutProps & {
        variant?:
            | 'primary'
            | 'secondary'
            | 'outline'
            | 'accent'
            | 'ghost'
            | 'danger';
        fullWidth?: boolean;
        iconOnly?: boolean;
        asChild?: boolean;
        icon?: LucideIcon;
        loading?: boolean;
    };

export function Button({
    className,
    variant = 'primary',
    size = 'md',
    gap = 'sm',
    type = 'button',
    fullWidth = false,
    iconOnly = false,
    asChild = false,
    icon,
    loading = false,
    disabled,
    children,
    ...props
}: ButtonProps) {
    const Element = asChild ? Slot : 'button';
    const Icon = loading ? LoaderCircle : icon;

    return (
        <Element
            {...props}
            type={asChild ? undefined : type}
            disabled={disabled || loading || undefined}
            aria-busy={loading || props['aria-busy']}
            data-variant={variant}
            data-size={size}
            data-gap={gap}
            data-full-width={fullWidth ? '' : undefined}
            data-icon-only={iconOnly ? '' : undefined}
            data-loading={loading ? '' : undefined}
            className={clsx('ui-button', className)}
        >
            {Icon && <Icon className="ui-button-icon" aria-hidden="true" />}
            {asChild ? <Slottable>{children}</Slottable> : children}
        </Element>
    );
}
