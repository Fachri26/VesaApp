// @vitest-environment jsdom
import { fireEvent, render, screen } from '@testing-library/react';
import { beforeEach, describe, expect, it, vi } from 'vitest';

const postMock = vi.fn();

vi.mock('@inertiajs/react', () => ({
    router: {
        post: (...args: unknown[]) => postMock(...args),
    },
}));

import ReplayComparison from '../../resources/js/Components/ReplayComparison';
import type { ReplayComparisonData } from '../../resources/js/Components/ReplayComparison';

const PREVIEW: ReplayComparisonData = {
    entry_id: 12,
    entry_type: 'schedule',
    entry_version: 1,
    parse_result_id: 34,
    payload_hash: 'abc',
    expires_at: '2026-12-27T10:00:00Z',
    type_changed: false,
    conflict_case_id: null,
    pesan_masuk_id: 9,
    diff: {
        client_id: { label: 'Klien', old: 'Bu Siti', new: 'Siti Rahmawati' },
        starts_at: { label: 'Tanggal & jam', old: '25/12/2026 09:00 WIB', new: '25/12/2026 10:00 WIB' },
    },
};

describe('ReplayComparison', () => {
    beforeEach(() => {
        postMock.mockReset();
    });

    it('menampilkan Sebelum dan Sesudah berdampingan dengan kolom berubah berlatar accent-soft', () => {
        render(<ReplayComparison preview={PREVIEW} />);

        expect(screen.getByRole('heading', { name: 'Sebelum' })).toBeInTheDocument();
        expect(screen.getByRole('heading', { name: 'Sesudah' })).toBeInTheDocument();
        expect(screen.getByText('Bu Siti')).toBeInTheDocument();
        expect(screen.getByText('Siti Rahmawati')).toBeInTheDocument();
        expect(screen.getByText('2 kolom berubah: Klien, Tanggal & jam')).toBeInTheDocument();

        const changedRows = screen.getByTestId('replay-after').querySelectorAll('[data-changed="true"]');
        expect(changedRows).toHaveLength(2);
        changedRows.forEach((row) => {
            expect(row.className).toContain('bg-accent-soft');
        });
        expect(screen.getByTestId('replay-after').className).toContain('bg-surface');
    });

    it('mengirim konfirmasi dan pembatalan ke ReplayController', () => {
        render(<ReplayComparison preview={PREVIEW} />);

        fireEvent.click(screen.getByRole('button', { name: 'Terapkan perubahan' }));
        expect(postMock).toHaveBeenCalledWith(
            '/proses-ulang/terapkan',
            { parse_result_id: 34, confirm_type_change: false },
            expect.objectContaining({ preserveScroll: true }),
        );

        postMock.mockReset();
        fireEvent.click(screen.getByRole('button', { name: 'Batalkan' }));
        expect(postMock).toHaveBeenCalledWith(
            '/proses-ulang/terapkan',
            { parse_result_id: 34, cancel: true },
            expect.objectContaining({ preserveScroll: true }),
        );
    });

    it('meminta pilihan buat entri baru saat jenis entri berubah', () => {
        const onConfirm = vi.fn();
        render(
            <ReplayComparison
                preview={{
                    ...PREVIEW,
                    type_changed: true,
                    diff: {
                        old_starts_at: { label: 'Tanggal & jam', old: '25/12/2026 09:00 WIB', new: '-' },
                        new_amount: { label: 'Nominal', old: '-', new: 'Rp 100.000' },
                    },
                }}
                onConfirm={onConfirm}
            />,
        );

        expect(screen.getByRole('alert')).toHaveTextContent('Jenis entri berubah');
        fireEvent.click(screen.getByRole('button', { name: 'Buat entri baru' }));
        expect(onConfirm).toHaveBeenCalledWith(true);
        expect(postMock).not.toHaveBeenCalled();
    });
});
