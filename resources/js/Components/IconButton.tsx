import type { ButtonHTMLAttributes, ReactNode } from 'react';

type IconButtonVariant = 'ghost' | 'secondary' | 'danger';

interface IconButtonProps extends Omit<ButtonHTMLAttributes<HTMLButtonElement>, 'aria-label'> {
    label: string;
    variant?: IconButtonVariant;
    children: ReactNode;
}

const VARIANT_CLASSES: Record<IconButtonVariant, string> = {
    ghost: 'text-text hover:bg-surface-muted',
    secondary: 'border border-outline-input bg-surface text-text hover:bg-surface-muted',
    danger: 'bg-danger-solid text-on-primary hover:opacity-90',
};

export default function IconButton({
    label,
    variant = 'ghost',
    type = 'button',
    className = '',
    disabled = false,
    children,
    ...rest
}: IconButtonProps) {
    const classes = [
        'inline-flex h-11 w-11 min-h-[44px] min-w-[44px] items-center justify-center rounded-control transition-colors duration-150',
        'disabled:cursor-not-allowed disabled:opacity-60',
        VARIANT_CLASSES[variant],
        className,
    ]
        .filter(Boolean)
        .join(' ');

    return (
        <button type={type} aria-label={label} title={label} className={classes} disabled={disabled} {...rest}>
            {children}
        </button>
    );
}
