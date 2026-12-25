import type { TextareaHTMLAttributes } from 'react';

interface TextareaProps extends TextareaHTMLAttributes<HTMLTextAreaElement> {
    invalid?: boolean;
}

export default function Textarea({ invalid = false, className = '', rows = 3, ...rest }: TextareaProps) {
    const classes = [
        'w-full rounded-control border bg-surface px-3 py-2 text-text placeholder:text-text-muted',
        'disabled:cursor-not-allowed disabled:bg-surface-muted',
        invalid ? 'border-danger-solid' : 'border-outline-input',
        className,
    ]
        .filter(Boolean)
        .join(' ');

    return <textarea rows={rows} aria-invalid={invalid || undefined} className={classes} {...rest} />;
}
