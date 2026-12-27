import type { ButtonHTMLAttributes, ReactNode, Ref } from 'react';
import { motion } from 'motion/react';

export type ButtonVariant = 'primary' | 'secondary' | 'danger' | 'emphasis';

interface ButtonProps extends ButtonHTMLAttributes<HTMLButtonElement> {
    variant?: ButtonVariant;
    loading?: boolean;
    ref?: Ref<HTMLButtonElement>;
    children: ReactNode;
}

const VARIANT_CLASSES: Record<ButtonVariant, string> = {
    primary:
        'bg-primary bg-linear-to-b from-primary to-primary-deep text-on-primary hover:from-primary-deep hover:to-primary-deep',
    secondary: 'border-[1.5px] border-primary bg-surface text-primary hover:bg-accent-soft',
    danger: 'bg-danger-solid text-on-primary hover:opacity-90',
    emphasis: 'border border-accent bg-accent-soft text-accent-strong hover:bg-accent/20',
};

export function buttonClassName(variant: ButtonVariant = 'primary', className = ''): string {
    return [
        'inline-flex h-12 min-h-[44px] items-center justify-center gap-2 rounded-pill px-5 text-[0.9375rem] font-semibold leading-5 transition-colors duration-150',
        'disabled:cursor-not-allowed disabled:opacity-60',
        VARIANT_CLASSES[variant],
        className,
    ]
        .filter(Boolean)
        .join(' ');
}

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
    const inactive = disabled || loading;

    return (
        <motion.button
            ref={ref}
            type={type}
            className={buttonClassName(variant, className)}
            disabled={inactive}
            aria-busy={loading || undefined}
            whileTap={inactive ? undefined : { scale: 0.98 }}
            transition={{ duration: 0.12 }}
            {...rest}
        >
            {children}
        </motion.button>
    );
}
