import type { ComponentPropsWithRef } from 'react';
import { FieldGroup } from './field-group';
import type { ChoiceOption, ControlLayoutProps } from './types';

type RadioGroupProps = Omit<
    ComponentPropsWithRef<'fieldset'>,
    'children' | 'onChange'
> &
    ControlLayoutProps & {
        label: string;
        name: string;
        options: readonly ChoiceOption[];
        value?: string;
        defaultValue?: string;
        required?: boolean;
        onValueChange?: (value: string) => void;
    };

export function RadioGroup({
    label,
    name,
    options,
    value,
    defaultValue,
    required,
    onValueChange,
    size = 'md',
    gap,
    ...props
}: RadioGroupProps) {
    return (
        <FieldGroup {...props} label={label} size={size} gap={gap}>
            {options.map((option) => (
                <label
                    className="ui-choice"
                    key={option.value}
                    data-size={size}
                    data-gap="sm"
                >
                    <input
                        className="ui-choice-control"
                        type="radio"
                        name={name}
                        value={option.value}
                        disabled={option.disabled}
                        required={required}
                        checked={
                            value === undefined
                                ? undefined
                                : value === option.value
                        }
                        defaultChecked={
                            value === undefined
                                ? defaultValue === option.value
                                : undefined
                        }
                        onChange={() => onValueChange?.(option.value)}
                    />
                    <span className="ui-choice-indicator" aria-hidden="true" />
                    <span>{option.label}</span>
                </label>
            ))}
        </FieldGroup>
    );
}
