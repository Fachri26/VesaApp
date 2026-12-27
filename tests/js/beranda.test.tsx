// @vitest-environment jsdom
import { render, screen } from '@testing-library/react';
import { beforeEach, describe, expect, it, vi } from 'vitest';

let pageProps: Record<string, unknown> = {};

vi.mock('@inertiajs/react', () => ({
    Link: ({ href, children, ...rest }: { href: string; children: React.ReactNode }) => (
        <a href={href} {...rest}>
            {children}
        </a>
    ),
    router: { get: vi.fn(), post: vi.fn(), visit: vi.fn() },
    usePage: () => ({ props: pageProps }),
}));

import Beranda from '../../resources/js/Pages/Beranda';

describe('Beranda', () => {
    beforeEach(() => {
        pageProps = {
            auth: { user: { id: 1, name: 'Admin Uji', email: 'admin@contoh.test', role: 'admin' } },
            nav: { reviewCount: 1 },
            today: '2026-12-24',
            pending: { expense_waiting: 0, conflict_cases: 1, failed_messages: 0, total: 1 },
            schedules: [
                {
                    id: 1,
                    code: 'J-1',
                    starts_at: '2026-12-24T01:00:00+00:00',
                    job_type: 'laptop_komputer',
                    job_type_label: 'Laptop dan komputer',
                    status: 'terjadwal',
                    status_label: 'Terjadwal',
                    client_name: 'Siti Rahmawati',
                    location: 'Jl. Melati No. 12',
                    problem: 'Servis laptop',
                },
            ],
            overdue: [
                {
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
                },
            ],
            overdue_summary: { total: '500000', count: 1, max_days_overdue: 1 },
            supplier_debt: {
                total: '100000',
                count: 2,
                items: [
                    {
                        id: 5,
                        supplier: 'Toko Kabel',
                        item_name: 'Kabel LAN',
                        spent_on: '2026-12-04',
                        amount: '60000',
                    },
                ],
            },
        };
    });

    it('menampilkan perlu ditinjau, jadwal hari ini, tagihan lewat jatuh tempo, dan utang pemasok', () => {
        render(<Beranda />);

        expect(screen.getByRole('heading', { level: 1, name: 'Beranda' })).toBeInTheDocument();
        expect(screen.getByText('1 entri')).toBeInTheDocument();
        expect(screen.getByRole('link', { name: 'Tinjau' })).toHaveAttribute('href', '/perlu-ditinjau');
        expect(screen.getByText('08.00 WIB')).toBeInTheDocument();
        expect(screen.getByText('Siti Rahmawati')).toBeInTheDocument();
        expect(screen.getAllByText('Rp 500.000').length).toBeGreaterThanOrEqual(1);
        expect(screen.getByText('Lewat 1 hari')).toBeInTheDocument();
        expect(screen.getByText('Rp 100.000')).toBeInTheDocument();
        expect(screen.getByText('2 pengeluaran belum dibayar')).toBeInTheDocument();
        expect(screen.getByText('Toko Kabel')).toBeInTheDocument();
    });
});
