import * as Dropdown from '@radix-ui/react-dropdown-menu';
import clsx from 'clsx';
import { Check, ChevronDown } from 'lucide-react';
import type { ComponentPropsWithoutRef } from 'react';
import { useEffect, useId, useRef, useState } from 'react';
import { Field } from './field';
import type { FieldText } from './field';
import type { ChoiceOption, ControlLayoutProps } from './types';

type MultiSelectProps = Omit<
    ComponentPropsWithoutRef<'button'>,
    'children' | 'type' | 'value' | 'defaultValue' | 'onChange'
> &
    FieldText &
    ControlLayoutProps & {
        options: readonly ChoiceOption[];
        value?: readonly string[];
        defaultValue?: readonly string[];
        placeholder?: string;
        required?: boolean;
        onValueChange?: (values: string[]) => void;
    };

export function MultiSelect({
    className,
    id,
    label,
    description,
    error,
    size = 'md',
    gap,
    options,
    value,
    defaultValue,
    placeholder = 'Chọn một hoặc nhiều mục',
    required,
    disabled,
    name,
    form,
    onValueChange,
    'aria-describedby': describedBy,
    ...props
}: MultiSelectProps) {
    const [localValue, setLocalValue] = useState<readonly string[]>(
        () => defaultValue ?? [],
    );
    const [invalid, setInvalid] = useState(false);
    const trigger = useRef<HTMLButtonElement>(null);
    const nativeSelect = useRef<HTMLSelectElement>(null);
    const summaryId = useId();
    const selectedSet = new Set(value ?? localValue);
    const selected = options.filter((option) => selectedSet.has(option.value));
    const hasEnabledSelection = selected.some((option) => !option.disabled);

    useEffect(() => {
        const select = nativeSelect.current;
        const owner = select?.form;
        if (!select || !owner) {
            return;
        }

        const reset = (event: Event) => {
            queueMicrotask(() => {
                if (event.defaultPrevented) {
                    return;
                }
                const next = value ?? defaultValue ?? [];
                for (const option of select.options) {
                    option.selected = next.includes(option.value);
                }
                if (value === undefined) {
                    setLocalValue([...next]);
                }
                setInvalid(false);
            });
        };

        owner.addEventListener('reset', reset);
        return () => owner.removeEventListener('reset', reset);
    }, [defaultValue, form, value]);

    function change(next: string[]) {
        setLocalValue(next);
        setInvalid(false);
        onValueChange?.(next);
    }

    function toggle(optionValue: string, checked: boolean) {
        const next = options.filter((option) =>
            option.value === optionValue
                ? checked
                : selectedSet.has(option.value),
        );
        change(next.map((option) => option.value));
    }

    return (
        <Field
            {...{ id, label, description, size, gap }}
            describedBy={[describedBy, summaryId].filter(Boolean).join(' ')}
            error={
                error ||
                (invalid && !hasEnabledSelection
                    ? 'Hãy chọn ít nhất một mục.'
                    : undefined)
            }
            onInvalid={(event) => {
                event.preventDefault();
                setInvalid(true);
                trigger.current?.focus();
            }}
        >
            {(control) => (
                <>
                    <select
                        hidden
                        aria-hidden="true"
                        tabIndex={-1}
                        ref={nativeSelect}
                        multiple
                        name={name}
                        form={form}
                        required={required}
                        disabled={disabled}
                        value={selected.map((option) => option.value)}
                        onChange={(event) =>
                            change(
                                Array.from(
                                    event.currentTarget.selectedOptions,
                                    (option) => option.value,
                                ),
                            )
                        }
                    >
                        {options.map((option) => (
                            <option
                                key={option.value}
                                value={option.value}
                                disabled={option.disabled}
                            >
                                {option.label}
                            </option>
                        ))}
                    </select>
                    <span className="sr-only" id={summaryId}>
                        {selected.length
                            ? `Đã chọn ${selected.length} mục. ${selected.map((option) => option.label).join(', ')}.`
                            : 'Chưa chọn mục nào.'}
                        {required ? ' Bắt buộc chọn ít nhất một mục.' : ''}
                    </span>
                    <Dropdown.Root modal={false}>
                        <Dropdown.Trigger
                            {...props}
                            {...control}
                            ref={trigger}
                            form={form}
                            disabled={disabled}
                            type="button"
                            data-placeholder={
                                selected.length === 0 ? '' : undefined
                            }
                            aria-invalid={
                                control['aria-invalid'] ?? props['aria-invalid']
                            }
                            className={clsx(
                                'ui-control ui-select-trigger ui-multiselect-trigger',
                                className,
                            )}
                        >
                            {selected.length ? (
                                <span className="ui-multiselect-values">
                                    {selected.slice(0, 2).map((option) => (
                                        <span
                                            className="ui-multiselect-chip"
                                            key={option.value}
                                        >
                                            {option.label}
                                        </span>
                                    ))}
                                    {selected.length > 2 && (
                                        <span className="ui-multiselect-chip ui-multiselect-count">
                                            +{selected.length - 2}
                                        </span>
                                    )}
                                </span>
                            ) : (
                                <span>{placeholder}</span>
                            )}
                            <ChevronDown size={18} aria-hidden="true" />
                        </Dropdown.Trigger>
                        <Dropdown.Portal>
                            <Dropdown.Content
                                align="start"
                                sideOffset={6}
                                aria-labelledby={control.id}
                                data-size={size}
                                className="ui-select-menu ui-multiselect-menu"
                            >
                                <Dropdown.Label className="ui-multiselect-label">
                                    {label}
                                </Dropdown.Label>
                                {options.length === 0 && (
                                    <Dropdown.Label className="ui-multiselect-empty">
                                        Không có mục để chọn
                                    </Dropdown.Label>
                                )}
                                {options.map((option) => (
                                    <Dropdown.CheckboxItem
                                        className="ui-select-option ui-multiselect-option"
                                        key={option.value}
                                        checked={selectedSet.has(option.value)}
                                        disabled={option.disabled}
                                        onSelect={(event) =>
                                            event.preventDefault()
                                        }
                                        onCheckedChange={(checked) =>
                                            toggle(option.value, checked)
                                        }
                                    >
                                        <span
                                            className="ui-multiselect-mark"
                                            aria-hidden="true"
                                        >
                                            <Dropdown.ItemIndicator asChild>
                                                <Check
                                                    size={13}
                                                    strokeWidth={3}
                                                />
                                            </Dropdown.ItemIndicator>
                                        </span>
                                        <span>{option.label}</span>
                                    </Dropdown.CheckboxItem>
                                ))}
                                {hasEnabledSelection && (
                                    <>
                                        <Dropdown.Separator className="ui-multiselect-separator" />
                                        <Dropdown.Item
                                            className="ui-select-option"
                                            onSelect={() =>
                                                change(
                                                    selected
                                                        .filter(
                                                            (option) =>
                                                                option.disabled,
                                                        )
                                                        .map(
                                                            (option) =>
                                                                option.value,
                                                        ),
                                                )
                                            }
                                        >
                                            Bỏ chọn tất cả
                                        </Dropdown.Item>
                                    </>
                                )}
                            </Dropdown.Content>
                        </Dropdown.Portal>
                    </Dropdown.Root>
                </>
            )}
        </Field>
    );
}
