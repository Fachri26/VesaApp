// @vitest-environment jsdom
import { fireEvent, render, screen, within } from '@testing-library/react';
import { beforeEach, describe, expect, it, vi } from 'vitest';

const postMock = vi.fn();
const getMock = vi.fn();
const putMock = vi.fn();
const deleteMock = vi.fn();
const reloadMock = vi.fn();

let pageProps: Record<string, unknown> = {};

vi.mock('@inertiajs/react', () => ({
    Link: ({ href, children, ...rest }: { href: string; children: React.ReactNode }) => (
        <a href={href} {...rest}>
            {children}
        </a>
    ),
    router: {
        post: (...args: unknown[]) => postMock(...args),
        get: (...args: unknown[]) => getMock(...args),
        put: (...args: unknown[]) => putMock(...args),
        delete: (...args: unknown[]) => deleteMock(...args),
        reload: (...args: unknown[]) => reloadMock(...args),
    },
    usePage: () => ({ props: pageProps, flash: {} }),
}));

import ReviewIndex from '../../resources/js/Pages/Review/Index';

const COUNTS = {
    menunggu_konfirmasi: 2,
    belum_sepakat: 1,
    bentrok: 2,
    pesan_gagal: 1,
    total: 6,
};

const CLIENT_OPTIONS = [
    {
        id: 1,
        name: 'Bu Sari',
        contacts: [{ id: 11, name: 'Rina', phone: null }],
    },
];

const CATEGORY_OPTIONS = [{ id: 1, name: 'transport', is_active: true }];

const WINDOW_OPTIONS = [
    { value: 'pagi', label: 'Pagi', start: '08:00', end: '11:00', range: '08.00 - 11.00' },
];

function baseProps(overrides: Record<string, unknown> = {}) {
    return {
        auth: {
            user: { id: 1, name: 'Admin Uji', email: 'admin@contoh.test', role: 'admin' },
        },
        nav: { reviewCount: 6 },
        tab: 'menunggu_konfirmasi',
        rows: [],
        counts: COUNTS,
        replayPreview: null,
        clients: CLIENT_OPTIONS,
        categories: CATEGORY_OPTIONS,
        schedules: [],
        windows: WINDOW_OPTIONS,
        errors: {},
        ...overrides,
    };
}

function scheduleRow(overrides: Record<string, unknown> = {}) {
    return {
        key: 'schedule-10',
        type: 'schedule',
        id: 10,
        code: 'J-10',
        reason: 'Konfirmasi belum dijawab',
        title: 'Konfirmasi belum dijawab',
        detail: 'Servis laptop',
        client_name: 'Bu Sari',
        source: 'bot',
        source_label: 'Telegram',
        time: '2026-12-25T03:00:00Z',
        status: 'menunggu_konfirmasi',
        status_label: 'Menunggu konfirmasi',
        version: 1,
        can_confirm: true,
        can_edit: true,
        can_delete: true,
        edit: {
            id: 10,
            code: 'J-10',
            client_id: 1,
            contact_id: null,
            job_type: 'laptop_komputer',
            date: '2026-12-25',
            start_time: '10:00',
            duration_min: 60,
            time_exact: true,
            window: null,
            location: 'Jl. Melati',
            problem: 'Servis laptop',
            status: 'menunggu_konfirmasi',
            reminder_enabled: true,
            version: 1,
        },
        ...overrides,
    };
}

function failedRow(overrides: Record<string, unknown> = {}) {
    return {
        key: 'message-7',
        type: 'message',
        id: 7,
        message_id: 7,
        code: null,
        reason: 'header_tidak_valid',
        last_error: 'header_tidak_valid',
        title: 'Pesan gagal diproses',
        detail: 'Alasan: header_tidak_valid',
        client_name: null,
        source: 'bot',
        source_label: 'Telegram',
        time: '2026-12-02T03:00:00Z',
        status: 'gagal',
        status_label: 'Pesan gagal',
        remaining_days: 5,
        retention_days: 30,
        can_replay: true,
        disabled_reason: null,
        can_confirm: false,
        can_edit: false,
        can_delete: false,
        ...overrides,
    };
}

function conflictRow(overrides: Record<string, unknown> = {}) {
    return {
        key: 'conflict-3',
        type: 'conflict',
        id: 3,
        conflict_case_id: 3,
        code: 'K2',
        kind: 'K2',
        kind_label: 'Entri manual dan hasil proses ulang',
        reason: 'Bentrok K2: Entri manual dan hasil proses ulang',
        title: 'Bentrok K2',
        detail: 'Entri manual dan hasil proses ulang',
        client_name: null,
        source: 'bot',
        source_label: 'Telegram',
        time: '2026-12-25T03:00:00Z',
        status: 'bentrok',
        status_label: 'Bentrok',
        default_option: 'A',
        options: [
            { value: 'A', label: 'Tampilkan perbandingan dan tunggu keputusan admin', is_default: true, warning: null },
            { value: 'C', label: 'Terapkan hasil baru dan timpa dengan audit', is_default: false, warning: 'Peringatan: opsi ini menimpa hasil edit manual dan tidak disarankan.' },
        ],
        comparison: {
            rows: [{ label: 'Masalah', old: 'Masalah lama', new: 'Masalah baru', changed: true }],
            replay: {
                entry_id: 10,
                entry_type: 'schedule',
                entry_version: 1,
                parse_result_id: 20,
                payload_hash: 'hash',
                expires_at: '2026-12-25T04:00:00Z',
                type_changed: false,
                conflict_case_id: 3,
                pesan_masuk_id: 8,
                diff: {
                    problem: { label: 'Masalah', old: 'Masalah lama', new: 'Masalah baru' },
                },
            },
        },
        can_confirm: false,
        can_edit: false,
        can_delete: false,
        ...overrides,
    };
}

