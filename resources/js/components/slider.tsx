import clsx from 'clsx';
import type { ComponentPropsWithRef, CSSProperties, ReactNode } from 'react';
import { useEffect, useId, useState } from 'react';
import { Field } from './field';
import type { FieldText } from './field';
import type { ControlLayoutProps } from './types';

type SliderProps = Omit<ComponentPropsWithRef<'input'>, 'type' | 'size'> &
    FieldText &
    ControlLayoutProps & {
        formatValue?: (value: number) => ReactNode;
    };

export function Slider({
    className,
    id,
    label,
    description,
    error,
    size,
    gap,
    formatValue,
    min = 0,
    max = 100,
    value,
    defaultValue,
    onChange,
    style,
    form,
    'aria-describedby': describedBy,
    ...props
}: SliderProps) {
    const generatedId = useId();
    const controlId = id ?? generatedId;
    const [liveValue, setLiveValue] = useState<number>();
    const lower = Number(min);
    const upper = Number(max);
    const current = Number(
        value ?? liveValue ?? defaultValue ?? (lower + upper) / 2,
    );
    const progress =
        upper > lower
            ? Math.min(
                  100,
                  Math.max(0, ((current - lower) * 100) / (upper - lower)),
              )
            : 0;

    useEffect(() => {
        const input = document.getElementById(controlId);
        if (!(input instanceof HTMLInputElement) || !input.form) {
            return;
        }
        const owner = input.form;
        const reset = () => setLiveValue(undefined);
        owner.addEventListener('reset', reset);
        return () => owner.removeEventListener('reset', reset);
    }, [controlId, form]);

    return (
        <Field
            id={controlId}
            {...{ label, description, error, describedBy, size, gap }}
        >
            {(control) => (
                <>
                    <input
                        {...props}
                        {...control}
                        aria-invalid={
                            control['aria-invalid'] ?? props['aria-invalid']
                        }
                        type="range"
                        form={form}
                        min={min}
                        max={max}
                        value={value}
                        defaultValue={defaultValue}
                        className={clsx('ui-slider', className)}
                        style={
                            {
                                ...style,
                                '--slider-fill': `${progress}%`,
                            } as CSSProperties
                        }
                        onChange={(event) => {
                            setLiveValue(event.currentTarget.valueAsNumber);
                            onChange?.(event);
                        }}
                    />
                    {formatValue && (
                        <output className="ui-slider-value" htmlFor={controlId}>
                            {formatValue(current)}
                        </output>
                    )}
                </>
            )}
        </Field>
    );
}
