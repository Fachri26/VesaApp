import { useState } from 'react';
import type { ReactNode } from 'react';
import { Link, router, usePage } from '@inertiajs/react';
import BotHealthBanner from '../Components/BotHealthBanner';
import IconButton from '../Components/IconButton';
import type { AuthUser, PageProps } from '../types/inertia';

interface MenuItem {
    label: string;
    href: string | null;
    badgeKey?: 'reviewCount';
}

export const MENU_ITEMS: MenuItem[] = [
    { label: 'Beranda', href: '/beranda' },
    { label: 'Jadwal', href: '/jadwal' },
    { label: 'Perlu ditinjau', href: '/perlu-ditinjau', badgeKey: 'reviewCount' },
    { label: 'Pengeluaran', href: '/pengeluaran' },
    { label: 'Klien', href: '/klien' },
    { label: 'Dokumen', href: '/dokumen' },
    { label: 'Piutang', href: null },
    { label: 'Rekap kas', href: '/rekap-kas' },
    { label: 'Unit', href: null },
    { label: 'Pengaturan', href: '/pengaturan' },
];

interface AppLayoutProps {
    children: ReactNode;
    reviewCount?: number;
    currentPath?: string;
    user?: AuthUser | null;
}

function isActive(currentPath: string, href: string): boolean {
    if (href === '/beranda') {
        return currentPath === '/' || currentPath === '/beranda';
    }

    return currentPath === href || currentPath.startsWith(`${href}/`);
}

export default function AppLayout({
    children,
    reviewCount = 0,
    currentPath = typeof window !== 'undefined' ? window.location.pathname : '/beranda',
    user = null,
}: AppLayoutProps) {
    const [menuOpen, setMenuOpen] = useState(false);
    const pageProps = usePage<PageProps>().props;
    const botWarning = pageProps.bot?.health?.warning ?? null;

    const logout = () => {
        router.post('/logout');
    };

    return (
        <div className="flex min-h-screen bg-background text-text">
            {menuOpen ? (
                <button
                    type="button"
                    aria-label="Tutup menu"
                    onClick={() => setMenuOpen(false)}
                    className="fixed inset-0 z-30 bg-black/40 md:hidden"
                />
            ) : null}

            <aside
                id="sidebar-admin"
                aria-label="Navigasi utama"
                className={`${
                    menuOpen ? 'flex' : 'hidden'
                } fixed inset-y-0 left-0 z-40 w-60 flex-col border-r border-outline bg-surface md:static md:flex md:shrink-0`}
            >
                <div className="flex h-14 items-center justify-between border-b border-outline px-4">
                    <span className="text-section-title text-primary">VesaApp</span>
                    <span className="md:hidden">
                        <IconButton label="Tutup menu" onClick={() => setMenuOpen(false)}>
                            <span aria-hidden="true">×</span>
                        </IconButton>
                    </span>
                </div>

                <nav className="flex-1 overflow-y-auto p-3">
                    <ul className="flex flex-col gap-1">
                        {MENU_ITEMS.map((item) => {
                            const badge =
                                item.badgeKey === 'reviewCount' && reviewCount > 0 ? reviewCount : null;

                            if (item.href === null) {
                                return (
                                    <li key={item.label}>
                                        <span
                                            aria-disabled="true"
                                            className="flex min-h-[44px] cursor-not-allowed items-center justify-between rounded-control px-3 text-label text-text-muted"
                                        >
                                            <span>{item.label}</span>
                                            {badge !== null ? (
                                                <span className="rounded-pill bg-warning-bg px-2 py-0.5 text-xs font-semibold tabular-nums text-warning-fg">
                                                    {badge}
                                                </span>
                                            ) : null}
                                        </span>
                                    </li>
                                );
                            }

                            const active = isActive(currentPath, item.href);

                            return (
                                <li key={item.label}>
                                    <Link
                                        href={item.href}
                                        aria-current={active ? 'page' : undefined}
                                        onClick={() => setMenuOpen(false)}
                                        className={`flex min-h-[44px] items-center justify-between rounded-control px-3 text-label transition-colors duration-150 ${
                                            active
                                                ? 'bg-primary-soft font-semibold text-primary'
                                                : 'text-text hover:bg-surface-muted'
                                        }`}
                                    >
                                        <span>{item.label}</span>
                                        {badge !== null ? (
                                            <span className="rounded-pill bg-warning-bg px-2 py-0.5 text-xs font-semibold tabular-nums text-warning-fg">
                                                {badge}
                                            </span>
                                        ) : null}
                                    </Link>
                                </li>
                            );
                        })}
                    </ul>
                </nav>

                <div className="border-t border-outline p-3">
                    {user ? (
                        <p className="mb-2 truncate px-1 text-xs text-text-muted" title={user.email}>
                            {user.name}
                        </p>
                    ) : null}
                    <button
                        type="button"
                        onClick={logout}
                        className="flex min-h-[44px] w-full items-center rounded-control px-3 text-label text-text transition-colors duration-150 hover:bg-surface-muted"
                    >
                        Keluar
                    </button>
                </div>
            </aside>

            <div className="flex min-w-0 flex-1 flex-col">
                <header className="flex h-14 items-center gap-2 border-b border-outline bg-surface px-4 md:hidden">
                    <IconButton
                        label="Buka menu"
                        aria-expanded={menuOpen}
                        aria-controls="sidebar-admin"
                        onClick={() => setMenuOpen(true)}
                    >
                        <span aria-hidden="true">☰</span>
                    </IconButton>
                    <span className="text-section-title text-primary">VesaApp</span>
                </header>

                <main className="min-w-0 flex-1 p-4 md:p-6">
                    <div className="mx-auto w-full max-w-[1200px]">
                        <BotHealthBanner warning={botWarning} />
                        {children}
                    </div>
                </main>
            </div>
        </div>
    );
}
