import type { ButtonHTMLAttributes, ReactNode, Ref } from 'react';

type ButtonVariant = 'primary' | 'secondary' | 'danger';

interface ButtonProps extends ButtonHTMLAttributes<HTMLButtonElement> {
    variant?: ButtonVariant;
    loading?: boolean;
    ref?: Ref<HTMLButtonElement>;
    children: ReactNode;
}

const VARIANT_CLASSES: Record<ButtonVariant, string> = {
    primary: 'bg-primary text-on-primary hover:bg-primary-hover',
    secondary: 'border border-outline-input bg-surface text-text hover:bg-surface-muted',
    danger: 'bg-danger-solid text-on-primary hover:opacity-90',
};

export default function Button({
    variant = 'primary',
    loading = false,
    disabled = false,
    type = 'button',
    className = '',
    ref,
    children,
    ...rest
}: ButtonProps) {
    const classes = [
        'inline-flex min-h-[44px] items-center justify-center gap-2 rounded-control px-4 text-label transition-colors duration-150',
        'disabled:cursor-not-allowed disabled:opacity-60',
        VARIANT_CLASSES[variant],
        className,
    ]
        .filter(Boolean)
        .join(' ');

    return (
        <button
            ref={ref}
            type={type}
            className={classes}
            disabled={disabled || loading}
            aria-busy={loading || undefined}
            {...rest}
        >
            {children}
        </button>
    );
}
