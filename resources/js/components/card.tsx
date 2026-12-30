import clsx from 'clsx';
import type { ComponentPropsWithRef, ReactNode } from 'react';
import { useId } from 'react';
import type { PanelSize, Spacing } from './types';

type CardProps = Omit<ComponentPropsWithRef<'section'>, 'title'> & {
    title?: string;
    description?: string;
    footer?: ReactNode;
    size?: PanelSize;
    gap?: Spacing;
    padding?: Spacing;
    tone?: 'surface' | 'subtle' | 'primary' | 'accent' | 'brand';
};

export function Card({
    title,
    description,
    footer,
    size = 'full',
    gap = 'md',
    padding = 'lg',
    tone = 'surface',
    children,
    className,
    'aria-labelledby': labelledBy,
    ...props
}: CardProps) {
    const titleId = useId();

    return (
        <section
            {...props}
            aria-labelledby={labelledBy ?? (title ? titleId : undefined)}
            className={clsx('ui-card', className)}
            data-size={size}
            data-gap={gap}
            data-padding={padding}
            data-tone={tone}
        >
            {(title || description) && (
                <header className="ui-card-header">
                    {title && <h2 id={titleId}>{title}</h2>}
                    {description && (
                        <p className="ui-description">{description}</p>
                    )}
                </header>
            )}
            {children}
            {footer != null && (
                <footer className="ui-card-footer">{footer}</footer>
            )}
        </section>
    );
}
