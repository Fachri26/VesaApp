import { MotionConfig } from 'motion/react';
import type { ReactNode } from 'react';

export const EASE_OUT: [number, number, number, number] = [0.22, 1, 0.36, 1];
export const EASE_IN: [number, number, number, number] = [0.4, 0, 1, 1];

export default function MotionProvider({ children }: { children: ReactNode }) {
    return (
        <MotionConfig reducedMotion="user" transition={{ duration: 0.22, ease: EASE_OUT }}>
            {children}
        </MotionConfig>
    );
}
