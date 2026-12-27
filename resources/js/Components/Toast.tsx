import { AnimatePresence, motion } from 'motion/react';
import IconButton from './IconButton';
import { EASE_OUT } from './MotionProvider';

type ToastTone = 'success' | 'danger' | 'info';

interface ToastProps {
    message: string | null;
    tone?: ToastTone;
    onClose?: () => void;
}

const TONE_CLASSES: Record<ToastTone, string> = {
    success: 'border-success-fg/30 bg-success-bg text-success-fg',
    danger: 'border-danger-fg/30 bg-danger-bg text-danger-fg',
    info: 'border-info-fg/30 bg-info-bg text-info-fg',
};

export default function Toast({ message, tone = 'success', onClose }: ToastProps) {
    return (
        <AnimatePresence>
            {message ? (
                <motion.div
                    key="toast"
                    role={tone === 'danger' ? 'alert' : 'status'}
                    aria-live={tone === 'danger' ? 'assertive' : 'polite'}
                    initial={{ opacity: 0, x: 24 }}
                    animate={{ opacity: 1, x: 0 }}
                    exit={{ opacity: 0, x: 24, transition: { duration: 0.15 } }}
                    transition={{ duration: 0.22, ease: EASE_OUT }}
                    className={`fixed bottom-4 right-4 z-50 flex max-w-sm items-center gap-3 rounded-card border px-4 py-3 text-sm shadow-sm ${TONE_CLASSES[tone]}`}
                >
                    <span className="break-words">{message}</span>
                    {onClose ? (
                        <IconButton label="Tutup notifikasi" onClick={onClose} className="h-9 w-9 min-h-[36px] min-w-[36px]">
                            <span aria-hidden="true">A-</span>
                        </IconButton>
                    ) : null}
                </motion.div>
            ) : null}
        </AnimatePresence>
    );
}
