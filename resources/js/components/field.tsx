import { useId } from 'react';
import type { ComponentPropsWithoutRef, ReactNode } from 'react';
import type { ControlLayoutProps } from './types';
import { FormError } from './form-error';

export type FieldText = {
    label: string;
    description?: string;
    error?: string;
};

type FieldControl = {
    id: string;
    'aria-describedby'?: string;
    'aria-invalid'?: true;
};

type FieldProps = FieldText &
    ControlLayoutProps & {
        id?: string;
        describedBy?: string;
        onInvalid?: ComponentPropsWithoutRef<'div'>['onInvalid'];
        children: (control: FieldControl) => ReactNode;
    };

export function Field({
    id,
    label,
    description,
    error,
    describedBy,
    onInvalid,
    size = 'md',
    gap = 'xs',
    children,
}: FieldProps) {
    const generatedId = useId();
    const controlId = id ?? generatedId;
    const descriptionId = description ? `${controlId}-description` : undefined;
    const errorId = error ? `${controlId}-error` : undefined;

    return (
        <div
            className="ui-field"
            data-size={size}
            data-gap={gap}
            onInvalid={onInvalid}
        >
            <label className="ui-label" htmlFor={controlId}>
                {label}
            </label>
            {description && (
                <p className="ui-description" id={descriptionId}>
                    {description}
                </p>
            )}
            {children({
                id: controlId,
                'aria-describedby':
                    [describedBy, descriptionId, errorId]
                        .filter(Boolean)
                        .join(' ') || undefined,
                'aria-invalid': error ? true : undefined,
            })}
            <FormError id={errorId} message={error} />
        </div>
    );
}
