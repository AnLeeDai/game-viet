import type { ReactNode } from 'react';
import { Text } from './text';

type GameBannerProps = {
    title: ReactNode;
    description?: string;
    fill?: boolean;
    layout?: 'cover' | 'split';
    className?: string;
    children?: ReactNode;
};

export function GameBanner({
    title,
    description,
    fill = false,
    layout = 'cover',
    className,
    children,
}: GameBannerProps) {
    return (
        <header
            className={
                className ? `ui-game-banner ${className}` : 'ui-game-banner'
            }
            data-fill={fill ? '' : undefined}
            data-layout={layout}
        >
            <picture className="ui-game-banner-art" aria-hidden="true">
                <source
                    media="(max-width: 640px)"
                    srcSet="/images/ha-long-blue-hour-mobile.jpg"
                />
                <img
                    src="/images/ha-long-blue-hour.jpg"
                    alt=""
                    width={1774}
                    height={887}
                    fetchPriority="high"
                />
            </picture>
            <div className="ui-game-banner-copy">
                <Text as="h1" size={fill ? 'display' : 'xl'} weight="bold">
                    {title}
                </Text>
                {description && <Text tone="muted">{description}</Text>}
                {children}
            </div>
        </header>
    );
}
