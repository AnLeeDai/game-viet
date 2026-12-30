export type ChoiceOption = {
    value: string;
    label: string;
    disabled?: boolean;
};

export type Size = 'sm' | 'md' | 'lg';
export type PanelSize = Size | 'full';
export type Spacing = 'none' | 'xs' | Size | 'xl';

export type ControlLayoutProps = {
    size?: Size;
    gap?: Spacing;
};
