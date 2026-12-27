// @vitest-environment jsdom
import { fireEvent, render, screen } from '@testing-library/react';
import { beforeEach, describe, expect, it, vi } from 'vitest';

const getMock = vi.fn();
const visitMock = vi.fn();
let pageProps: Record<string, unknown> = {};

vi.mock('@inertiajs/react', () => ({
    Link: ({ href, children, ...rest }: { href: string; children: React.ReactNode }) => (
        <a href={href} {...rest}>
            {children}
        </a>
    ),
    router: {
        get: (...args: unknown[]) => getMock(...args),
        visit: (...args: unknown[]) => visitMock(...args),
    },
    usePage: () => ({ props: pageProps }),
}));

import ReceivablesIndex from '../../resources/js/Pages/Receivables/Index';

const row = {
    document_id: 2,
    number: 'INV-B',
    client_name: 'Klinik Sehat',
    subject: 'Servis jaringan',
    issued_on: '2026-12-16',
    due_on: '2026-12-23',
    total: '500000',
    paid: '0',
    remaining: '500000',
    credit: '0',
    age_days: 8,
    bucket: '8-30',
    days_overdue: 1,
    status: 'Terkirim',
};

describe('Halaman Piutang', () => {
    beforeEach(() => {
        getMock.mockReset();
        visitMock.mockReset();
        pageProps = {
            auth: { user: { id: 1, name: 'Admin Uji', email: 'admin@contoh.test', role: 'admin' } },
            nav: { reviewCount: 0 },
            filters: { bucket: 'semua', status: 'semua', client_id: null, search: '', page: 1 },
            summary: {
                total: '700000',
                count: 2,
                overdue_total: '500000',
                overdue_count: 1,
                buckets: {
                    '0-7': { total: '200000', count: 1 },
                    '8-30': { total: '500000', count: 1 },
                    '>30': { total: '0', count: 0 },
                },
            },
            rows: { data: [row], current_page: 1, last_page: 1, per_page: 15, total: 1 },
            clients: [{ id: 1, name: 'Klinik Sehat' }],
            bucketLabels: { '0-7': '0-7 hari', '8-30': '8-30 hari', '>30': 'di atas 30 hari' },
        };
    });

    it('menampilkan ringkasan, tabel umur, dan tautan detail invoice', () => {
        render(<ReceivablesIndex />);

        expect(screen.getByRole('heading', { level: 1, name: 'Piutang' })).toBeInTheDocument();
        expect(screen.getByText('Rp 700.000')).toBeInTheDocument();
        expect(screen.getByText('2 invoice belum lunas')).toBeInTheDocument();
        expect(screen.getAllByText('INV-B').length).toBeGreaterThanOrEqual(1);
        expect(screen.getAllByText('8 hari').length).toBeGreaterThanOrEqual(1);
        expect(screen.getAllByText('8-30 hari').length).toBeGreaterThanOrEqual(1);
        expect(screen.getAllByText('Lewat 1 hari').length).toBeGreaterThanOrEqual(1);

        fireEvent.click(screen.getAllByText('INV-B')[0]);
        expect(visitMock).toHaveBeenCalledWith('/dokumen/2');
    });

    it('mengirim filter kelompok umur ke server', () => {
        render(<ReceivablesIndex />);

        fireEvent.click(screen.getAllByRole('button', { name: /8-30 hari/ })[0]);

        expect(getMock).toHaveBeenCalledWith(
            '/piutang',
            { bucket: '8-30' },
            expect.objectContaining({ preserveState: true }),
        );
    });
});
