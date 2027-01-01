import { useState } from 'react';
import type { ReactNode } from 'react';
import { Link, router, usePage } from '@inertiajs/react';
import { motion } from 'motion/react';
import BotHealthBanner from '../Components/BotHealthBanner';
import IconButton from '../Components/IconButton';
import PageTransition from '../Components/PageTransition';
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
    { label: 'Piutang', href: '/piutang' },
    { label: 'Rekap kas', href: '/rekap-kas' },
    { label: 'Unit', href: '/unit' },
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

function todayLabel(): string {
    const formatted = new Intl.DateTimeFormat('id-ID', {
        weekday: 'long',
        day: 'numeric',
        month: 'long',
        year: 'numeric',
        timeZone: 'Asia/Jakarta',
    }).format(new Date());

    return formatted.charAt(0).toUpperCase() + formatted.slice(1);
}

function roleLabel(role: AuthUser['role']): string {
    return role === 'developer' ? 'Developer' : 'Admin';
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
    const botKnown = pageProps.bot !== undefined;
    const todayScheduleCount = pageProps.nav?.todayScheduleCount ?? 0;

    const logout = () => {
        router.post('/logout');
    };

    return (
        <div className="min-h-screen bg-background text-text lg:flex lg:h-screen lg:gap-[14px] lg:overflow-hidden lg:p-[14px]">
            {menuOpen ? (
                <button
                    type="button"
                    aria-label="Tutup menu"
                    onClick={() => setMenuOpen(false)}
                    className="vesa-backdrop-enter fixed inset-0 z-30 bg-black/40 lg:hidden"
                />
            ) : null}

            <aside
                id="sidebar-admin"
                aria-label="Navigasi utama"
                className={`${
                    menuOpen ? 'vesa-sidebar-enter flex' : 'hidden'
                } fixed inset-y-0 left-0 z-40 w-[252px] max-w-[85vw] flex-col rounded-r-panel bg-panel shadow-pop lg:static lg:flex lg:h-full lg:max-w-none lg:shrink-0 lg:rounded-panel lg:shadow-none`}
            >
                <div className="px-6 pb-4 pt-6">
                    <div className="flex items-center gap-3">
                        <span
                            aria-hidden="true"
                            className="flex h-9 w-9 shrink-0 items-center justify-center rounded-control bg-primary text-lg font-bold leading-5 text-on-primary"
                        >
                            V
                        </span>
                        <div className="min-w-0">
                            <p className="truncate text-xl font-semibold leading-7 text-text">VesaApp</p>
                            <p className="truncate text-xs leading-4 text-text-muted">Usaha servis &amp; instalasi</p>
                        </div>
                        <span className="ml-auto lg:hidden">
                            <IconButton label="Tutup menu" onClick={() => setMenuOpen(false)}>
                                <span aria-hidden="true">×</span>
                            </IconButton>
                        </span>
                    </div>
                </div>
                <div className="mx-6 h-px bg-outline" />

                <nav className="flex-1 overflow-y-auto p-3">
                    <p className="px-2 pb-2 pt-1 text-[11px] font-semibold leading-[14px] text-text-faint">Menu</p>
                    <ul className="flex flex-col gap-1">
                        {MENU_ITEMS.map((item) => {
                            const badge =
                                item.badgeKey === 'reviewCount' && reviewCount > 0 ? reviewCount : null;

                            if (item.href === null) {
                                return (
                                    <li key={item.label}>
                                        <span
                                            aria-disabled="true"
                                            className="flex min-h-[44px] cursor-not-allowed items-center justify-between rounded-row px-4 text-[0.9375rem] font-medium leading-5 text-text-muted"
                                        >
                                            <span>{item.label}</span>
                                            {badge !== null ? (
                                                <span className="inline-flex min-w-7 items-center justify-center rounded-pill bg-yellow px-2 py-0.5 text-xs font-semibold tabular-nums text-on-yellow">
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
                                        className={`relative flex min-h-[44px] items-center justify-between rounded-row px-4 text-[0.9375rem] transition-colors duration-150 ${
                                            active
                                                ? 'bg-accent-soft font-semibold text-primary-deep'
                                                : 'font-medium text-text hover:bg-accent-soft/60'
                                        }`}
                                    >
                                        {active ? (
                                            <motion.span
                                                layoutId="sidebar-active-indicator"
                                                aria-hidden="true"
                                                className="absolute -left-1 top-1/2 h-6 w-1 -translate-y-1/2 rounded-full bg-yellow"
                                                transition={{ type: 'spring', bounce: 0, duration: 0.4 }}
                                            />
                                        ) : null}
                                        <span>{item.label}</span>
                                        {badge !== null ? (
                                            <span className="inline-flex min-w-7 items-center justify-center rounded-pill bg-yellow px-2 py-0.5 text-xs font-semibold tabular-nums text-on-yellow">
                                                {badge}
                                            </span>
                                        ) : null}
                                    </Link>
                                </li>
                            );
                        })}
                    </ul>
                </nav>

                <section
                    aria-label="Ringkasan hari ini"
                    className="relative mx-4 mb-4 shrink-0 overflow-hidden rounded-card bg-gradient-to-b from-primary to-primary-deep p-4"
                >
                    <span
                        aria-hidden="true"
                        className="pointer-events-none absolute -bottom-7 -right-3.5 h-[92px] w-[92px] rounded-full bg-accent/20"
                    />
                    <div className="relative">
                        <div className="flex items-center gap-2">
                            <span
                                aria-hidden="true"
                                className="flex h-[26px] w-[26px] shrink-0 items-center justify-center rounded-full bg-accent-soft text-primary"
                            >
                                <svg
                                    width="12"
                                    height="9"
                                    viewBox="0 0 12 9"
                                    fill="none"
                                    aria-hidden="true"
                                >
                                    <path
                                        d="M1 4.5L4.5 8L11 1"
                                        stroke="currentColor"
                                        strokeWidth="1.75"
                                        strokeLinecap="round"
                                        strokeLinejoin="round"
                                    />
                                </svg>
                            </span>
                            <p className="text-xs font-semibold leading-4 text-accent-soft">Ringkasan hari ini</p>
                        </div>
                        <p className="mt-2 text-2xl font-semibold leading-7 tabular-nums text-white">
                            {todayScheduleCount} jadwal
                        </p>
                        <p className="mt-1 text-xs leading-4 tabular-nums text-accent-soft">
                            {reviewCount} perlu ditinjau
                        </p>
                        <Link
                            href="/jadwal"
                            onClick={() => setMenuOpen(false)}
                            className="mt-2 flex h-7 w-full items-center justify-center rounded-pill bg-accent-soft text-xs font-semibold leading-4 text-primary-deep transition-colors duration-150 hover:bg-white"
                        >
                            Buka jadwal
                        </Link>
                    </div>
                </section>

                <div className="mx-6 h-px bg-outline" />
                <div className="p-3">
                    {user ? (
                        <p className="mb-1 truncate px-4 text-xs text-text-muted" title={user.email}>
                            {user.name}
                        </p>
                    ) : null}
                    <button
                        type="button"
                        onClick={logout}
                        className="flex min-h-[44px] w-full items-center rounded-row px-4 text-left text-[13px] font-semibold text-text-muted transition-colors duration-150 hover:bg-accent-soft/60"
                    >
                        Keluar
                    </button>
                </div>
            </aside>

            <div className="flex min-w-0 flex-1 flex-col lg:min-h-0 lg:gap-[14px]">
                <header className="flex h-14 items-center gap-2 border-b border-outline bg-panel px-4 lg:hidden">
                    <IconButton
                        label="Buka menu"
                        aria-expanded={menuOpen}
                        aria-controls="sidebar-admin"
                        onClick={() => setMenuOpen(true)}
                    >
                        <span aria-hidden="true">☰</span>
                    </IconButton>
                    <span className="text-section-title text-text">VesaApp</span>
                </header>

                <header className="hidden h-[72px] shrink-0 items-center justify-between gap-4 rounded-panel bg-panel px-7 lg:flex">
                    <p className="text-sm font-medium text-text-muted">{todayLabel()}</p>
                    <div className="flex items-center gap-5">
                        {botKnown ? (
                            <span
                                className={`inline-flex items-center gap-2 rounded-pill px-3 py-1 text-xs font-semibold leading-4 ${
                                    botWarning === null
                                        ? 'bg-success-bg text-success-fg'
                                        : 'bg-warning-bg text-warning-fg'
                                }`}
                            >
                                <span
                                    aria-hidden="true"
                                    className={`h-1.5 w-1.5 rounded-full ${
                                        botWarning === null ? 'bg-success-fg' : 'bg-warning-fg'
                                    }`}
                                />
                                {botWarning === null ? 'Bot aktif' : 'Bot perlu dicek'}
                            </span>
                        ) : null}
                        {user ? (
                            <div className="flex items-center gap-3">
                                <span
                                    aria-hidden="true"
                                    className="flex h-10 w-10 items-center justify-center rounded-full bg-accent-soft text-[15px] font-bold text-accent-strong"
                                >
                                    {user.name.trim().charAt(0).toUpperCase() || '?'}
                                </span>
                                <div className="min-w-0">
                                    <p className="max-w-[180px] truncate text-sm font-semibold leading-5 text-text">
                                        {user.name}
                                    </p>
                                    <p className="text-xs leading-4 text-text-muted">{roleLabel(user.role)}</p>
                                </div>
                            </div>
                        ) : null}
                    </div>
                </header>

                <main className="min-w-0 flex-1 p-4 md:p-6 lg:min-h-0 lg:overflow-y-auto lg:rounded-panel lg:bg-panel">
                    <PageTransition key={currentPath} className="mx-auto w-full max-w-[1200px]">
                        <BotHealthBanner warning={botWarning} />
                        {children}
                    </PageTransition>
                </main>
            </div>
        </div>
    );
}
