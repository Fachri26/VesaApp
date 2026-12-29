// @vitest-environment jsdom
import * as React from 'react';
import { fireEvent, render, screen, within } from '@testing-library/react';
import { beforeEach, describe, expect, it, vi } from 'vitest';

const postMock = vi.fn();
const putMock = vi.fn();
const routerPostMock = vi.fn();
const routerDeleteMock = vi.fn();

let pageProps: Record<string, unknown> = {};

vi.mock('@inertiajs/react', () => ({
    Link: ({ href, children, ...rest }: { href: string; children: React.ReactNode }) => (
        <a href={href} {...rest}>
            {children}
        </a>
    ),
    router: {
        post: (...args: unknown[]) => routerPostMock(...args),
        delete: (...args: unknown[]) => routerDeleteMock(...args),
        reload: vi.fn(),
        visit: vi.fn(),
    },
    usePage: () => ({ props: pageProps, flash: {} }),
    useForm: (initial: Record<string, unknown>) => {
        const [data, setDataState] = React.useState(initial);
        const transformRef = React.useRef((value: Record<string, unknown>) => value);

        const form = {
            data,
            errors: {} as Record<string, string>,
            processing: false,
            setData: (key: string, value: unknown) => {
                setDataState((previous) => ({ ...previous, [key]: value }));
            },
            transform: (callback: (value: Record<string, unknown>) => Record<string, unknown>) => {
                transformRef.current = callback;

                return form;
            },
            post: (url: string, options: unknown) => postMock(url, transformRef.current(data), options),
            put: (url: string, options: unknown) => putMock(url, transformRef.current(data), options),
        };

        return form;
    },
}));

import ReceiptFromPaymentsDialog from '../../resources/js/Components/Payments/ReceiptFromPaymentsDialog';
import ReceiptForm from '../../resources/js/Pages/Documents/ReceiptForm';
import DocumentShow from '../../resources/js/Pages/Documents/Show';

const auth = { user: { id: 1, name: 'Admin', email: 'admin@contoh.test', role: 'admin' } };

const receiptablePayments = [
    {
        id: 31,
        invoice_id: 41,
        paid_on: '2026-12-18',
        amount: 200_000,
        method: 'transfer',
        category: null,
        notes: null,
        is_overpayment: false,
        label: 'DP',
        created_at: '2026-12-18T03:00:00Z',
    },
    {
        id: 32,
        invoice_id: 41,
        paid_on: '2026-12-20',
        amount: 375_000,
        method: 'tunai',
        category: null,
        notes: null,
        is_overpayment: false,
        label: 'Pelunasan',
        created_at: '2026-12-20T03:00:00Z',
    },
];

const invoiceDocument = {
    id: 41,
    type: 'invoice',
    number: 'INV-2026-0041',
    display_number: 'INV-2026-0041',
    status: 'Lunas',
    version: 4,
    locked: true,
    is_draft: false,
    is_unlocked: false,
    can_finalize: false,
    can_edit: false,
    can_unlock: true,
    can_replace: false,
    can_record_payment: false,
    can_mark_waiting: false,
    can_cancel: false,
    can_delete: false,
    can_convert: false,
    subject: 'Servis komputer dan jaringan',
    job_location: 'Klinik Sehat',
    issued_on: '2026-12-10',
    due_on: '2026-12-17',
    work_completed_on: '2026-12-09',
    valid_until: null,
    estimated_days: null,
    payment_terms: null,
    warranty: null,
    notes: null,
    discount: 25_000,
    total: 575_000,
    finalized_at: '2026-12-10T02:42:00Z',
    finalized_by: 'admin@contoh.test',
    unlocked_at: null,
    unlocked_by: null,
    client: { id: 3, name: 'Klinik Sehat', address: 'Jl. Melati 1' },
    contact: { id: 4, name: 'Budi', phone: '081200000000' },
    schedule: null,
};

