// @vitest-environment jsdom
import * as React from 'react';
import { fireEvent, render, screen, within } from '@testing-library/react';
import { beforeEach, describe, expect, it, vi } from 'vitest';

const routerGetMock = vi.fn();
const routerPostMock = vi.fn();
const routerDeleteMock = vi.fn();
const formPostMock = vi.fn();
const formPutMock = vi.fn();

let pageProps: Record<string, unknown> = {};

vi.mock('@inertiajs/react', () => ({
    Link: ({ href, children, ...rest }: { href: string; children: React.ReactNode }) => (
        <a href={href} {...rest}>
            {children}
        </a>
    ),
    router: {
        get: (...args: unknown[]) => routerGetMock(...args),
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
            post: (url: string, options: unknown) => formPostMock(url, transformRef.current(data), options),
            put: (url: string, options: unknown) => formPutMock(url, transformRef.current(data), options),
        };

        return form;
    },
}));

import MarginPanel from '../../resources/js/Components/Documents/MarginPanel';
import ExpensesIndex from '../../resources/js/Pages/Expenses/Index';
import DocumentForm from '../../resources/js/Pages/Documents/Form';
import DocumentShow from '../../resources/js/Pages/Documents/Show';

const auth = { user: { id: 1, name: 'Admin', email: 'admin@contoh.test', role: 'admin' } };
const nav = { reviewCount: 0 };

const marginData = {
    document_id: 41,
    items: [
        {
            position: 0,
            description: 'RAM 8GB',
            type: 'sparepart',
            qty: '1',
            unit_price: 400000,
            revenue: 400000,
            cost: 300000,
            margin: 100000,
            margin_percent: '25.0',
            has_cost: true,
        },
        {
            position: 1,
            description: 'Instalasi',
            type: 'jasa',
            qty: '1',
            unit_price: 200000,
            revenue: 200000,
            cost: 0,
            margin: 200000,
            margin_percent: '100.0',
            has_cost: false,
        },
    ],
    subtotal: 600000,
    discount: 25000,
    total_modal: 300000,
    dasar: 575000,
    laba_kotor: 275000,
    persen: '47.8',
};

const showDocument = {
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
    discount: 25000,
    total: 575000,
    finalized_at: null,
    finalized_by: null,
    unlocked_at: null,
    unlocked_by: null,
    client: { id: 3, name: 'Klinik Sehat', address: 'Jl. Melati 1' },
    contact: { id: 4, name: 'Budi', phone: '081200000000' },
    schedule: null,
};

function showProps(overrides: Record<string, unknown> = {}): Record<string, unknown> {
    return {
        auth,
        nav,
        document: showDocument,
        items: [
            { type: 'sparepart', description: 'RAM 8GB', qty: '1', unit: 'pcs', unit_price: 400000, amount: 400000, position: 0 },
            { type: 'jasa', description: 'Instalasi', qty: '1', unit: 'unit', unit_price: 200000, amount: 200000, position: 1 },
        ],
        totals: { subtotal: 600000, discount: 25000, tax: 0, total: 575000 },
        payments: [],
        payment_summary: { net: 0, remaining: 575000, overpaid: 0, sisa: '575000', kredit: '0' },
        versions: [{ version: 1, label: 'Draft dibuat', actor: null, created_at: '2026-12-12T02:10:00Z' }],
        next_number: 'INV-2026-0043',
        download_url: '/dokumen/41/pdf',
        today: '2026-12-25',
        ...overrides,
    };
}

function expenseRow(overrides: Record<string, unknown> = {}): Record<string, unknown> {
    return {
        id: 11,
        code: 'P-11',
        category_id: 1,
        category_name: 'sparepart',
        client_id: 3,
        client_name: 'Klinik Sehat',
        schedule_id: null,
        schedule_code: null,
        amount: 250000,
        spent_on: '2026-12-20',
        paid_on: '2026-12-20',
        item_name: 'RAM 8GB',
        supplier: 'Toko Sinar Jaya',
        notes: null,
        status: 'sudah_dibayar',
        status_key: 'belum_ditagihkan',
        status_label: 'Belum ditagihkan',
        version: 1,
        document_item_id: null,
        document_status: null,
        locked: false,
        ...overrides,
    };
}

