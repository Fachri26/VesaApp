import type { SelectHTMLAttributes } from 'react';

interface SelectProps extends SelectHTMLAttributes<HTMLSelectElement> {
    invalid?: boolean;
}

export default function Select({ invalid = false, className = '', children, ...rest }: SelectProps) {
    const classes = [
        'min-h-[44px] w-full rounded-control border bg-surface px-3 text-text',
        'disabled:cursor-not-allowed disabled:bg-surface-muted',
        invalid ? 'border-danger-solid' : 'border-outline-input',
        className,
    ]
        .filter(Boolean)
        .join(' ');

    return (
        <select aria-invalid={invalid || undefined} className={classes} {...rest}>
            {children}
        </select>
    );
}
