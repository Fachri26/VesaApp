// @vitest-environment jsdom
import * as React from 'react';
import { fireEvent, render, screen, within } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { beforeEach, describe, expect, it, vi } from 'vitest';

const postMock = vi.fn();
const getMock = vi.fn();
const reloadMock = vi.fn();
let pageProps: Record<string, unknown> = {};

vi.mock('@inertiajs/react', () => ({
    Link: ({ href, children, ...rest }: { href: string; children: React.ReactNode }) => (
        <a href={href} {...rest}>
            {children}
        </a>
    ),
    router: {
        get: (...args: unknown[]) => getMock(...args),
        post: (...args: unknown[]) => postMock(...args),
        reload: (...args: unknown[]) => reloadMock(...args),
    },
    usePage: () => ({ props: pageProps }),
}));

vi.mock('../../resources/js/Layouts/AppLayout', () => ({
    default: ({ children }: { children: React.ReactNode }) => <div>{children}</div>,
}));

import UnitsIndex from '../../resources/js/Pages/Units/Index';
import UnitShow from '../../resources/js/Pages/Units/Show';

const statuses = [
    { value: 'diterima', label: 'Diterima' },
    { value: 'diagnosa', label: 'Diagnosa' },
    { value: 'menunggu_persetujuan', label: 'Menunggu persetujuan' },
    { value: 'dikerjakan', label: 'Dikerjakan' },
    { value: 'selesai', label: 'Selesai' },
    { value: 'diambil', label: 'Diambil' },
];

const channels = [
    { value: 'telegram', label: 'Telegram' },
    { value: 'whatsapp', label: 'WhatsApp' },
    { value: 'tatap_muka', label: 'Tatap muka' },
    { value: 'telepon', label: 'Telepon' },
    { value: 'lainnya', label: 'Lainnya' },
];

function showProps(overrides: Record<string, unknown> = {}) {
    return {
        auth: { user: { id: 1, name: 'Admin', email: 'admin@contoh.test', role: 'admin' } },
        nav: { reviewCount: 0 },
        errors: {},
        unit: {
            id: 7,
            code: 'U-7',
            client: { id: 2, name: 'Bu Sari', address: 'Jl. Melati 1' },
            schedule: null,
            checklist: { bawaan: ['unit'], kurang: [], lebih: [] },
            status: 'diterima',
            status_label: 'Diterima',
            collected_at: null,
            version: 1,
            created_at: '2026-12-30T02:00:00Z',
            updated_at: '2026-12-30T02:00:00Z',
        },
        notes: [],
        statusLogs: [],
        statuses,
        nextStatus: { value: 'diagnosa', label: 'Diagnosa' },
        channels,
        statusLinkAvailable: true,
        portalTokens: [],
        ...overrides,
    };
}

describe('Units/Index', () => {
    beforeEach(() => {
        postMock.mockReset();
        getMock.mockReset();
    });

    it('menampilkan papan enam tahap, kartu unit, dan pencarian memanggil router', () => {
        pageProps = {
            auth: { user: { id: 1, name: 'Admin', email: 'admin@contoh.test', role: 'admin' } },
            nav: { reviewCount: 0 },
            filters: { status: 'semua', search: '' },
            counts: { semua: 1, diterima: 1, diagnosa: 0, menunggu_persetujuan: 0, dikerjakan: 0, selesai: 0, diambil: 0 },
            statuses,
            units: [
                {
                    id: 7,
                    code: 'U-7',
                    client_id: 2,
                    client_name: 'Bu Sari',
                    schedule_id: null,
                    schedule_code: null,
                    status: 'diterima',
                    status_label: 'Diterima',
                    kurang_count: 1,
                    lebih_count: 0,
                    collected_at: null,
                    version: 1,
                    updated_at: '2026-12-30T02:00:00Z',
                    created_at: '2026-12-30T02:00:00Z',
                },
            ],
        };

        render(<UnitsIndex />);

        expect(screen.getByRole('heading', { name: 'Unit' })).toBeInTheDocument();
        expect(screen.getByRole('link', { name: 'Catat unit' })).toHaveAttribute('href', '/unit/baru');
        expect(screen.getByRole('region', { name: 'Tahap Diterima' })).toBeInTheDocument();
        expect(screen.getByRole('region', { name: 'Tahap Diambil' })).toBeInTheDocument();
        expect(screen.getByRole('link', { name: /U-7/ })).toHaveAttribute('href', '/unit/7');
        expect(screen.getByText('Kurang 1')).toBeInTheDocument();

        fireEvent.change(screen.getByLabelText('Cari unit'), { target: { value: 'Sari' } });
        fireEvent.click(screen.getByRole('button', { name: 'Cari' }));

        expect(getMock).toHaveBeenCalledWith(
            '/unit',
            { search: 'Sari', status: 'semua' },
            { preserveState: true, preserveScroll: true, replace: true },
        );

        fireEvent.click(screen.getByRole('button', { name: /Diagnosa/ }));
        expect(getMock).toHaveBeenLastCalledWith(
            '/unit',
            { search: '', status: 'diagnosa' },
            { preserveState: true, preserveScroll: true, replace: true },
        );
    });

    it('menampilkan empty state saat belum ada unit', () => {
        pageProps = {
            auth: { user: { id: 1, name: 'Admin', email: 'admin@contoh.test', role: 'admin' } },
            nav: { reviewCount: 0 },
            filters: { status: 'semua', search: '' },
            counts: { semua: 0, diterima: 0, diagnosa: 0, menunggu_persetujuan: 0, dikerjakan: 0, selesai: 0, diambil: 0 },
            statuses,
            units: [],
        };

        render(<UnitsIndex />);

        expect(screen.getByText('Belum ada unit')).toBeInTheDocument();
    });
});

