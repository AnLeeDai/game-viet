import clsx from 'clsx';
import { CalendarDays, ChevronLeft, ChevronRight } from 'lucide-react';
import type { ComponentPropsWithoutRef, KeyboardEvent } from 'react';
import { useEffect, useRef, useState } from 'react';
import { Button } from './button';
import { Field } from './field';
import type { FieldText } from './field';
import { Modal } from './modal';
import type { ControlLayoutProps } from './types';

type DateSelectProps = Omit<
    ComponentPropsWithoutRef<'button'>,
    'children' | 'type' | 'value' | 'defaultValue' | 'onChange'
> &
    FieldText &
    ControlLayoutProps & {
        value?: string;
        defaultValue?: string;
        min?: string;
        max?: string;
        required?: boolean;
        readOnly?: boolean;
        onValueChange?: (value: string) => void;
    };

const dayLength = 86_400_000;
const weekdays = ['T2', 'T3', 'T4', 'T5', 'T6', 'T7', 'CN'];
const monthFormat = new Intl.DateTimeFormat('vi-VN', {
    month: 'long',
    year: 'numeric',
    timeZone: 'UTC',
});
const shortFormat = new Intl.DateTimeFormat('vi-VN', {
    dateStyle: 'short',
    timeZone: 'UTC',
});
const fullFormat = new Intl.DateTimeFormat('vi-VN', {
    dateStyle: 'full',
    timeZone: 'UTC',
});

function isoDate(day: Date) {
    return day.toISOString().split('T')[0];
}

function readDate(value?: string) {
    if (!value || !/^\d{4}-\d{2}-\d{2}$/.test(value)) {
        return undefined;
    }
    const date = new Date(`${value}T00:00:00Z`);
    return Number.isNaN(date.getTime()) || isoDate(date) !== value
        ? undefined
        : date;
}

function today() {
    const local = new Date();
    return new Date(
        Date.UTC(local.getFullYear(), local.getMonth(), local.getDate()),
    );
}

function firstOfMonth(day: Date) {
    const month = new Date(day);
    month.setUTCDate(1);
    return month;
}

function addDays(date: Date, offset: number) {
    return new Date(date.getTime() + offset * dayLength);
}

function addMonths(day: Date, offset: number) {
    const month = firstOfMonth(day);
    month.setUTCMonth(month.getUTCMonth() + offset + 1, 0);
    month.setUTCDate(Math.min(day.getUTCDate(), month.getUTCDate()));
    return month;
}

function weekOffset(day: Date) {
    return (day.getUTCDay() + 6) % 7;
}

