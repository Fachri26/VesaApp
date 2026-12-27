import type { ReactNode } from 'react';
import { motion } from 'motion/react';
import { EASE_OUT } from '../Components/MotionProvider';

interface AuthLayoutProps {
    children: ReactNode;
}

export default function AuthLayout({ children }: AuthLayoutProps) {
    return (
        <main className="flex min-h-screen items-center justify-center bg-background px-4 py-8 text-text">
            <motion.section
                initial={{ opacity: 0, y: 12, scale: 0.98 }}
                animate={{ opacity: 1, y: 0, scale: 1 }}
                transition={{ duration: 0.35, ease: EASE_OUT }}
                className="w-full max-w-[420px] shrink-0 overflow-hidden rounded-card bg-surface shadow-card"
            >
                <div className="relative h-28 overflow-hidden bg-linear-to-b from-primary to-primary-deep px-8 pt-8">
                    <span
                        aria-hidden="true"
                        className="pointer-events-none absolute -right-[60px] -top-[70px] h-[190px] w-[190px] rounded-full bg-accent/20"
                    />
                    <p className="relative text-2xl font-semibold leading-8 tracking-[-0.02em] text-on-primary">
                        VesaApp
                    </p>
                    <p className="relative mt-2 text-sm leading-5 text-accent-soft">
                        Masuk untuk mengelola usaha servis dan instalasi.
                    </p>
                </div>
                <div className="mx-8 h-px bg-outline" />
                <div className="px-8 pb-8 pt-6">
                    {children}
                    <div className="mt-6 rounded-control bg-accent-soft p-4">
                        <p className="text-[13px] font-semibold leading-[18px] text-accent-strong">
                            Akses terbatas
                        </p>
                        <p className="mt-1 text-xs leading-[18px] text-accent-strong">
                            Akun yang belum terdaftar akan ditolak. Minta pemilik usaha mendaftarkan email Anda
                            lebih dulu.
                        </p>
                    </div>
                    <p className="mt-4 text-xs leading-[18px] text-text-muted">
                        Hanya admin yang dapat membuka data usaha.
                    </p>
                </div>
            </motion.section>
        </main>
    );
}
