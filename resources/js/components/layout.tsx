import clsx from 'clsx';
import type { ComponentPropsWithoutRef, CSSProperties } from 'react';
import type { Spacing } from './types';

type StackProps = ComponentPropsWithoutRef<'div'> & {
    as?: 'div' | 'section' | 'header' | 'nav';
    direction?: 'column' | 'row';
    gap?: Spacing;
    align?: 'start' | 'center' | 'end' | 'stretch';
    justify?: 'start' | 'center' | 'end' | 'between';
    wrap?: boolean;
};

export function Stack({
    as: Element = 'div',
    direction = 'column',
    gap = 'md',
    align = direction === 'row' ? 'center' : 'stretch',
    justify = 'start',
    wrap = direction === 'row',
    className,
    ...props
}: StackProps) {
    return (
        <Element
            {...props}
            className={clsx('ui-stack', className)}
            data-direction={direction}
            data-gap={gap}
            data-align={align}
            data-justify={justify}
            data-wrap={wrap ? '' : undefined}
        />
    );
}

type GridProps = ComponentPropsWithoutRef<'div'> & {
    columns?: 1 | 2 | 3 | 4;
    ratio?: 'equal' | 'wide-first';
    gap?: Spacing;
    breakpoint?: 'sm' | 'md' | 'lg';
};

export function Grid({
    columns = 2,
    ratio = 'equal',
    gap = 'md',
    breakpoint = 'md',
    className,
    style,
    ...props
}: GridProps) {
    return (
        <div
            {...props}
            className={clsx('ui-grid', className)}
            data-gap={gap}
            data-breakpoint={breakpoint}
            data-ratio={columns === 2 ? ratio : undefined}
            style={{ ...style, '--ui-columns': columns } as CSSProperties}
        />
    );
}
