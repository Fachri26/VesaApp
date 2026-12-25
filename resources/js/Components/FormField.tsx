import type { ReactNode } from 'react';

interface FormFieldProps {
    label: string;
    htmlFor: string;
    required?: boolean;
    error?: string | null;
    hint?: string;
    children: ReactNode;
}

export default function FormField({ label, htmlFor, required = false, error, hint, children }: FormFieldProps) {
    return (
        <div className="flex flex-col gap-1.5">
            <label htmlFor={htmlFor} className="text-label font-medium text-text">
                {label}
                {required ? (
                    <span className="ml-0.5 text-danger-fg" aria-hidden="true">
                        *
                    </span>
                ) : null}
                {required ? <span className="sr-only"> (wajib)</span> : null}
            </label>
            {children}
            {hint && !error ? (
                <p id={`${htmlFor}-hint`} className="text-xs text-text-muted">
                    {hint}
                </p>
            ) : null}
            {error ? (
                <p id={`${htmlFor}-error`} role="alert" className="text-xs text-danger-fg">
                    {error}
                </p>
            ) : null}
        </div>
    );
}