describe('Units/Show', () => {
    beforeEach(() => {
        postMock.mockReset();
        getMock.mockReset();
        reloadMock.mockReset();
        pageProps = showProps();
    });

    it('menampilkan stepper, pengelola tautan status aktif, dan meneruskan transisi ke tahap berikutnya', () => {
        render(<UnitShow />);

        expect(screen.getByRole('heading', { name: 'U-7 · Bu Sari' })).toBeInTheDocument();
        const currentStep = document.querySelector('[aria-current="step"]');
        expect(currentStep).not.toBeNull();
        expect(currentStep?.textContent).toContain('Diterima');
        expect(screen.getByRole('heading', { name: 'Tautan status klien' })).toBeInTheDocument();
        expect(screen.getByLabelText('Masa berlaku tautan')).toHaveValue('30');
        expect(screen.getByRole('button', { name: 'Buat tautan baru' })).toBeEnabled();
        expect(screen.getByText('Belum ada tautan aktif.')).toBeInTheDocument();

        fireEvent.click(screen.getByRole('button', { name: 'Lanjut ke Diagnosa' }));

        expect(postMock).toHaveBeenCalledWith(
            '/unit/7/transisi',
            { status: 'diagnosa', version: 1 },
            expect.objectContaining({ preserveScroll: true }),
        );
    });

    it('membuat tautan portal, menyalin URL sekali tampil, dan memuat ulang daftar token', async () => {
        const user = userEvent.setup();
        const fetchMock = vi.fn().mockResolvedValue({
            ok: true,
            json: async () => ({ url: 'http://localhost/s/TOKEN-RAHASIA' }),
        });
        vi.stubGlobal('fetch', fetchMock);
        const writeText = vi.fn().mockResolvedValue(undefined);
        Object.defineProperty(navigator, 'clipboard', {
            configurable: true,
            value: { writeText },
        });
        document.head.innerHTML = '<meta name="csrf-token" content="csrf-uji">';

        render(<UnitShow />);

        await user.selectOptions(screen.getByLabelText('Masa berlaku tautan'), '7');
        await user.click(screen.getByRole('button', { name: 'Buat tautan baru' }));

        expect(fetchMock).toHaveBeenCalledWith(
            '/unit/7/tautan',
            expect.objectContaining({
                method: 'POST',
                headers: expect.objectContaining({
                    'X-CSRF-TOKEN': 'csrf-uji',
                    Accept: 'application/json',
                }),
                body: JSON.stringify({ expires_in_days: 7 }),
            }),
        );

        const urlInput = await screen.findByLabelText('Tautan status klien');
        expect(urlInput).toHaveValue('http://localhost/s/TOKEN-RAHASIA');
        expect(reloadMock).toHaveBeenCalledWith({ preserveState: true, preserveScroll: true });

        await user.click(screen.getByRole('button', { name: 'Salin' }));

        expect(writeText).toHaveBeenCalledWith('http://localhost/s/TOKEN-RAHASIA');
        expect((await screen.findAllByText('Tautan disalin.')).length).toBeGreaterThan(0);

        vi.unstubAllGlobals();
        document.head.innerHTML = '';
    });

    it('menampilkan daftar token aktif dan mencabut tautan lewat ConfirmDialog', async () => {
        const user = userEvent.setup();
        pageProps = showProps({
            portalTokens: [
                {
                    id: 12,
                    created_at: '2026-12-30T02:00:00Z',
                    expires_at: '2027-01-29T02:00:00Z',
                    last_accessed_at: null,
                },
            ],
        });
        const fetchMock = vi.fn().mockResolvedValue({
            ok: true,
            json: async () => ({ revoked: true }),
        });
        vi.stubGlobal('fetch', fetchMock);
        document.head.innerHTML = '<meta name="csrf-token" content="csrf-uji">';

        render(<UnitShow />);

        expect(screen.getByText(/Terakhir diakses/)).toHaveTextContent('belum pernah');

        await user.click(screen.getByRole('button', { name: 'Cabut tautan' }));

        const dialog = screen.getByRole('dialog');
        expect(within(dialog).getByText('Cabut tautan ini?')).toBeInTheDocument();
        expect(fetchMock).not.toHaveBeenCalled();

        await user.click(within(dialog).getByRole('button', { name: 'Cabut tautan' }));

        expect(fetchMock).toHaveBeenCalledWith(
            '/tautan-portal/12',
            expect.objectContaining({
                method: 'DELETE',
                headers: expect.objectContaining({ 'X-CSRF-TOKEN': 'csrf-uji' }),
            }),
        );
        expect(reloadMock).toHaveBeenCalledWith({ preserveState: true, preserveScroll: true });

        vi.unstubAllGlobals();
        document.head.innerHTML = '';
    });

    it('meminta konfirmasi sebelum menandai unit diambil', () => {
        pageProps = showProps({
            unit: {
                ...showProps().unit,
                status: 'selesai',
                status_label: 'Selesai',
                version: 5,
            },
            nextStatus: { value: 'diambil', label: 'Diambil' },
        });

        render(<UnitShow />);

        fireEvent.click(screen.getByRole('button', { name: 'Lanjut ke Diambil' }));
        expect(postMock).not.toHaveBeenCalled();

        const dialog = screen.getByRole('dialog');
        expect(within(dialog).getByText(/bersifat final/)).toBeInTheDocument();

        fireEvent.click(within(dialog).getByRole('button', { name: 'Tandai diambil' }));

        expect(postMock).toHaveBeenCalledWith(
            '/unit/7/transisi',
            { status: 'diambil', version: 5 },
            expect.objectContaining({ preserveScroll: true }),
        );
    });

    it('menambah barang kurang dan menyimpan checklist dengan versi unit', async () => {
        const user = userEvent.setup();
        render(<UnitShow />);

        await user.type(screen.getByLabelText('Tambah barang kurang'), 'tas');
        await user.click(screen.getAllByRole('button', { name: 'Tambah' })[0]);
        expect(screen.getByText('tas')).toBeInTheDocument();

        await user.click(screen.getByRole('button', { name: 'Simpan checklist' }));

        expect(postMock).toHaveBeenCalledWith(
            '/unit/7/checklist',
            {
                checklist: { bawaan: ['unit'], kurang: ['tas'], lebih: [] },
                version: 1,
            },
            expect.objectContaining({ preserveScroll: true }),
        );
    });

    it('menambah barang kurang lewat pilihan cepat dan menonaktifkan pilihan yang sudah dipakai', async () => {
        const user = userEvent.setup();
        render(<UnitShow />);

        expect(screen.queryByRole('checkbox', { name: 'Charger' })).toBeNull();

        const quickCharger = screen.getAllByRole('button', { name: '+ Charger' })[0];
        await user.click(quickCharger);
        expect(quickCharger).toBeDisabled();

        const quickMouse = screen.getAllByRole('button', { name: '+ Mouse' })[0];
        await user.click(quickMouse);
        expect(screen.getByText('Mouse')).toBeInTheDocument();
        expect(quickMouse).toBeDisabled();

        await user.click(screen.getByRole('button', { name: 'Simpan checklist' }));

        expect(postMock).toHaveBeenCalledWith(
            '/unit/7/checklist',
            {
                checklist: { bawaan: ['unit'], kurang: ['Charger', 'Mouse'], lebih: [] },
                version: 1,
            },
            expect.objectContaining({ preserveScroll: true }),
        );
    });

    it('menolak barang yang sama dicatat di kurang dan lebih', async () => {
        const user = userEvent.setup();
        render(<UnitShow />);

        const quickChargerKurang = screen.getAllByRole('button', { name: '+ Charger' })[0];
        await user.click(quickChargerKurang);

        const quickChargerLebih = screen.getAllByRole('button', { name: '+ Charger' })[1];
        expect(quickChargerLebih).toBeDisabled();

        await user.type(screen.getByLabelText('Tambah barang lebih'), 'charger');
        await user.click(screen.getAllByRole('button', { name: 'Tambah' })[1]);

        expect(screen.getByRole('alert')).toHaveTextContent(
            '"charger" sudah tercatat di barang kurang. Satu barang hanya boleh ada di satu daftar.',
        );
        expect(screen.queryByText('charger')).toBeNull();

        await user.click(screen.getByRole('button', { name: 'Simpan checklist' }));

        expect(postMock).toHaveBeenCalledWith(
            '/unit/7/checklist',
            {
                checklist: { bawaan: ['unit'], kurang: ['Charger'], lebih: [] },
                version: 1,
            },
            expect.objectContaining({ preserveScroll: true }),
        );
    });

    it('menambah catatan kondisi dengan penanda tampil ke klien', async () => {
        const user = userEvent.setup();
        render(<UnitShow />);

        await user.type(screen.getByLabelText('Tambah catatan'), 'Unit siap diambil');
        await user.click(screen.getByLabelText('Tampilkan ke klien'));
        await user.click(screen.getByRole('button', { name: 'Tambah catatan' }));

        expect(postMock).toHaveBeenCalledWith(
            '/unit/7/catatan',
            { body: 'Unit siap diambil', client_visible: true },
            expect.objectContaining({ preserveScroll: true }),
        );
    });

    it('menampilkan form persetujuan hanya saat menunggu persetujuan dan mengirim nominal integer', async () => {
        const user = userEvent.setup();
        pageProps = showProps({
            unit: {
                ...showProps().unit,
                status: 'menunggu_persetujuan',
                status_label: 'Menunggu persetujuan',
                version: 3,
            },
            nextStatus: { value: 'dikerjakan', label: 'Dikerjakan' },
        });

        render(<UnitShow />);

        await user.type(screen.getByLabelText('Nominal disetujui'), '350000');
        await user.selectOptions(screen.getByLabelText('Saluran persetujuan'), 'whatsapp');
        await user.type(screen.getByLabelText('Bukti atau catatan persetujuan'), 'Chat klien');
        await user.click(screen.getByRole('button', { name: 'Catat persetujuan' }));

        expect(postMock).toHaveBeenCalledWith(
            '/unit/7/persetujuan',
            { approved_amount: 350000, channel: 'whatsapp', evidence: 'Chat klien' },
            expect.objectContaining({ preserveScroll: true }),
        );
    });

    it('menampilkan catatan dengan badge internal dan tampil ke klien serta riwayat persetujuan', () => {
        pageProps = showProps({
            notes: [
                { id: 1, body: 'Dicek adaptor', client_visible: false, author: 'admin@contoh.test', created_at: '2026-12-30T02:00:00Z' },
                { id: 2, body: 'Siap diambil', client_visible: true, author: 'admin@contoh.test', created_at: '2026-12-30T03:00:00Z' },
            ],
            statusLogs: [
                {
                    id: 1,
                    status: 'dikerjakan',
                    status_label: 'Dikerjakan',
                    approved_amount: 350000,
                    channel: 'whatsapp',
                    actor: 'admin@contoh.test',
                    created_at: '2026-12-30T04:00:00Z',
                },
            ],
        });

        render(<UnitShow />);

        expect(screen.getByText('Dicek adaptor')).toBeInTheDocument();
        expect(screen.getByText('Internal')).toBeInTheDocument();
        expect(screen.getByText('Siap diambil')).toBeInTheDocument();
        expect(screen.getByText('Tampil ke klien')).toBeInTheDocument();
        expect(screen.getAllByText(/Rp 350\.000/).length).toBeGreaterThan(0);
    });
});
