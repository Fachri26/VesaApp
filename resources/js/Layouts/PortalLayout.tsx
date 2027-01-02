import type { ReactNode } from 'react';

interface PortalLayoutProps {
    children: ReactNode;
}

export default function PortalLayout({ children }: PortalLayoutProps) {
    return (
        <div className="min-h-screen bg-background">
            <div className="mx-auto w-full max-w-3xl px-4 py-8 sm:px-6">
                <header className="flex items-center justify-between gap-3 border-b border-outline pb-4">
                    <span className="text-xl font-bold tracking-tight text-primary">VesaApp</span>
                    <span className="text-sm text-text-muted">Portal klien</span>
                </header>

                <main className="mt-6 flex flex-col gap-5">{children}</main>

                <footer className="mt-6 border-t border-outline pt-4 text-center text-xs text-text-muted">
                    Halaman ini hanya menampilkan data unit dan dokumen milik Anda.
                </footer>
            </div>
        </div>
    );
}
