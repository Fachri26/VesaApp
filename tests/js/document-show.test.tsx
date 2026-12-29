// @vitest-environment jsdom
import { fireEvent, render, screen, within } from '@testing-library/react';
import { beforeEach, describe, expect, it, vi } from 'vitest';

const postMock = vi.fn();

const baseDocument = {
    id: 41,
    type: 'invoice',
    number: null as string | null,
    display_number: 'Draft',
    status: 'Draft',
    version: 1,
    locked: false,
    is_draft: true,
    is_unlocked: false,
    can_finalize: true,
    can_edit: true,
    can_delete: true,
    can_convert: false,
    subject: 'Servis komputer dan jaringan',
    job_location: 'Klinik Sehat',
    issued_on: '2026-12-12',
    due_on: '2026-12-19',
    work_completed_on: '2026-12-11',
    valid_until: null,
    estimated_days: null,
    payment_terms: null,
    warranty: null,
    notes: null,
    discount: 0,
    total: 1_250_000,
    finalized_at: null,
    finalized_by: null,
    unlocked_at: null,
    unlocked_by: null,
    client: { id: 3, name: 'Klinik Sehat', address: 'Jl. Melati 1' },
    contact: { id: 4, name: 'Budi', phone: '081200000000' },
    schedule: { id: 12, code: 'J-12', status: 'selesai', location: 'Klinik Sehat', starts_at: null, completed_on: '2026-12-11' },
};

const props = {
    auth: { user: { id: 1, name: 'Admin', email: 'admin@contoh.test', role: 'admin' } },
    nav: { reviewCount: 0 },
    document: baseDocument,
    items: [
        { type: 'jasa', description: 'Servis komputer', qty: '1', unit: 'unit', unit_price: 350_000, amount: 350_000, position: 0 },
        { type: 'jasa', description: 'Perbaikan jaringan', qty: '1', unit: 'unit', unit_price: 500_000, amount: 500_000, position: 1 },
    ],
    totals: { subtotal: 1_250_000, discount: 0, tax: 0, total: 1_250_000 },
    payments: [
        {
            id: 31,
            paid_on: '2026-12-20',
            amount: 500_000,
            method: 'transfer',
            notes: null,
            is_overpayment: false,
            is_reversal: false,
            reversed: false,
            reversal_of_id: null,
            label: 'DP',
            created_at: '2026-12-20T03:15:00Z',
            reversal: null,
        },
    ],
    payment_summary: { net: 500_000, remaining: 750_000, overpaid: 0 },
    versions: [
        { version: 1, label: 'Draft dibuat', actor: null, created_at: '2026-12-12T02:10:00Z' },
    ],
    next_number: 'INV-2026-0043',
    download_url: '/dokumen/41/pdf',
};

vi.mock('@inertiajs/react', () => ({
    Link: ({ href, children, ...rest }: { href: string; children: React.ReactNode }) => (
        <a href={href} {...rest}>
            {children}
        </a>
    ),
    router: {
        post: (...args: unknown[]) => postMock(...args),
    },
    usePage: () => ({ props, flash: {} }),
}));

import DocumentShow from '../../resources/js/Pages/Documents/Show';

