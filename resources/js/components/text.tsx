import clsx from 'clsx';
import type { HTMLAttributes } from 'react';
import type { Size } from './types';

type TextProps = HTMLAttributes<HTMLElement> & {
    as?: 'span' | 'p' | 'h1' | 'h2' | 'h3' | 'pre';
    size?: Size | 'xl' | 'display';
    tone?: 'default' | 'muted' | 'highlight';
    weight?: 'regular' | 'semibold' | 'bold';
    align?: 'start' | 'center' | 'end';
};

export function Text({
    as: Element = 'p',
    size = 'md',
    tone = 'default',
    weight = 'regular',
    align = 'start',
    className,
    ...props
}: TextProps) {
    return (
        <Element
            {...props}
            className={clsx('ui-text', className)}
            data-size={size}
            data-tone={tone}
            data-weight={weight}
            data-text-align={align}
        />
    );
}