const receiptDocument = {
    ...invoiceDocument,
    id: 77,
    type: 'receipt',
    number: 'KW-001/VC/XII/2026',
    display_number: 'KW-001/VC/XII/2026',
    status: 'Terbit',
    version: 2,
    can_unlock: true,
    can_replace: false,
    can_cancel: true,
    can_record_payment: false,
    can_mark_waiting: false,
    receipt_details: { payer_name: null, category: null, method: 'Campuran' },
    has_linked_payments: true,
    has_reversed_payment: true,
    payment_warning:
        'Pembayaran yang dirujuk kwitansi ini telah dibalik. Kwitansi tetap berlaku sebagai dokumen historis dan tidak berubah.',
    issued_on: '2026-12-25',
    due_on: null,
    total: 575_000,
};

const receiptPayments = [
    {
        id: 31,
        paid_on: '2026-12-18',
        amount: 200_000,
        method: 'transfer',
        category: null,
        notes: null,
        is_overpayment: false,
        is_reversal: false,
        reversed: true,
        label: 'Dibatalkan',
        invoice_id: 41,
        invoice_number: 'INV-2026-0041',
        created_at: '2026-12-18T03:00:00Z',
        reversal: {
            id: 33,
            paid_on: '2026-12-24',
            notes: 'Pembayaran dikembalikan ke klien',
            created_at: '2026-12-24T03:00:00Z',
        },
    },
];

function showProps(document: Record<string, unknown>, overrides: Record<string, unknown> = {}) {
    return {
        auth,
        nav: { reviewCount: 0 },
        document,
        items: [],
        totals: { subtotal: 575_000, discount: 0, tax: 0, total: 575_000 },
        payments: [],
        receipt_payments: [],
        receiptable_payments: [],
        payment_summary: { net: 575_000, remaining: 0, overpaid: 0, sisa: '0', kredit: '0' },
        versions: [{ version: 1, label: 'Draft dibuat', actor: null, created_at: '2026-12-10T02:10:00Z' }],
        next_number: null,
        download_url: `/dokumen/${document.id}/pdf`,
        today: '2026-12-25',
        ...overrides,
    };
}

describe('ReceiptFromPaymentsDialog', () => {
    it('memilih pembayaran, menghitung total, dan mengirim payment_ids', () => {
        const onSubmit = vi.fn();

        render(
            <ReceiptFromPaymentsDialog
                open
                invoiceNumber="INV-2026-0041"
                payments={receiptablePayments}
                defaultIssuedOn="2026-12-25"
                onCancel={() => {}}
                onSubmit={onSubmit}
            />,
        );

        expect(screen.getByRole('dialog')).toHaveTextContent('Kwitansi dari pembayaran');
        expect(screen.getByRole('dialog')).toHaveTextContent('INV-2026-0041');

        fireEvent.click(screen.getByLabelText(/Rp 200.000/));
        fireEvent.click(screen.getByLabelText(/Rp 375.000/));
        expect(screen.getByText('Rp 575.000')).toBeInTheDocument();

        fireEvent.change(screen.getByLabelText(/Untuk pembayaran/), {
            target: { value: 'Pelunasan servis' },
        });
        fireEvent.click(screen.getByRole('button', { name: 'Buat draft kwitansi' }));

        expect(onSubmit).toHaveBeenCalledWith({
            payment_ids: [31, 32],
            issued_on: '2026-12-25',
            subject: 'Pelunasan servis',
            notes: '',
        });
    });

    it('menolak kirim tanpa memilih pembayaran', () => {
        const onSubmit = vi.fn();

        render(
            <ReceiptFromPaymentsDialog
                open
                payments={receiptablePayments}
                defaultIssuedOn="2026-12-25"
                onCancel={() => {}}
                onSubmit={onSubmit}
            />,
        );

        fireEvent.click(screen.getByRole('button', { name: 'Buat draft kwitansi' }));

        expect(screen.getByRole('alert')).toHaveTextContent('Pilih minimal satu pembayaran.');
        expect(onSubmit).not.toHaveBeenCalled();
    });
});

