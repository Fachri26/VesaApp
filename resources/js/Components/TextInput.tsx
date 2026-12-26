import type { InputHTMLAttributes, Ref } from 'react';

interface TextInputProps extends InputHTMLAttributes<HTMLInputElement> {
    invalid?: boolean;
    ref?: Ref<HTMLInputElement>;
}

export default function TextInput({ invalid = false, className = '', ref, ...rest }: TextInputProps) {
    const classes = [
        'min-h-[44px] w-full rounded-control border bg-surface px-3 text-text placeholder:text-text-muted',
        'disabled:cursor-not-allowed disabled:bg-surface-muted',
        invalid ? 'border-danger-solid' : 'border-outline-input',
        className,
    ]
        .filter(Boolean)
        .join(' ');

    return <input ref={ref} aria-invalid={invalid || undefined} className={classes} {...rest} />;
}
