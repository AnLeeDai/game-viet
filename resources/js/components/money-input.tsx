import { Coins } from 'lucide-react';
import type { ComponentProps, ChangeEvent } from 'react';
import { Button } from './button';
import { Input } from './input';
import { Stack } from './layout';

type MoneyInputProps = Pick<
    ComponentProps<typeof Input>,
    | 'name'
    | 'ref'
    | 'onBlur'
    | 'label'
    | 'description'
    | 'error'
    | 'readOnly'
    | 'disabled'
    | 'placeholder'
> & {
    value: string;
    onChange: (digits: string) => void;
    minimum?: number;
    maximum: number;
    exclude?: number;
    suggestionLimit?: number;
};

function formatDigits(value: string) {
    return value.replace(/\B(?=(\d{3})+(?!\d))/g, ',');
}

export function moneySuggestions(
    value: string,
    min: number,
    max: number,
    exclude?: number,
) {
    const prefix = Number(value);
    if (!Number.isSafeInteger(prefix) || prefix <= 0) return [];
    const amounts = [];
    for (let n = prefix * 10; n <= max && Number.isSafeInteger(n); n *= 10) {
        if (n >= min && n !== exclude) amounts.push(n);
    }
    const larger = amounts.filter((n) => n >= 1000);
    return (larger.length ? larger : amounts).slice(0, 4);
}

export function MoneyInput({
    value,
    onChange,
    minimum = 1,
    maximum,
    exclude,
    suggestionLimit = 4,
    ...props
}: MoneyInputProps) {
    const options = moneySuggestions(value, minimum, maximum, exclude).slice(
        0,
        suggestionLimit,
    );
    const formatted = formatDigits(value);
    function edit(event: ChangeEvent<HTMLInputElement>) {
        const input = event.currentTarget;
        const text = input.value;
        const caret = input.selectionStart ?? text.length;
        const action = (event.nativeEvent as InputEvent).inputType;
        let digits = text.replaceAll(',', '');
        let left = text.slice(0, caret).replaceAll(',', '').length;
        // Backspace/delete next to a separator should remove a digit, including on touch keyboards.
        if (digits === value && text.length < formatted.length) {
            if (action === 'deleteContentBackward')
                left = Math.max(0, left - 1);
            digits = digits.slice(0, left) + digits.slice(left + 1);
        }
        if (!/^\d{0,16}$/.test(digits)) return;
        const normalized = digits.replace(/^0+(?=\d)/, '');
        left = Math.max(0, left - (digits.length - normalized.length));
        input.value = formatDigits(normalized);
        let position = 0;
        while (left > 0 && position < input.value.length) {
            if (input.value[position++] !== ',') left--;
        }
        input.setSelectionRange(position, position);
        onChange(normalized);
    }

    return (
        <Stack gap="xs">
            <Input
                {...props}
                icon={Coins}
                inputMode="numeric"
                autoComplete="off"
                value={formatted}
                onChange={edit}
                onBeforeInput={(event) => {
                    if (/[^\d]/.test(event.data)) event.preventDefault();
                }}
                onPaste={(event) => {
                    event.preventDefault();
                    const pasted = event.clipboardData.getData('text').trim();
                    if (
                        !/^(?:\d+|\d{1,3}([.,\s])\d{3}(?:\1\d{3})*)$/.test(
                            pasted,
                        )
                    )
                        return;
                    const input = event.currentTarget;
                    input.setRangeText(
                        pasted.replace(/\D/g, ''),
                        input.selectionStart ?? 0,
                        input.selectionEnd ?? 0,
                        'end',
                    );
                    input.dispatchEvent(new Event('input', { bubbles: true }));
                }}
            />
            {options.length > 0 && !props.readOnly && !props.disabled && (
                <Stack
                    direction="row"
                    gap="xs"
                    role="group"
                    className="ui-money-suggestions"
                    aria-label="Gợi ý số tiền"
                >
                    {options.map((amount) => (
                        <Button
                            type="button"
                            key={amount}
                            size="sm"
                            variant="outline"
                            onClick={() => onChange(String(amount))}
                        >
                            {formatDigits(String(amount))}
                        </Button>
                    ))}
                </Stack>
            )}
        </Stack>
    );
}
