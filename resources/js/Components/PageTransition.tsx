import { motion } from 'motion/react';
import type { ReactNode } from 'react';
import { EASE_OUT } from './MotionProvider';

interface PageTransitionProps {
    children: ReactNode;
    className?: string;
}

export default function PageTransition({ children, className }: PageTransitionProps) {
    return (
        <motion.div
            className={className}
            initial={{ opacity: 0, y: 8 }}
            animate={{ opacity: 1, y: 0 }}
            transition={{ duration: 0.24, ease: EASE_OUT }}
        >
            {children}
        </motion.div>
    );
}