describe('Documents/Show kwitansi', () => {
    beforeEach(() => {
        postMock.mockReset();
        putMock.mockReset();
        routerPostMock.mockReset();
        routerDeleteMock.mockReset();
    });

    it('menampilkan data kwitansi, peringatan pembayaran dibalik, dan pembatalan beralasan', () => {
        pageProps = showProps(receiptDocument, {
            receipt_payments: receiptPayments,
            payment_summary: { net: 575_000, remaining: 0, overpaid: 0, sisa: '0', kredit: '0' },
        });

        routerPostMock.mockImplementation(
            (_url: string, _data: unknown, options?: { onSuccess?: () => void; onFinish?: () => void }) => {
                options?.onSuccess?.();
                options?.onFinish?.();
            },
        );

        render(<DocumentShow />);

        expect(screen.getByRole('heading', { name: 'KW-001/VC/XII/2026' })).toBeInTheDocument();
        expect(screen.getAllByText(/Pembayaran yang dirujuk kwitansi ini telah dibalik/).length).toBeGreaterThanOrEqual(1);
        expect(screen.getByText('Terima dari')).toBeInTheDocument();
        expect(screen.getByText('Klinik Sehat')).toBeInTheDocument();
        expect(screen.getByText('Metode pembayaran')).toBeInTheDocument();
        expect(screen.getAllByText('Campuran').length).toBeGreaterThanOrEqual(1);
        expect(screen.getByText('Pembayaran dirujuk')).toBeInTheDocument();
        expect(screen.getByText(/Pembayaran telah dibalik/)).toBeInTheDocument();
        expect(screen.queryByRole('button', { name: 'Catat pembayaran' })).not.toBeInTheDocument();
        expect(screen.queryByRole('button', { name: 'Buat kwitansi' })).not.toBeInTheDocument();

        fireEvent.click(screen.getByRole('button', { name: 'Batalkan kwitansi' }));

        const dialog = screen.getByRole('dialog');
        expect(dialog).toHaveTextContent('Batalkan kwitansi ini?');
        expect(dialog).toHaveTextContent('tidak dibalik otomatis');

        fireEvent.change(within(dialog).getByLabelText(/Alasan pembatalan/), {
            target: { value: 'Kwitansi salah nama penerima' },
        });
        fireEvent.click(within(dialog).getByRole('button', { name: 'Ya, batalkan kwitansi' }));

        expect(routerPostMock).toHaveBeenCalledWith(
            '/dokumen/77/batalkan',
            { reason: 'Kwitansi salah nama penerima' },
            expect.objectContaining({ preserveScroll: true }),
        );
    });

    it('kwitansi yang dapat disunting menautkan Ubah dokumen ke form kwitansi', () => {
        pageProps = showProps({
            ...receiptDocument,
            status: 'Draft',
            number: null,
            display_number: 'Draft',
            locked: false,
            is_draft: true,
            can_finalize: true,
            can_edit: true,
            can_unlock: false,
            can_cancel: false,
            has_reversed_payment: false,
            payment_warning: null,
        });

        render(<DocumentShow />);

        expect(screen.getByRole('link', { name: 'Ubah draft' })).toHaveAttribute(
            'href',
            '/dokumen/kwitansi/77/ubah',
        );
    });

    it('invoice dengan pembayaran dapat membuat kwitansi dari dialog pembayaran', () => {
        pageProps = showProps(invoiceDocument, {
            receiptable_payments: receiptablePayments,
        });

        routerPostMock.mockImplementation(
            (_url: string, _data: unknown, options?: { onSuccess?: () => void; onFinish?: () => void }) => {
                options?.onSuccess?.();
                options?.onFinish?.();
            },
        );

        render(<DocumentShow />);

        fireEvent.click(screen.getByRole('button', { name: 'Buat kwitansi' }));

        const dialog = screen.getByRole('dialog');
        expect(dialog).toHaveTextContent('Kwitansi dari pembayaran');

        fireEvent.click(within(dialog).getByLabelText(/Rp 200.000/));
        fireEvent.click(within(dialog).getByRole('button', { name: 'Buat draft kwitansi' }));

        expect(routerPostMock).toHaveBeenCalledWith(
            '/dokumen/41/kwitansi-dari-pembayaran',
            {
                payment_ids: [31],
                issued_on: '2026-12-25',
                subject: '',
                notes: '',
            },
            expect.objectContaining({ preserveScroll: true }),
        );
    });
});