function expensesProps(overrides: Record<string, unknown> = {}): Record<string, unknown> {
    return {
        auth,
        nav,
        filters: {
            tab: 'belum_ditagihkan',
            search: '',
            from: '',
            to: '',
            category_id: '',
            client_id: '',
            status: 'semua',
        },
        expenses: {
            data: [expenseRow(), expenseRow({ id: 12, code: 'P-12', item_name: 'SSD 512GB', amount: 150000 })],
            current_page: 1,
            last_page: 1,
            per_page: 15,
            total: 2,
        },
        total: '400000',
        selection: { ids: [11, 12], total: '400000', count: 2 },
        counts: { semua: 2, belum_ditagihkan: 2, utang: 0 },
        categories: [{ id: 1, name: 'sparepart', is_active: true }],
        clients: [{ id: 3, name: 'Klinik Sehat' }],
        ...overrides,
    };
}

describe('T-052 belum ditagihkan dan margin internal', () => {
    beforeEach(() => {
        routerGetMock.mockReset();
        routerPostMock.mockReset();
        routerDeleteMock.mockReset();
        formPostMock.mockReset();
        formPutMock.mockReset();
        pageProps = {};
    });

    it('menampilkan panel margin internal di detail dokumen dan menyembunyikannya bila tidak ada data', () => {
        pageProps = showProps({ margin: marginData });
        render(<DocumentShow />);

        const panel = screen.getByRole('region', { name: 'Margin internal' });
        expect(within(panel).getByText('Internal — tidak dicetak di dokumen')).toBeInTheDocument();
        expect(within(panel).getByText('RAM 8GB')).toBeInTheDocument();
        expect(within(panel).getByText('25.0%')).toBeInTheDocument();
        expect(within(panel).getByText('belum ada modal')).toBeInTheDocument();
        expect(within(panel).getByText('Total modal')).toBeInTheDocument();
        expect(within(panel).getByText('Laba kotor')).toBeInTheDocument();
        expect(within(panel).getAllByText('Rp 275.000').length).toBeGreaterThanOrEqual(1);
        expect(within(panel).getByText('47.8%')).toBeInTheDocument();
    });

    it('tidak menampilkan panel margin bila props margin null', () => {
        pageProps = showProps({ margin: null });
        render(<DocumentShow />);

        expect(screen.queryByRole('region', { name: 'Margin internal' })).not.toBeInTheDocument();
        expect(screen.queryByText('Internal — tidak dicetak di dokumen')).not.toBeInTheDocument();
    });

    it('menampilkan total pilihan, mengirim pilihan, dan tombol Buat invoice/penawaran', () => {
        pageProps = expensesProps();
        render(<ExpensesIndex />);

        expect(screen.getByText('2 dipilih · total pilihan (harga beli internal, tidak diisikan ke harga jual)')).toBeInTheDocument();
        expect(screen.getAllByText('Rp 400.000').length).toBeGreaterThanOrEqual(2);

        const checkboxes = screen.getAllByLabelText('Pilih RAM 8GB');
        fireEvent.click(checkboxes[0]);

        expect(routerGetMock).toHaveBeenCalledWith(
            '/pengeluaran',
            expect.objectContaining({ tab: 'belum_ditagihkan', selected: [12] }),
            expect.objectContaining({ preserveState: true, only: ['selection'] }),
        );

        fireEvent.click(screen.getByRole('button', { name: 'Buat invoice' }));
        expect(routerPostMock).toHaveBeenCalledWith('/pengeluaran/tagihkan', {
            type: 'invoice',
            expense_ids: [12],
        });

        fireEvent.click(screen.getByRole('button', { name: 'Buat penawaran' }));
        expect(routerPostMock).toHaveBeenCalledWith('/pengeluaran/tagihkan', {
            type: 'quote',
            expense_ids: [12],
        });
    });

    it('menampilkan pesan penolakan klien berbeda dan menonaktifkan tombol tanpa pilihan', () => {
        pageProps = expensesProps({
            selection: { ids: [], total: '0', count: 0 },
            errors: { expense_ids: 'Semua pengeluaran terpilih harus milik klien yang sama.' },
        });
        render(<ExpensesIndex />);

        expect(screen.getByRole('alert')).toHaveTextContent('Semua pengeluaran terpilih harus milik klien yang sama.');
        expect(screen.getByRole('button', { name: 'Buat invoice' })).toBeDisabled();
        expect(screen.getByRole('button', { name: 'Buat penawaran' })).toBeDisabled();
    });

    it('prefill form invoice membawa expense_ids tanpa nominal beli dan mengirimnya saat simpan draft', () => {
        pageProps = {
            auth,
            nav,
            document: null,
            type: 'invoice',
            clients: [
                {
                    id: 3,
                    name: 'Klinik Sehat',
                    address: 'Jl. Melati 1',
                    default_due_days: 7,
                    is_active: true,
                    contacts: [{ id: 4, name: 'Budi' }],
                },
            ],
            schedules: [],
            defaults: {
                issued_on: '2026-12-22',
                due_days: 7,
                valid_days: 14,
                notes: null,
                payment_terms: null,
                warranty: null,
            },
            itemTypes: [
                { value: 'jasa', label: 'Jasa' },
                { value: 'sparepart', label: 'Sparepart' },
            ],
            unitSuggestions: ['pcs', 'unit'],
            itemSuggestions: [],
            prefill: {
                client_id: 3,
                schedule_id: null,
                items: [
                    {
                        type: 'sparepart',
                        description: 'RAM 8GB',
                        qty: '1',
                        unit: 'pcs',
                        unit_price: '',
                        expense_ids: [11],
                    },
                    {
                        type: 'sparepart',
                        description: 'SSD 512GB',
                        qty: '1',
                        unit: 'pcs',
                        unit_price: '',
                        expense_ids: [12],
                    },
                ],
            },
        };

        const { container } = render(<DocumentForm />);

        expect(screen.getByDisplayValue('RAM 8GB')).toBeInTheDocument();
        expect(screen.getByDisplayValue('SSD 512GB')).toBeInTheDocument();

        const hidden = Array.from(container.querySelectorAll('input[type="hidden"]')) as HTMLInputElement[];
        expect(hidden.map((input) => [input.name, input.value])).toEqual([
            ['items[0][expense_ids][]', '11'],
            ['items[1][expense_ids][]', '12'],
        ]);

        const rendered = container.innerHTML;
        expect(rendered).not.toContain('250000');
        expect(rendered).not.toContain('150000');

        fireEvent.click(screen.getAllByRole('button', { name: 'Simpan draft' })[0]);

        expect(formPostMock).toHaveBeenCalledTimes(1);
        const [url, payload] = formPostMock.mock.calls[0] as [string, Record<string, unknown>];
        expect(url).toBe('/dokumen');
        expect(payload.client_id).toBe('3');
        const items = payload.items as Record<string, unknown>[];
        expect(items).toHaveLength(2);
        expect(items[0]).toMatchObject({
            type: 'sparepart',
            description: 'RAM 8GB',
            qty: '1',
            unit: 'pcs',
            unit_price: '',
            position: 0,
            expense_ids: [11],
        });
        expect(items[1]).toMatchObject({
            description: 'SSD 512GB',
            unit_price: '',
            position: 1,
            expense_ids: [12],
        });
        expect(JSON.stringify(payload)).not.toContain('250000');
        expect(JSON.stringify(payload)).not.toContain('150000');
    });

    it('MarginPanel menampilkan tanda hubung untuk persen null', () => {
        render(
            <MarginPanel
                margin={{
                    ...marginData,
                    items: [
                        {
                            ...marginData.items[1],
                            unit_price: 0,
                            revenue: 0,
                            margin: -10000,
                            margin_percent: null,
                            has_cost: true,
                            cost: 10000,
                        },
                    ],
                    total_modal: 10000,
                    dasar: 0,
                    laba_kotor: -10000,
                    persen: null,
                }}
            />,
        );

        const panel = screen.getByRole('region', { name: 'Margin internal' });
        expect(within(panel).getAllByText('-').length).toBeGreaterThanOrEqual(2);
    });
});
