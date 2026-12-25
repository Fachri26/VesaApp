import type { InputHTMLAttributes } from 'react';

interface TextInputProps extends InputHTMLAttributes<HTMLInputElement> {
    invalid?: boolean;
}

export default function TextInput({ invalid = false, className = '', ...rest }: TextInputProps) {
    const classes = [
        'min-h-[44px] w-full rounded-control border bg-surface px-3 text-text placeholder:text-text-muted',
        'disabled:cursor-not-allowed disabled:bg-surface-muted',
        invalid ? 'border-danger-solid' : 'border-outline-input',
        className,
    ]
        .filter(Boolean)
        .join(' ');

    return <input aria-invalid={invalid || undefined} className={classes} {...rest} />;
}
