import { Text } from './text';

export function ColorSwatch({
    label,
    tone,
}: {
    label: string;
    tone: 'primary' | 'accent' | 'surface';
}) {
    return (
        <figure className="ui-color-swatch" data-tone={tone}>
            <span aria-hidden="true" />
            <figcaption>
                <Text as="span" size="sm" weight="semibold">
                    {label}
                </Text>
            </figcaption>
        </figure>
    );
}
