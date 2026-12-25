// @vitest-environment jsdom
import { fireEvent, render, screen, within } from '@testing-library/react';
import { beforeEach, describe, expect, it, vi } from 'vitest';

const postMock = vi.fn();
const getMock = vi.fn();

const props = {
    auth: { user: { id: 1, name: 'Admin', email: 'admin@contoh.test', role: 'admin' } },
    nav: { reviewCount: 0 },
    primary: { id: 1, name: 'Bu Sari', type: 'perorangan', address: 'Jl. Melati 1' },
    candidates: [{ id: 2, name: 'Sari Dewi', type: 'perorangan', address: 'Jl. Melati 1' }],
    duplicate: { id: 2, name: 'Sari Dewi', type: 'perorangan', address: 'Jl. Melati 1' },
    preview: {
        primary: { id: 1, name: 'Bu Sari' },
        duplicate: { id: 2, name: 'Sari Dewi' },
        schedules: [{ id: 10, code: 'J-10', status: 'terjadwal', starts_at: '2026-12-25T03:00:00Z', deleted_at: null }],
        expenses: [{ id: 20, code: 'P-20', amount: 50000, spent_on: '2026-12-25', item_name: 'Kabel' }],
        documents: [{ id: 30, type: 'invoice', subject: 'Draft', issued_on: '2026-12-25', total: 100000, version: 1 }],
        contacts: [{ id: 40, name: 'Rina' }],
        aliases: [],
        open_conflicts: [],
        held_expenses: [],
        held_documents: [],
        counts: { schedules: 1, expenses: 1, documents: 1, contacts: 1, held_expenses: 0, held_documents: 0 },
        rejected_by_k5: false,
    },
    mergeError: null,
};

vi.mock('@inertiajs/react', () => ({
    Link: ({ href, children, ...rest }: { href: string; children: React.ReactNode }) => (
        <a href={href} {...rest}>
            {children}
        </a>
    ),
    router: {
        post: (...args: unknown[]) => postMock(...args),
        get: (...args: unknown[]) => getMock(...args),
    },
    usePage: () => ({ props }),
}));

import ClientMerge from '../../resources/js/Pages/Clients/Merge';

describe('Clients/Merge', () => {
    beforeEach(() => {
        postMock.mockReset();
        getMock.mockReset();
    });

    it('menampilkan pratinjau dan meminta konfirmasi yang menyebut nama kedua klien dan jumlah entri', () => {
        render(<ClientMerge />);

        expect(screen.getByText('Pratinjau: Sari Dewi → Bu Sari')).toBeInTheDocument();
        expect(screen.getByText('Jadwal dipindahkan')).toBeInTheDocument();
        expect(screen.getByText('Pengeluaran bebas dipindahkan')).toBeInTheDocument();
        expect(screen.getByText('Dokumen Draft dipindahkan')).toBeInTheDocument();

        fireEvent.click(screen.getByRole('button', { name: 'Gabungkan klien' }));

        const dialog = screen.getByRole('dialog');
        expect(dialog).toHaveTextContent('Gabungkan Sari Dewi ke Bu Sari?');
        expect(dialog).toHaveTextContent('Semua jadwal (1)');
        expect(dialog).toHaveTextContent('pengeluaran bebas (1)');
        expect(dialog).toHaveTextContent('dokumen Draft (1)');
        expect(dialog).toHaveTextContent('kontak baru (1)');

        fireEvent.click(within(dialog).getByRole('button', { name: 'Gabungkan klien' }));

        expect(postMock).toHaveBeenCalledWith(
            '/klien/1/gabung',
            { duplicate_id: 2 },
            expect.objectContaining({ preserveScroll: true }),
        );
    });

    it('menandai pasangan klien sebagai kasus K5 tanpa memindahkan data', () => {
        render(<ClientMerge />);

        fireEvent.click(screen.getByRole('button', { name: 'Tandai ragu (K5)' }));

        expect(postMock).toHaveBeenCalledWith(
            '/klien/1/gabung/tandai',
            { duplicate_id: 2 },
            expect.objectContaining({ preserveScroll: true }),
        );
    });
});
