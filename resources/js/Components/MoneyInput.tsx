import { useState } from 'react';
import type { ChangeEvent } from 'react';
import { formatRupiah } from '../lib/format';

interface MoneyInputProps {
    id?: string;
    name?: string;
    value?: string;
    defaultValue?: string;
    onChange?: (digits: string) => void;
    placeholder?: string;
    disabled?: boolean;
    invalid?: boolean;
    describedBy?: string;
}

function normalizeDigits(raw: string): string | null {
    const trimmed = raw.trim();
    let digits: string;

    if (/^Rp\s?/i.test(trimmed)) {
        const rest = trimmed.replace(/^Rp\s?/i, '').replace(/\./g, '');
        if (!/^\d*$/.test(rest)) {
            return null;
        }
        digits = rest;
    } else {
        if (!/^\d*$/.test(trimmed)) {
            return null;
        }
        digits = trimmed;
    }

    return digits.replace(/^0+(?=\d)/, '');
}

export default function MoneyInput({
    id,
    name,
    value,
    defaultValue = '',
    onChange,
    placeholder = 'Rp 0',
    disabled = false,
    invalid = false,
    describedBy,
}: MoneyInputProps) {
    const [internal, setInternal] = useState(() => normalizeDigits(defaultValue) ?? '');
    const controlled = value !== undefined;
    const digits = controlled ? (normalizeDigits(value) ?? '') : internal;
    const display = digits === '' ? '' : formatRupiah(digits);

    const handleChange = (event: ChangeEvent<HTMLInputElement>) => {
        const next = normalizeDigits(event.target.value);

        if (next === null) {
            return;
        }

        if (!controlled) {
            setInternal(next);
        }

        onChange?.(next);
    };

    const classes = [
        'min-h-[44px] w-full rounded-control border bg-surface px-3 text-right tabular-nums text-text placeholder:text-text-muted',
        'disabled:cursor-not-allowed disabled:bg-surface-muted',
        invalid ? 'border-danger-solid' : 'border-outline-input',
    ].join(' ');

    return (
        <input
            id={id}
            name={name}
            type="text"
            inputMode="numeric"
            autoComplete="off"
            value={display}
            placeholder={placeholder}
            disabled={disabled}
            aria-invalid={invalid || undefined}
            aria-describedby={describedBy}
            onChange={handleChange}
            className={classes}
        />
    );
}