describe('Documents/ReceiptForm', () => {
    beforeEach(() => {
        postMock.mockReset();
        putMock.mockReset();
        routerPostMock.mockReset();
        routerDeleteMock.mockReset();
    });

    it('membuat draft kwitansi langsung dengan nominal tanpa item', () => {
        pageProps = {
            auth,
            nav: { reviewCount: 0 },
            document: null,
            type: 'receipt',
            clients: [{ id: 5, name: 'Klinik Sehat', is_active: true }],
            defaults: { issued_on: '2026-12-25', notes: null, discount: '0' },
            categories: [
                { value: 'penjualan_langsung', label: 'Penjualan langsung' },
                { value: 'servis_langsung', label: 'Servis langsung' },
            ],
            itemTypes: [
                { value: 'jasa', label: 'Jasa' },
                { value: 'sparepart', label: 'Sparepart' },
            ],
            unitSuggestions: ['unit'],
            itemSuggestions: [],
            today: '2026-12-25',
        };

        render(<ReceiptForm />);

        fireEvent.change(screen.getByLabelText(/Terima dari/), { target: { value: 'Budi Santoso' } });
        fireEvent.change(screen.getByLabelText(/^Kategori/), { target: { value: 'servis_langsung' } });
        fireEvent.change(screen.getByLabelText(/Metode pembayaran/), { target: { value: 'tunai' } });
        fireEvent.change(screen.getByLabelText(/Untuk pembayaran/), { target: { value: 'Perbaikan laptop' } });
        fireEvent.change(screen.getByLabelText(/Nominal kwitansi/), { target: { value: '300000' } });

        fireEvent.submit(document.getElementById('receipt-form') as HTMLFormElement);

        expect(postMock).toHaveBeenCalledWith(
            '/dokumen/kwitansi',
            expect.objectContaining({
                issued_on: '2026-12-25',
                payer_name: 'Budi Santoso',
                category: 'servis_langsung',
                method: 'tunai',
                subject: 'Perbaikan laptop',
                amount: '300000',
                items: [],
            }),
            expect.objectContaining({ preserveScroll: true }),
        );
    });

    it('menyunting kwitansi dari invoice hanya mengirim field yang boleh diubah dan menangani pembayaran mirip', () => {
        pageProps = {
            auth,
            nav: { reviewCount: 0 },
            document: {
                id: 88,
                type: 'receipt',
                number: null,
                display_number: 'Draft',
                status: 'Draft',
                version: 1,
                locked: false,
                is_draft: true,
                is_unlocked: false,
                can_finalize: true,
                can_edit: true,
                can_delete: true,
                source: 'from_invoice',
                subject: 'Pelunasan pembayaran invoice INV-2026-0041',
                issued_on: '2026-12-25',
                notes: null,
                discount: 0,
                total: 575_000,
                client_id: 3,
                contact_id: 4,
                schedule_id: null,
                client: { id: 3, name: 'Klinik Sehat' },
                receipt_details: { payer_name: null, category: null, method: 'Campuran' },
                linked_payments: [
                    {
                        id: 31,
                        paid_on: '2026-12-18',
                        amount: 200_000,
                        method: 'transfer',
                        notes: null,
                        label: 'DP',
                        invoice_id: 41,
                        invoice_number: 'INV-2026-0041',
                    },
                    {
                        id: 32,
                        paid_on: '2026-12-20',
                        amount: 375_000,
                        method: 'tunai',
                        notes: null,
                        label: 'Pelunasan',
                        invoice_id: 41,
                        invoice_number: 'INV-2026-0041',
                    },
                ],
                has_linked_payments: true,
                items: [],
                totals: { subtotal: 575_000, discount: 0, tax: 0, total: 575_000 },
            },
            type: 'receipt',
            clients: [],
            defaults: { issued_on: '2026-12-25', notes: null, discount: '0' },
            categories: [
                { value: 'penjualan_langsung', label: 'Penjualan langsung' },
                { value: 'servis_langsung', label: 'Servis langsung' },
            ],
            itemTypes: [{ value: 'jasa', label: 'Jasa' }],
            unitSuggestions: ['unit'],
            itemSuggestions: [],
            today: '2026-12-25',
        };

        routerPostMock.mockImplementationOnce(
            (_url: string, _data: unknown, options: { onError?: (errors: Record<string, string>) => void; onFinish?: () => void }) => {
                options.onError?.({ similar: 'Pembayaran mirip sudah tercatat.' });
                options.onFinish?.();
            },
        );
        routerPostMock.mockImplementationOnce(
            (_url: string, _data: unknown, options: { onSuccess?: () => void; onFinish?: () => void }) => {
                options.onSuccess?.();
                options.onFinish?.();
            },
        );

        render(<ReceiptForm />);

        expect(screen.getByText(/Kwitansi ini dibuat dari pembayaran invoice/)).toBeInTheDocument();
        expect(screen.queryByLabelText(/Terima dari/)).not.toBeInTheDocument();
        expect(screen.queryByRole('button', { name: 'Tambah baris' })).not.toBeInTheDocument();
        expect(screen.getByText('DP')).toBeInTheDocument();
        expect(screen.getByText('Pelunasan')).toBeInTheDocument();

        fireEvent.click(screen.getByRole('button', { name: 'Finalkan' }));
        const finalizeDialog = screen.getByRole('dialog');
        expect(finalizeDialog).toHaveTextContent('Finalkan kwitansi ini?');
        fireEvent.click(within(finalizeDialog).getByRole('button', { name: 'Ya, finalkan kwitansi' }));

        expect(routerPostMock).toHaveBeenCalledWith(
            '/dokumen/kwitansi/88/finalkan',
            {},
            expect.objectContaining({ preserveScroll: true }),
        );

        const similarDialog = screen.getByRole('dialog');
        expect(similarDialog).toHaveTextContent('Pembayaran mirip terdeteksi');
        fireEvent.click(within(similarDialog).getByRole('button', { name: 'Tetap simpan' }));

        expect(routerPostMock).toHaveBeenLastCalledWith(
            '/dokumen/kwitansi/88/finalkan',
            { confirm_similar: true },
            expect.objectContaining({ preserveScroll: true }),
        );
    });

    it('kwitansi terkunci menampilkan tautan ke halaman detail', () => {
        pageProps = {
            auth,
            nav: { reviewCount: 0 },
            document: {
                id: 88,
                type: 'receipt',
                number: 'KW-001/VC/XII/2026',
                display_number: 'KW-001/VC/XII/2026',
                status: 'Terbit',
                version: 2,
                locked: true,
                is_draft: false,
                is_unlocked: false,
                can_finalize: false,
                can_edit: false,
                can_delete: false,
                source: 'from_invoice',
                subject: 'Pelunasan pembayaran invoice INV-2026-0041',
                issued_on: '2026-12-25',
                notes: null,
                discount: 0,
                total: 575_000,
                client_id: 3,
                contact_id: 4,
                schedule_id: null,
                client: { id: 3, name: 'Klinik Sehat' },
                receipt_details: { payer_name: null, category: null, method: 'Campuran' },
                linked_payments: [],
                has_linked_payments: false,
                items: [],
                totals: { subtotal: 575_000, discount: 0, tax: 0, total: 575_000 },
            },
            type: 'receipt',
            clients: [],
            defaults: { issued_on: '2026-12-25', notes: null, discount: '0' },
            categories: [
                { value: 'penjualan_langsung', label: 'Penjualan langsung' },
                { value: 'servis_langsung', label: 'Servis langsung' },
            ],
            itemTypes: [{ value: 'jasa', label: 'Jasa' }],
            unitSuggestions: ['unit'],
            itemSuggestions: [],
            today: '2026-12-25',
        };

        render(<ReceiptForm />);

        expect(screen.getByRole('link', { name: 'Lihat detail' })).toHaveAttribute('href', '/dokumen/88');
        expect(screen.queryByRole('button', { name: 'Simpan draft' })).not.toBeInTheDocument();
    });
});
