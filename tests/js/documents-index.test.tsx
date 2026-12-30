// @vitest-environment jsdom
import * as React from 'react';
import { fireEvent, render, screen, within } from '@testing-library/react';
import { beforeEach, describe, expect, it, vi } from 'vitest';

const visitMock = vi.fn();

vi.mock('@inertiajs/react', () => ({
    Link: ({ href, children, ...rest }: { href: string; children: React.ReactNode }) => (
        <a href={href} {...rest}>
            {children}
        </a>
    ),
    router: {
        get: vi.fn(),
        visit: (...args: unknown[]) => visitMock(...args),
    },
    usePage: () => ({
        props: {
            auth: { user: { id: 1, name: 'Admin', email: 'admin@contoh.test', role: 'admin' } },
            nav: { reviewCount: 0 },
            filters: { tab: 'kwitansi', search: '', status: 'semua', from: '', to: '' },
            documents: {
                data: [
                    {
                        id: 12,
                        type: 'receipt',
                        number: 'KW-001/VC/XII/2026',
                        display_number: 'KW-001/VC/XII/2026',
                        status: 'Terbit',
                        client_id: 3,
                        client_name: 'Klinik Sehat',
                        subject: 'Servis laptop',
                        issued_on: '2026-12-25',
                        due_on: null,
                        total: 575_000,
                        version: 2,
                        locked: true,
                        can_convert: false,
                    },
                ],
                current_page: 1,
                last_page: 1,
                per_page: 15,
                total: 1,
            },
            counts: { penawaran: 0, invoice: 0, kwitansi: 1 },
            statusOptions: ['Terbit'],
            canCreate: true,
        },
    }),
}));

vi.mock('../../resources/js/Layouts/AppLayout', () => ({
    default: ({ children }: { children: React.ReactNode }) => <div>{children}</div>,
}));

import DocumentsIndex from '../../resources/js/Pages/Documents/Index';

describe('Documents/Index', () => {
    beforeEach(() => {
        visitMock.mockReset();
    });

    it('membuka halaman detail dokumen saat baris diklik', () => {
        render(<DocumentsIndex />);

        const table = screen.getByRole('table');
        fireEvent.click(within(table).getByText('Klinik Sehat'));

        expect(visitMock).toHaveBeenCalledWith('/dokumen/12');
    });
});
