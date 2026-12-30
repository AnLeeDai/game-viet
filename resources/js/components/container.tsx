import clsx from 'clsx';
import type { ComponentPropsWithoutRef } from 'react';
import type { PanelSize, Spacing } from './types';

type ContainerProps = ComponentPropsWithoutRef<'div'> & {
    as?: 'div' | 'main' | 'section';
    size?: PanelSize;
    gutter?: boolean;
    gap?: Spacing;
    padding?: Spacing;
    fill?: boolean;
    centered?: boolean;
    tone?: 'default' | 'brand';
};

export function Container({
    as: Element = 'div',
    size = 'lg',
    gutter = true,
    gap,
    padding = 'none',
    fill = false,
    centered = false,
    tone = 'default',
    className,
    ...props
}: ContainerProps) {
    return (
        <Element
            {...props}
            data-size={size}
            data-gutter={gutter ? undefined : 'none'}
            data-gap={gap}
            data-padding={padding}
            data-fill={fill ? '' : undefined}
            data-centered={centered ? '' : undefined}
            data-tone={tone}
            className={clsx('ui-container', className)}
        />
    );
}