export function DateSelect({
    className,
    id,
    label,
    description,
    error,
    size = 'md',
    gap,
    name,
    form,
    disabled,
    readOnly,
    required,
    value,
    defaultValue,
    min,
    max,
    onValueChange,
    'aria-describedby': describedBy,
    ...props
}: DateSelectProps) {
    const trigger = useRef<HTMLButtonElement>(null);
    const activeButton = useRef<HTMLButtonElement>(null);
    const moveFocus = useRef(false);
    const [open, setOpen] = useState(false);
    const [localValue, setLocalValue] = useState(defaultValue ?? '');
    const [invalid, setInvalid] = useState(false);
    const [active, setActive] = useState(() => today());
    const selected = readDate(value ?? localValue);
    const firstAllowed = readDate(min);
    const lastAllowed = readDate(max);
    const month = firstOfMonth(active);
    const start = addDays(month, -weekOffset(month));

    useEffect(() => {
        const owner = trigger.current?.form;
        if (!owner) {
            return;
        }
        function reset() {
            setLocalValue(defaultValue ?? '');
            setInvalid(false);
        }
        owner.addEventListener('reset', reset);
        return () => owner.removeEventListener('reset', reset);
    }, [defaultValue, form]);

    useEffect(() => {
        if (open && moveFocus.current) {
            moveFocus.current = false;
            activeButton.current?.focus();
        }
    }, [active, open]);

    function limit(day: Date) {
        if (firstAllowed && day < firstAllowed) {
            return new Date(firstAllowed);
        }
        if (lastAllowed && day > lastAllowed) {
            return new Date(lastAllowed);
        }
        return day;
    }

    function updateDate(next: string) {
        setLocalValue(next);
        setInvalid(false);
        setOpen(false);
        onValueChange?.(next);
    }

    function handleCalendarKey(
        event: KeyboardEvent<HTMLButtonElement>,
        day: Date,
    ) {
        let next: Date;
        switch (event.key) {
            case 'Enter':
            case ' ':
                event.preventDefault();
                updateDate(isoDate(day));
                return;
            case 'ArrowLeft':
                next = addDays(day, -1);
                break;
            case 'ArrowRight':
                next = addDays(day, 1);
                break;
            case 'ArrowUp':
                next = addDays(day, -7);
                break;
            case 'ArrowDown':
                next = addDays(day, 7);
                break;
            case 'Home':
                next = addDays(day, -weekOffset(day));
                break;
            case 'End':
                next = addDays(day, 6 - weekOffset(day));
                break;
            case 'PageUp':
                next = addMonths(day, event.shiftKey ? -12 : -1);
                break;
            case 'PageDown':
                next = addMonths(day, event.shiftKey ? 12 : 1);
                break;
            default:
                return;
        }
        event.preventDefault();
        moveFocus.current = true;
        setActive(limit(next));
    }

    return (
        <Field
            {...{ id, label, description, describedBy, size, gap }}
            error={error || (invalid ? 'Hãy chọn ngày hợp lệ.' : undefined)}
        >
            {(control) => (
                <>
                    <input
                        type="date"
                        hidden
                        aria-hidden="true"
                        tabIndex={-1}
                        name={name}
                        form={form}
                        min={min}
                        max={max}
                        required={required}
                        disabled={disabled}
                        readOnly={readOnly}
                        value={selected ? isoDate(selected) : ''}
                        onChange={() => undefined}
                        onInvalid={(event) => {
                            event.preventDefault();
                            setInvalid(true);
                            trigger.current?.focus();
                        }}
                    />
                    <Modal
                        open={open}
                        onOpenChange={(nextOpen) => {
                            if (nextOpen) {
                                setActive(limit(selected ?? today()));
                            }
                            setOpen(nextOpen);
                        }}
                        onOpenAutoFocus={(event) => {
                            if (activeButton.current) {
                                event.preventDefault();
                                activeButton.current.focus();
                            }
                        }}
                        className="ui-calendar"
                        title={`Chọn ngày · ${label}`}
                        footer={
                            !required && selected ? (
                                <Button
                                    variant="secondary"
                                    size="sm"
                                    onClick={() => updateDate('')}
                                >
                                    Xóa ngày
                                </Button>
                            ) : undefined
                        }
                        trigger={
                            <Button
                                {...props}
                                {...control}
                                ref={trigger}
                                form={form}
                                size={size}
                                variant="outline"
                                disabled={disabled || readOnly}
                                aria-invalid={
                                    control['aria-invalid'] ??
                                    props['aria-invalid']
                                }
                                className={clsx(
                                    'ui-control ui-date-trigger',
                                    className,
                                )}
                            >
                                <span
                                    data-placeholder={
                                        !selected ? '' : undefined
                                    }
                                >
                                    {selected
                                        ? shortFormat.format(selected)
                                        : 'Chọn ngày'}
                                </span>
                                <CalendarDays size={18} aria-hidden="true" />
                            </Button>
                        }
                    >
                        <div className="ui-calendar-nav">
                            <Button
                                variant="secondary"
                                size="sm"
                                iconOnly
                                aria-label="Tháng trước"
                                disabled={
                                    !!firstAllowed &&
                                    month <= firstOfMonth(firstAllowed)
                                }
                                onClick={() =>
                                    setActive(limit(addMonths(active, -1)))
                                }
                            >
                                <ChevronLeft size={18} aria-hidden="true" />
                            </Button>
                            <p aria-live="polite">
                                {monthFormat.format(month)}
                            </p>
                            <Button
                                variant="secondary"
                                size="sm"
                                iconOnly
                                aria-label="Tháng sau"
                                disabled={
                                    !!lastAllowed &&
                                    month >= firstOfMonth(lastAllowed)
                                }
                                onClick={() =>
                                    setActive(limit(addMonths(active, 1)))
                                }
                            >
                                <ChevronRight size={18} aria-hidden="true" />
                            </Button>
                        </div>
                        <div role="grid" aria-label={monthFormat.format(month)}>
                            <div className="ui-calendar-week" role="row">
                                {weekdays.map((weekday) => (
                                    <span role="columnheader" key={weekday}>
                                        {weekday}
                                    </span>
                                ))}
                            </div>
                            {Array.from({ length: 6 }, (_, weekIndex) => {
                                const week = addDays(start, weekIndex * 7);
                                return (
                                    <div
                                        className="ui-calendar-week"
                                        role="row"
                                        key={isoDate(week)}
                                    >
                                        {weekdays.map((_, dayIndex) => {
                                            const day = addDays(week, dayIndex);
                                            const current =
                                                day.getTime() ===
                                                active.getTime();
                                            const isSelected =
                                                day.getTime() ===
                                                selected?.getTime();
                                            const blocked =
                                                (!!firstAllowed &&
                                                    day < firstAllowed) ||
                                                (!!lastAllowed &&
                                                    day > lastAllowed);
                                            return (
                                                <div
                                                    role="gridcell"
                                                    aria-selected={isSelected}
                                                    key={isoDate(day)}
                                                >
                                                    <Button
                                                        ref={
                                                            current
                                                                ? activeButton
                                                                : undefined
                                                        }
                                                        className="ui-calendar-day"
                                                        variant={
                                                            isSelected
                                                                ? 'primary'
                                                                : 'ghost'
                                                        }
                                                        size="sm"
                                                        tabIndex={
                                                            current ? 0 : -1
                                                        }
                                                        disabled={blocked}
                                                        aria-label={fullFormat.format(
                                                            day,
                                                        )}
                                                        data-outside={
                                                            day.getUTCMonth() !==
                                                            month.getUTCMonth()
                                                                ? ''
                                                                : undefined
                                                        }
                                                        onKeyDown={(event) =>
                                                            handleCalendarKey(
                                                                event,
                                                                day,
                                                            )
                                                        }
                                                        onClick={() =>
                                                            updateDate(
                                                                isoDate(day),
                                                            )
                                                        }
                                                    >
                                                        {day.getUTCDate()}
                                                    </Button>
                                                </div>
                                            );
                                        })}
                                    </div>
                                );
                            })}
                        </div>
                    </Modal>
                </>
            )}
        </Field>
    );
}
