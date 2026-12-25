import type { ReactNode } from 'react';

interface AuthLayoutProps {
    children: ReactNode;
}

export default function AuthLayout({ children }: AuthLayoutProps) {
    return (
        <main className="flex min-h-screen items-center justify-center bg-background px-4 py-8 text-text">
            <section className="w-full max-w-sm rounded-card border border-outline bg-surface p-6 shadow-sm">
                <div className="mb-6 text-center">
                    <p className="text-page-title text-primary">VesaApp</p>
                    <p className="mt-1 text-sm text-text-muted">Pencatatan usaha servis dan instalasi</p>
                </div>
                {children}
            </section>
        </main>
    );
}