describe('Review/Index', () => {
    beforeEach(() => {
        postMock.mockReset();
        getMock.mockReset();
        putMock.mockReset();
        deleteMock.mockReset();
        reloadMock.mockReset();
        pageProps = baseProps();
    });

    it('menampilkan empat tab dengan jumlah dan berpindah tab lewat query string', () => {
        render(<ReviewIndex />);

        expect(screen.getByRole('tab', { name: 'Menunggu konfirmasi (2)' })).toHaveAttribute('aria-selected', 'true');
        expect(screen.getByRole('tab', { name: 'Belum sepakat (1)' })).toBeInTheDocument();
        expect(screen.getByRole('tab', { name: 'Bentrok (2)' })).toBeInTheDocument();
        expect(screen.getByRole('tab', { name: 'Pesan gagal (1)' })).toBeInTheDocument();

        fireEvent.click(screen.getByRole('tab', { name: 'Bentrok (2)' }));

        expect(getMock).toHaveBeenCalledWith(
            '/perlu-ditinjau',
            { tab: 'bentrok' },
            expect.objectContaining({ preserveState: true, preserveScroll: true, replace: true }),
        );
    });

    it('menampilkan EmptyState saat tab tidak memiliki baris', () => {
        render(<ReviewIndex />);

        expect(screen.getByText('Tidak ada entri menunggu konfirmasi')).toBeInTheDocument();
    });

    it('mengirim aksi konfirmasi jadwal beserta versinya', () => {
        pageProps = baseProps({ rows: [scheduleRow()] });
        render(<ReviewIndex />);

        fireEvent.click(screen.getByRole('button', { name: 'Konfirmasi' }));

        expect(postMock).toHaveBeenCalledWith(
            '/perlu-ditinjau/konfirmasi/schedule/10',
            { version: 1 },
            expect.objectContaining({ preserveScroll: true }),
        );
    });

    it('menampilkan sisa hari dan menonaktifkan Proses ulang bila pesan asli sudah dihapus', () => {
        pageProps = baseProps({
            tab: 'pesan_gagal',
            rows: [
                failedRow({
                    can_replay: false,
                    disabled_reason: 'Pesan asli sudah dihapus; tidak dapat diproses ulang.',
                }),
            ],
        });
        render(<ReviewIndex />);

        expect(screen.getByTestId('countdown-badge')).toHaveTextContent('Sisa 5 hari');
        const replay = screen.getByRole('button', { name: 'Proses ulang' });
        expect(replay).toBeDisabled();
        expect(replay).toHaveAttribute('title', 'Pesan asli sudah dihapus; tidak dapat diproses ulang.');
        expect(screen.getByText('Pesan asli sudah dihapus; tidak dapat diproses ulang.')).toBeInTheDocument();

        fireEvent.click(screen.getByRole('button', { name: 'Abaikan' }));
        expect(postMock).toHaveBeenCalledWith(
            '/perlu-ditinjau/pesan/7/abaikan',
            {},
            expect.objectContaining({ preserveScroll: true }),
        );
    });

    it('K2 memakai ReplayComparison, opsi default berlabel Disarankan, dan opsi C memberi peringatan', () => {
        pageProps = baseProps({ tab: 'bentrok', rows: [conflictRow()] });
        render(<ReviewIndex />);

        const row = screen.getByTestId('review-row-conflict-3');
        expect(within(row).getByTestId('replay-comparison')).toBeInTheDocument();
        expect(within(row).getByRole('heading', { name: 'Sebelum' })).toBeInTheDocument();
        expect(within(row).getByRole('heading', { name: 'Sesudah' })).toBeInTheDocument();

        const optionA = within(row).getByRole('button', { name: /Tampilkan perbandingan/ });
        expect(optionA).toHaveTextContent('Disarankan');
        expect(optionA).toHaveAttribute('data-option', 'A');

        const warning = within(row).getByRole('alert');
        expect(warning).toHaveTextContent('tidak disarankan');

        fireEvent.click(within(row).getByRole('button', { name: /Terapkan hasil baru/ }));
        expect(postMock).toHaveBeenCalledWith(
            '/perlu-ditinjau/bentrok/3/selesaikan',
            { option: 'C' },
            expect.objectContaining({ preserveScroll: true }),
        );
    });

    it('menampilkan pesan data sudah berubah dan tombol muat ulang saat versi basi', () => {
        pageProps = baseProps({
            errors: { version: 'Data sudah berubah. Muat ulang halaman lalu coba lagi.' },
        });
        render(<ReviewIndex />);

        expect(screen.getByText('Data sudah berubah. Muat ulang halaman lalu coba lagi.')).toBeInTheDocument();
        fireEvent.click(screen.getByRole('button', { name: 'Muat ulang' }));
        expect(reloadMock).toHaveBeenCalled();
    });
});
