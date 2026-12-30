import * as SelectPrimitive from '@radix-ui/react-select';
import clsx from 'clsx';
import { Check, ChevronDown, ChevronUp } from 'lucide-react';
import type { ComponentPropsWithRef } from 'react';
import { useId, useImperativeHandle, useRef, useState } from 'react';
import { Field } from './field';
import type { FieldText } from './field';
import type { ChoiceOption, ControlLayoutProps } from './types';

type SelectProps = Omit<
    ComponentPropsWithRef<'button'>,
    'children' | 'type' | 'value' | 'defaultValue' | 'onChange'
> &
    FieldText &
    ControlLayoutProps & {
        options: readonly ChoiceOption[];
        placeholder?: string;
        value?: string;
        defaultValue?: string;
        required?: boolean;
        autoComplete?: string;
        onValueChange?: (value: string) => void;
    };

export function Select({
    className,
    id,
    label,
    description,
    error,
    size = 'md',
    gap,
    options,
    placeholder,
    name,
    form,
    required,
    disabled,
    ref,
    autoComplete,
    value,
    defaultValue,
    onValueChange,
    'aria-describedby': describedBy,
    ...props
}: SelectProps) {
    const emptyItemValue = `empty-option-${useId()}`;
    const emptyOption = options.find((option) => option.value === '');
    const [localValue, setLocalValue] = useState(
        defaultValue ??
            (placeholder
                ? ''
                : (options.find((option) => !option.disabled)?.value ?? '')),
    );
    const [invalid, setInvalid] = useState(false);
    const trigger = useRef<HTMLButtonElement>(null);
    useImperativeHandle<HTMLButtonElement | null, HTMLButtonElement | null>(
        ref,
        () => trigger.current,
        [],
    );
    const selected = value ?? localValue;

    return (
        <Field
            {...{ id, label, description, describedBy, size, gap }}
            error={
                error ||
                (invalid && !selected ? 'Hãy chọn một mục.' : undefined)
            }
            onInvalid={(event) => {
                event.preventDefault();
                setInvalid(true);
                trigger.current?.focus();
            }}
        >
            {(control) => (
                <SelectPrimitive.Root
                    value={selected}
                    name={name}
                    form={form}
                    required={required}
                    disabled={disabled}
                    autoComplete={autoComplete}
                    onValueChange={(next) => {
                        const selection = next === emptyItemValue ? '' : next;
                        setLocalValue(selection);
                        setInvalid(false);
                        onValueChange?.(selection);
                    }}
                >
                    <SelectPrimitive.Trigger
                        {...props}
                        {...control}
                        ref={trigger}
                        form={form}
                        aria-invalid={
                            control['aria-invalid'] ?? props['aria-invalid']
                        }
                        className={clsx(
                            'ui-control ui-select-trigger',
                            className,
                        )}
                    >
                        <SelectPrimitive.Value
                            placeholder={
                                placeholder ??
                                emptyOption?.label ??
                                'Chọn một mục'
                            }
                        >
                            {selected
                                ? options.find(
                                      (option) => option.value === selected,
                                  )?.label
                                : undefined}
                        </SelectPrimitive.Value>
                        <SelectPrimitive.Icon asChild>
                            <ChevronDown size={18} aria-hidden="true" />
                        </SelectPrimitive.Icon>
                    </SelectPrimitive.Trigger>
                    <SelectPrimitive.Portal>
                        <SelectPrimitive.Content
                            data-size={size}
                            position="popper"
                            align="start"
                            sideOffset={6}
                            className="ui-select-menu"
                        >
                            <SelectPrimitive.ScrollUpButton className="ui-select-scroll">
                                <ChevronUp size={16} aria-hidden="true" />
                            </SelectPrimitive.ScrollUpButton>
                            <SelectPrimitive.Viewport className="ui-select-options">
                                {options.map((option) => (
                                    <SelectPrimitive.Item
                                        className="ui-select-option"
                                        key={option.value}
                                        value={option.value || emptyItemValue}
                                        disabled={
                                            option.disabled ||
                                            (option.value === '' && required)
                                        }
                                    >
                                        <SelectPrimitive.ItemText>
                                            {option.label}
                                        </SelectPrimitive.ItemText>
                                        <SelectPrimitive.ItemIndicator asChild>
                                            <Check
                                                size={16}
                                                aria-hidden="true"
                                            />
                                        </SelectPrimitive.ItemIndicator>
                                    </SelectPrimitive.Item>
                                ))}
                            </SelectPrimitive.Viewport>
                            <SelectPrimitive.ScrollDownButton className="ui-select-scroll">
                                <ChevronDown size={16} aria-hidden="true" />
                            </SelectPrimitive.ScrollDownButton>
                        </SelectPrimitive.Content>
                    </SelectPrimitive.Portal>
                </SelectPrimitive.Root>
            )}
        </Field>
    );
}
