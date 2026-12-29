import { useEffect, useId, useRef, useState } from 'react';
import type { ReactNode } from 'react';
import { motion } from 'motion/react';
import Button from './Button';
import FormField from './FormField';
import Textarea from './Textarea';
import { EASE_OUT } from './MotionProvider';

interface ConfirmDialogProps {
    open: boolean;
    title: string;
    description: string;
    confirmLabel: string;
    cancelLabel?: string;
    variant?: 'primary' | 'danger';
    processing?: boolean;
    requireReason?: boolean;
    reasonLabel?: string;
    reasonRequiredMessage?: string;
    reasonMinLength?: number;
    children?: ReactNode;
    onConfirm: (reason: string) => void;
    onCancel: () => void;
}

export default function ConfirmDialog({
    open,
    title,
    description,
    confirmLabel,
    cancelLabel = 'Batal',
    variant = 'primary',
    processing = false,
    requireReason = false,
    reasonLabel = 'Alasan',
    reasonRequiredMessage = 'Alasan wajib diisi sebelum melanjutkan.',
    reasonMinLength = 0,
    children,
    onConfirm,
    onCancel,
}: ConfirmDialogProps) {
    const titleId = useId();
    const descriptionId = useId();
    const reasonId = useId();
    const [reason, setReason] = useState('');
    const [error, setError] = useState<string | null>(null);
    const cancelRef = useRef<HTMLButtonElement>(null);

    useEffect(() => {
        if (!open) {
            setReason('');
            setError(null);
            return;
        }

        cancelRef.current?.focus();
    }, [open]);

    useEffect(() => {
        if (!open) {
            return;
        }

        const onKeyDown = (event: KeyboardEvent) => {
            if (event.key === 'Escape' && !processing) {
                onCancel();
            }
        };

        window.addEventListener('keydown', onKeyDown);

        return () => window.removeEventListener('keydown', onKeyDown);
    }, [open, processing, onCancel]);

    if (!open) {
        return null;
    }

    const handleConfirm = () => {
        const trimmedReason = reason.trim();

        if (requireReason && trimmedReason === '') {
            setError(reasonRequiredMessage);
            return;
        }

        if (requireReason && reasonMinLength > 0 && trimmedReason.length < reasonMinLength) {
            setError(reasonRequiredMessage);
            return;
        }

        setError(null);
        onConfirm(trimmedReason);
    };

    return (
        <motion.div
            className="fixed inset-0 z-50 flex items-center justify-center bg-black/40 p-4"
            initial={{ opacity: 0 }}
            animate={{ opacity: 1 }}
            transition={{ duration: 0.15 }}
        >
            <motion.div
                role="dialog"
                aria-modal="true"
                aria-labelledby={titleId}
                aria-describedby={descriptionId}
                initial={{ opacity: 0, scale: 0.96, y: 8 }}
                animate={{ opacity: 1, scale: 1, y: 0 }}
                transition={{ type: 'spring', bounce: 0, duration: 0.28, ease: EASE_OUT }}
                className="w-full max-w-md rounded-card border border-outline bg-surface p-6 shadow-sm"
            >
                <h2 id={titleId} className="text-section-title text-text">
                    {title}
                </h2>
                <p id={descriptionId} className="mt-2 text-sm text-text-muted">
                    {description}
                </p>

                {children}

                {requireReason ? (
                    <div className="mt-4">
                        <FormField
                            label={reasonLabel}
                            htmlFor={reasonId}
                            required
                            error={error}
                        >
                            <Textarea
                                id={reasonId}
                                value={reason}
                                onChange={(event) => {
                                    setReason(event.target.value);
                                    if (error) {
                                        setError(null);
                                    }
                                }}
                                invalid={error !== null}
                                describedBy={error ? `${reasonId}-error` : undefined}
                                disabled={processing}
                            />
                        </FormField>
                    </div>
                ) : null}

                <div className="mt-6 flex flex-col-reverse gap-2 sm:flex-row sm:justify-end">
                    <Button ref={cancelRef} variant="secondary" onClick={onCancel} disabled={processing}>
                        {cancelLabel}
                    </Button>
                    <Button variant={variant} onClick={handleConfirm} loading={processing}>
                        {confirmLabel}
                    </Button>
                </div>
            </motion.div>
        </motion.div>
    );
}
