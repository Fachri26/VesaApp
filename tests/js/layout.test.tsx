// @vitest-environment jsdom
import { fireEvent, render, screen } from '@testing-library/react';
import { beforeEach, describe, expect, it, vi } from 'vitest';

const postMock = vi.fn();
let pageProps: Record<string, unknown> = {};

vi.mock('@inertiajs/react', () => ({
    Link: ({ href, children, ...rest }: { href: string; children: React.ReactNode }) => (
        <a href={href} {...rest}>
            {children}
        </a>
    ),
    router: { post: (...args: unknown[]) => postMock(...args) },
    usePage: () => ({ props: pageProps }),
}));

import AppLayout, { MENU_ITEMS } from '../../resources/js/Layouts/AppLayout';
import AuthLayout from '../../resources/js/Layouts/AuthLayout';

describe('AppLayout', () => {
    beforeEach(() => {
        postMock.mockReset();
        pageProps = {};
    });

    it('memakai urutan menu PRD dan hanya menu yang halamannya tersedia yang tertaut', () => {
        expect(MENU_ITEMS.map((item) => item.label)).toEqual([
            'Beranda',
            'Jadwal',
            'Perlu ditinjau',
            'Pengeluaran',
            'Klien',
            'Dokumen',
            'Piutang',
            'Rekap kas',
            'Unit',
            'Pengaturan',
        ]);

        render(
            <AppLayout reviewCount={0} currentPath="/beranda">
                <p>Konten</p>
            </AppLayout>,
        );

        const nav = screen.getByRole('complementary', { name: 'Navigasi utama' });
        expect(nav.className).toContain('w-[252px]');
        expect(nav.className).toContain('bg-panel');
        expect(nav.className).toContain('hidden');
        expect(nav.className).toContain('lg:flex');

        const links = Array.from(nav.querySelectorAll('nav ul a')).map((link) => link.getAttribute('href'));
        expect(links).toEqual([
            '/beranda',
            '/jadwal',
            '/perlu-ditinjau',
            '/pengeluaran',
            '/klien',
            '/dokumen',
            '/piutang',
            '/rekap-kas',
            '/unit',
            '/pengaturan',
        ]);

        const disabled = nav.querySelectorAll('[aria-disabled="true"]');
        expect(disabled).toHaveLength(0);

        const active = screen.getByRole('link', { name: 'Beranda' });
        expect(active).toHaveAttribute('aria-current', 'page');
        expect(active.className).toContain('bg-accent-soft');
        expect(active.className).toContain('text-primary-deep');

        const main = screen.getByRole('main');
        expect(main.className).toContain('p-4');
        expect(main.className).toContain('md:p-6');
        expect(main.firstElementChild?.className).toContain('max-w-[1200px]');
    });

    it('menampilkan badge jumlah Perlu ditinjau dari shared props', () => {
        render(
            <AppLayout reviewCount={4} currentPath="/beranda">
                <p>Konten</p>
            </AppLayout>,
        );

        const review = screen.getByText('Perlu ditinjau').closest('li');
        expect(review?.textContent).toContain('4');
        expect(review?.querySelector('.tabular-nums')?.textContent).toBe('4');
    });

    it('menampilkan kartu ringkasan hari ini di bawah menu sidebar', () => {
        pageProps = { nav: { reviewCount: 6, todayScheduleCount: 4 } };

        render(
            <AppLayout reviewCount={6} currentPath="/dokumen">
                <p>Konten</p>
            </AppLayout>,
        );

        const summary = screen.getByRole('region', { name: 'Ringkasan hari ini' });
        expect(summary).toHaveTextContent('Ringkasan hari ini');
        expect(summary).toHaveTextContent('4 jadwal');
        expect(summary).toHaveTextContent('6 perlu ditinjau');
        expect(summary.className).toContain('from-primary');
        expect(summary.className).toContain('to-primary-deep');
        expect(screen.getByRole('link', { name: 'Buka jadwal' })).toHaveAttribute('href', '/jadwal');
    });

    it('melipat sidebar menjadi menu lipat di HP', () => {
        render(
            <AppLayout reviewCount={0} currentPath="/beranda">
                <p>Konten</p>
            </AppLayout>,
        );

        const toggle = screen.getByRole('button', { name: 'Buka menu' });
        expect(toggle).toHaveAttribute('aria-expanded', 'false');
        expect(toggle.className).toContain('min-h-[44px]');

        const sidebar = document.getElementById('sidebar-admin');
        expect(sidebar?.className).toContain('hidden');

        fireEvent.click(toggle);
        expect(sidebar?.className).toContain('flex');
        expect(screen.getAllByRole('button', { name: 'Tutup menu', hidden: true }).length).toBeGreaterThanOrEqual(1);
    });

    it('menyediakan tombol keluar', () => {
        render(
            <AppLayout
                reviewCount={0}
                currentPath="/beranda"
                user={{ id: 1, name: 'Admin Uji', email: 'admin@contoh.test', role: 'admin' }}
            >
                <p>Konten</p>
            </AppLayout>,
        );

        fireEvent.click(screen.getByRole('button', { name: 'Keluar' }));
        expect(postMock).toHaveBeenCalledWith('/logout');
    });

    it('menampilkan banner peringatan bot dengan tautan ke Pengaturan', () => {
        pageProps = {
            bot: {
                health: {
                    warning: 'Pengingat pagi gagal terkirim. Periksa koneksi bot Telegram di Pengaturan.',
                },
            },
        };

        render(
            <AppLayout reviewCount={0} currentPath="/beranda">
                <p>Konten</p>
            </AppLayout>,
        );

        const alert = screen.getByRole('alert');
        expect(alert).toHaveTextContent('Pengingat pagi gagal terkirim');
        expect(screen.getByRole('link', { name: 'Buka Pengaturan' })).toHaveAttribute('href', '/pengaturan');
    });

    it('tidak menampilkan banner bila bot sehat', () => {
        pageProps = { bot: { health: { warning: null } } };

        render(
            <AppLayout reviewCount={0} currentPath="/beranda">
                <p>Konten</p>
            </AppLayout>,
        );

        expect(screen.queryByRole('alert')).not.toBeInTheDocument();
    });
});

describe('AuthLayout', () => {
    it('menampilkan kartu login di tengah dengan nama VesaApp', () => {
        const { container } = render(
            <AuthLayout>
                <button type="button">Masuk dengan Google</button>
            </AuthLayout>,
        );

        const main = screen.getByRole('main');
        expect(main.className).toContain('min-h-screen');
        expect(main.className).toContain('items-center');
        expect(main.className).toContain('justify-center');
        expect(screen.getByText('VesaApp')).toBeInTheDocument();
        const section = container.querySelector('section');
        expect(section?.className).toContain('max-w-[420px]');
        expect(section?.className).toContain('shrink-0');
        expect(section?.className).toContain('rounded-card');
        expect(screen.getByRole('button', { name: 'Masuk dengan Google' })).toBeInTheDocument();
    });
});
