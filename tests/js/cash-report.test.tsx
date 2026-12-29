// @vitest-environment jsdom
import { render } from '@testing-library/react';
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

import CashReportIndex from '../../resources/js/Pages/CashReport/Index';

describe('Rekap kas', () => {
    beforeEach(() => {
        pageProps = {
            auth: { user: { id: 1, name: 'Admin Uji', email: 'admin@contoh.test', role: 'admin' } },
            nav: { reviewCount: 0 },
            bulan: '2026-12',
            prevBulan: '2026-11',
            nextBulan: '2027-01',
            report: {
                year: 2026,
                month: 12,
                label: 'Desember 2026',
                bulan: '2026-12',
                income: '3450000',
                expense: '1480000',
                net: '1970000',
                payment_count: 4,
                expense_count: 9,
                daily: [
                    { day: 1, date: '2026-12-01', income: '900000', expense: '200000' },
                    { day: 8, date: '2026-12-08', income: '800000', expense: '300000' },
                    { day: 15, date: '2026-12-15', income: '1000000', expense: '500000' },
                    { day: 22, date: '2026-12-22', income: '750000', expense: '480000' },
                ],
                categories: [],
                income_sources: [],
                pending: { expense_waiting: 0, conflict_cases: 0, failed_messages: 0, total: 0 },
            },
        };
    });

    it('memakai batang biru solid untuk uang masuk dan biru garis-garis untuk uang keluar', () => {
        const { container } = render(<CashReportIndex />);

        const pattern = container.querySelector('#cash-expense-stripes');
        expect(pattern).not.toBeNull();
        expect(pattern?.querySelector('rect.text-accent-soft')).not.toBeNull();
        expect(pattern?.querySelector('rect.text-accent')).not.toBeNull();

        const incomeBars = container.querySelectorAll('path.text-primary');
        const expenseBars = container.querySelectorAll('path[fill="url(#cash-expense-stripes)"]');
        expect(incomeBars.length).toBeGreaterThan(0);
        expect(expenseBars.length).toBeGreaterThan(0);

        const legendSwatches = container.querySelectorAll('span[aria-hidden="true"].rounded-pill');
        expect(legendSwatches[0]?.className).toContain('bg-primary');
        expect(legendSwatches[1]?.getAttribute('style') ?? '').toContain('repeating-linear-gradient');
        expect(container.querySelector('.text-success-fg, .text-danger-solid')).toBeNull();
    });
});