describe('Documents/Show', () => {
    beforeEach(() => {
        postMock.mockReset();
    });

    it('menampilkan rincian, pembayaran, versi, dan dialog Finalkan yang menyebut nomor, klien, nominal, akibat', () => {
        render(<DocumentShow />);

        expect(screen.getByRole('heading', { name: 'Draft' })).toBeInTheDocument();
        expect(screen.getByText('Klinik Sehat · Servis komputer dan jaringan · Terbit 12 Desember 2026 · Jatuh tempo 19 Desember 2026')).toBeInTheDocument();
        expect(screen.getByText('Rp 1.250.000')).toBeInTheDocument();
        expect(screen.getAllByText('Rp 500.000').length).toBeGreaterThanOrEqual(1);
        expect(screen.getByText('Rp 750.000')).toBeInTheDocument();
        expect(screen.getByText('Draft dibuat')).toBeInTheDocument();
        expect(screen.getByRole('link', { name: 'Klien Klinik Sehat' })).toHaveAttribute('href', '/klien/3');
        expect(screen.getByRole('link', { name: 'Unduh PDF' })).toHaveAttribute('href', '/dokumen/41/pdf');

        fireEvent.click(screen.getByRole('button', { name: 'Finalkan' }));

        const dialog = screen.getByRole('dialog');
        expect(dialog).toHaveTextContent('Finalkan invoice ini?');
        expect(dialog).toHaveTextContent('Dokumen akan diberi nomor resmi, dikunci, dan PDF-nya dibuat.');
        expect(dialog).toHaveTextContent('Klien');
        expect(dialog).toHaveTextContent('Klinik Sehat');
        expect(dialog).toHaveTextContent('Rp 1.250.000');
        expect(dialog).toHaveTextContent('19 Desember 2026');
        expect(dialog).toHaveTextContent('nomor urut berikutnya, INV-2026-0043, dan tidak bisa dibatalkan');

        fireEvent.click(within(dialog).getByRole('button', { name: 'Ya, finalkan invoice' }));

        expect(postMock).toHaveBeenCalledWith(
            '/dokumen/41/finalkan',
            {},
            expect.objectContaining({ preserveScroll: true }),
        );
    });

    it('dokumen terkunci menampilkan Buka kunci dan dialog alasan yang menyebut nomor, klien, nominal, akibat', () => {
        const original = { ...props.document };

        try {
            Object.assign(props.document, {
                number: 'INV-2026-0041',
                display_number: 'INV-2026-0041',
                status: 'Dibayar sebagian',
                version: 2,
                locked: true,
                is_draft: false,
                can_finalize: false,
                can_edit: false,
                can_unlock: true,
                can_replace: false,
                finalized_at: '2026-12-12T02:42:00Z',
                finalized_by: 'admin@contoh.test',
            });

            render(<DocumentShow />);

            expect(screen.getByRole('heading', { name: 'INV-2026-0041' })).toBeInTheDocument();
            expect(screen.getByText('Dibayar sebagian')).toBeInTheDocument();
            expect(screen.queryByRole('button', { name: 'Finalkan' })).not.toBeInTheDocument();
            expect(screen.getByRole('button', { name: 'Buka kunci' })).toBeEnabled();
            expect(screen.getByRole('button', { name: 'Ganti dengan dokumen baru' })).toBeDisabled();
            expect(screen.getByRole('button', { name: 'Batalkan invoice' })).toBeDisabled();
            expect(screen.getByRole('button', { name: 'Catat pembayaran' })).toBeEnabled();

            fireEvent.click(screen.getByRole('button', { name: 'Buka kunci' }));

            const dialog = screen.getByRole('dialog');
            expect(dialog).toHaveTextContent('Buka kunci invoice ini?');
            expect(dialog).toHaveTextContent('INV-2026-0041');
            expect(dialog).toHaveTextContent('Klinik Sehat');
            expect(dialog).toHaveTextContent('Rp 1.250.000');
            expect(dialog).toHaveTextContent('PDF dan snapshot versi lama tidak ditimpa atau dihapus');

            fireEvent.change(within(dialog).getByLabelText(/Alasan buka kunci/), {
                target: { value: 'pendek' },
            });
            fireEvent.click(within(dialog).getByRole('button', { name: 'Ya, buka kunci invoice' }));
            expect(postMock).not.toHaveBeenCalled();
            expect(within(dialog).getByRole('alert')).toHaveTextContent('minimal 10 karakter');

            fireEvent.change(within(dialog).getByLabelText(/Alasan buka kunci/), {
                target: { value: 'Koreksi harga pekerjaan' },
            });
            fireEvent.click(within(dialog).getByRole('button', { name: 'Ya, buka kunci invoice' }));

            expect(postMock).toHaveBeenCalledWith(
                '/dokumen/41/buka-kunci',
                { reason: 'Koreksi harga pekerjaan' },
                expect.objectContaining({ preserveScroll: true }),
            );
        } finally {
            Object.assign(props.document, original);
        }
    });

    it('menampilkan pesan galat server saat buka kunci ditolak', () => {
        const original = { ...props.document };

        try {
            Object.assign(props.document, {
                number: 'INV-2026-0041',
                display_number: 'INV-2026-0041',
                status: 'Dibayar sebagian',
                version: 2,
                locked: true,
                is_draft: false,
                can_finalize: false,
                can_edit: false,
                can_unlock: true,
                can_replace: false,
                finalized_at: '2026-12-12T02:42:00Z',
                finalized_by: 'admin@contoh.test',
            });

            postMock.mockImplementationOnce(
                (_url: string, _data: unknown, options: { onError?: (errors: Record<string, string>) => void; onFinish?: () => void }) => {
                    options.onError?.({ reason: 'Alasan minimal 10 karakter.' });
                    options.onFinish?.();
                },
            );

            render(<DocumentShow />);

            fireEvent.click(screen.getByRole('button', { name: 'Buka kunci' }));
            const dialog = screen.getByRole('dialog');
            fireEvent.change(within(dialog).getByLabelText(/Alasan buka kunci/), {
                target: { value: 'Alasan sudah cukup panjang' },
            });
            fireEvent.click(within(dialog).getByRole('button', { name: 'Ya, buka kunci invoice' }));

            expect(screen.queryByRole('dialog')).not.toBeInTheDocument();
            expect(screen.getByRole('alert')).toHaveTextContent('Alasan minimal 10 karakter.');
        } finally {
            Object.assign(props.document, original);
        }
    });

    it('invoice Terkirim dapat mencatat pembayaran, menandai menunggu cair, dan membatalkan invoice', () => {
        const originalDocument = { ...props.document };
        const originalSummary = { ...props.payment_summary };
        const originalPayments = props.payments;

        try {
            Object.assign(props.document, {
                number: 'INV-2026-0041',
                display_number: 'INV-2026-0041',
                status: 'Terkirim',
                version: 2,
                locked: true,
                is_draft: false,
                is_unlocked: false,
                can_finalize: false,
                can_edit: false,
                can_unlock: true,
                can_replace: true,
                can_record_payment: true,
                can_mark_waiting: true,
                can_cancel: true,
                finalized_at: '2026-12-12T02:42:00Z',
                finalized_by: 'admin@contoh.test',
            });
            Object.assign(props.payment_summary, { net: 0, remaining: 1_250_000, overpaid: 0, sisa: '1250000', kredit: '0' });
            (props as { payments: typeof originalPayments }).payments = [];

            postMock.mockImplementation(
                (_url: string, _data: unknown, options?: { onSuccess?: () => void; onFinish?: () => void }) => {
                    options?.onSuccess?.();
                    options?.onFinish?.();
                },
            );

            render(<DocumentShow />);

            expect(screen.getByRole('button', { name: 'Batalkan invoice' })).toBeEnabled();
            expect(screen.getByRole('button', { name: 'Tandai menunggu cair' })).toBeEnabled();

            fireEvent.click(screen.getByRole('button', { name: 'Catat pembayaran' }));

            const paymentDialog = screen.getByRole('dialog');
            expect(paymentDialog).toHaveTextContent('Catat pembayaran');
            expect(paymentDialog).toHaveTextContent('Sisa tagihan Rp 1.250.000');

            fireEvent.change(within(paymentDialog).getByLabelText(/Nominal/), { target: { value: '200000' } });
            fireEvent.click(within(paymentDialog).getByRole('button', { name: 'Simpan pembayaran' }));

            expect(postMock).toHaveBeenCalledWith(
                '/dokumen/41/pembayaran',
                expect.objectContaining({
                    amount: '200000',
                    method: 'transfer',
                    as_overpayment: false,
                    confirm_similar: false,
                }),
                expect.objectContaining({ preserveScroll: true }),
            );

            fireEvent.click(screen.getByRole('button', { name: 'Tandai menunggu cair' }));

            expect(postMock).toHaveBeenCalledWith(
                '/dokumen/41/menunggu-cair',
                {},
                expect.objectContaining({ preserveScroll: true }),
            );

            fireEvent.click(screen.getByRole('button', { name: 'Batalkan invoice' }));

            const cancelDialog = screen.getByRole('dialog');
            expect(cancelDialog).toHaveTextContent('Batalkan invoice ini?');
            fireEvent.change(within(cancelDialog).getByLabelText(/Alasan pembatalan/), {
                target: { value: 'Klien membatalkan pekerjaan' },
            });
            fireEvent.click(within(cancelDialog).getByRole('button', { name: 'Ya, batalkan invoice' }));

            expect(postMock).toHaveBeenCalledWith(
                '/dokumen/41/batalkan',
                { reason: 'Klien membatalkan pekerjaan' },
                expect.objectContaining({ preserveScroll: true }),
            );
        } finally {
            Object.assign(props.document, originalDocument);
            Object.assign(props.payment_summary, originalSummary);
            (props as { payments: typeof originalPayments }).payments = originalPayments;
        }
    });

    it('menampilkan dialog kelebihan bayar dan pembayaran mirip lalu mengirim ulang dengan penanda', () => {
        const originalDocument = { ...props.document };

        try {
            Object.assign(props.document, {
                number: 'INV-2026-0041',
                display_number: 'INV-2026-0041',
                status: 'Dibayar sebagian',
                version: 3,
                locked: true,
                is_draft: false,
                is_unlocked: false,
                can_finalize: false,
                can_edit: false,
                can_unlock: true,
                can_replace: false,
            });

            render(<DocumentShow />);

            postMock.mockImplementationOnce(
                (_url: string, _data: unknown, options: { onError?: (errors: Record<string, string>) => void; onFinish?: () => void }) => {
                    options.onError?.({ overpayment: 'Pembayaran melebihi sisa tagihan sebesar Rp 125.000.' });
                    options.onFinish?.();
                },
            );

            fireEvent.click(screen.getByRole('button', { name: 'Catat pembayaran' }));
            let dialog = screen.getByRole('dialog');
            fireEvent.change(within(dialog).getByLabelText(/Nominal/), { target: { value: '500000' } });
            fireEvent.click(within(dialog).getByRole('button', { name: 'Simpan pembayaran' }));

            dialog = screen.getByRole('dialog');
            expect(dialog).toHaveTextContent('Catat sebagai kelebihan bayar?');
            expect(dialog).toHaveTextContent('Rp 125.000');

            postMock.mockImplementationOnce(
                (_url: string, _data: unknown, options: { onSuccess?: () => void; onFinish?: () => void }) => {
                    options.onSuccess?.();
                    options.onFinish?.();
                },
            );
            fireEvent.click(within(dialog).getByRole('button', { name: 'Catat sebagai kelebihan bayar' }));

            expect(postMock).toHaveBeenLastCalledWith(
                '/dokumen/41/pembayaran',
                expect.objectContaining({ amount: '500000', as_overpayment: true }),
                expect.objectContaining({ preserveScroll: true }),
            );

            postMock.mockImplementationOnce(
                (_url: string, _data: unknown, options: { onError?: (errors: Record<string, string>) => void; onFinish?: () => void }) => {
                    options.onError?.({ similar: 'Pembayaran mirip sudah tercatat.' });
                    options.onFinish?.();
                },
            );

            fireEvent.click(screen.getByRole('button', { name: 'Catat pembayaran' }));
            dialog = screen.getByRole('dialog');
            fireEvent.change(within(dialog).getByLabelText(/Nominal/), { target: { value: '200000' } });
            fireEvent.click(within(dialog).getByRole('button', { name: 'Simpan pembayaran' }));

            dialog = screen.getByRole('dialog');
            expect(dialog).toHaveTextContent('Pembayaran mirip terdeteksi');
            fireEvent.click(within(dialog).getByRole('button', { name: 'Tetap simpan' }));

            expect(postMock).toHaveBeenLastCalledWith(
                '/dokumen/41/pembayaran',
                expect.objectContaining({ amount: '200000', confirm_similar: true }),
                expect.objectContaining({ preserveScroll: true }),
            );
        } finally {
            Object.assign(props.document, originalDocument);
        }
    });

    it('tombol Balikkan membuka dialog beralasan dan mengirim permintaan pembalik', () => {
        render(<DocumentShow />);

        fireEvent.click(screen.getByRole('button', { name: 'Balikkan' }));

        const dialog = screen.getByRole('dialog');
        expect(dialog).toHaveTextContent('Balikkan pembayaran ini?');
        expect(dialog).toHaveTextContent('Rp 500.000');

        fireEvent.change(within(dialog).getByLabelText(/Alasan pembalikan/), {
            target: { value: 'Salah nominal pembayaran' },
        });
        fireEvent.click(within(dialog).getByRole('button', { name: 'Ya, balikkan pembayaran' }));

        expect(postMock).toHaveBeenCalledWith(
            '/pembayaran/31/balik',
            { reason: 'Salah nominal pembayaran' },
            expect.objectContaining({ preserveScroll: true }),
        );
    });

    it('dokumen dengan kunci terbuka menampilkan banner, tombol Ubah dokumen, dan Finalkan ulang', () => {
        const original = { ...props.document };

        try {
            Object.assign(props.document, {
                number: 'INV-2026-0041',
                display_number: 'INV-2026-0041',
                status: 'Terkirim',
                version: 3,
                locked: false,
                is_draft: false,
                is_unlocked: true,
                can_finalize: true,
                can_edit: true,
                can_unlock: false,
                can_replace: false,
                unlocked_at: '2026-12-20T03:00:00Z',
                unlocked_by: 'admin@contoh.test',
            });

            render(<DocumentShow />);

            expect(screen.getByRole('status')).toHaveTextContent('Kunci terbuka');
            expect(screen.getByRole('link', { name: 'Ubah dokumen' })).toHaveAttribute('href', '/dokumen/41/ubah');
            expect(screen.getByRole('button', { name: 'Finalkan ulang' })).toBeEnabled();
            expect(screen.queryByRole('button', { name: 'Buka kunci' })).not.toBeInTheDocument();
        } finally {
            Object.assign(props.document, original);
        }
    });
});
