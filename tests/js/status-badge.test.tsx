// @vitest-environment jsdom
import { render, screen } from '@testing-library/react';
import { describe, expect, it } from 'vitest';
import StatusBadge, { STATUS_COLORS, statusColor } from '../../resources/js/Components/StatusBadge';

const EXPECTED: Record<string, string[]> = {
    neutral: ['Draft', 'Diterima', 'Kedaluwarsa'],
    info: ['Terjadwal', 'Terkirim', 'Terbit', 'Diagnosa', 'Dikerjakan'],
    warning: [
        'Tentatif',
        'Menunggu konfirmasi',
        'Belum sepakat',
        'Menunggu Cair',
        'Dibayar sebagian',
        'Menunggu persetujuan',
    ],
    success: ['Selesai', 'Lunas', 'Disetujui', 'Diambil'],
    danger: ['Dibatalkan', 'Ditolak'],
};

describe('StatusBadge', () => {
    it('memetakan seluruh status PRD ke warna DESIGN.md', () => {
        for (const [color, statuses] of Object.entries(EXPECTED)) {
            for (const status of statuses) {
                expect(statusColor(status)).toBe(color);
                expect(STATUS_COLORS[status]).toBe(color);
            }
        }

        const totalExpected = Object.values(EXPECTED).flat().length;
        expect(Object.keys(STATUS_COLORS)).toHaveLength(totalExpected);
    });

    it('merender teks status dengan kelas warna yang sesuai', () => {
        const { rerender } = render(<StatusBadge status="Lunas" />);
        const badge = screen.getByText('Lunas');

        expect(badge).toHaveAttribute('data-status-color', 'success');
        expect(badge.className).toContain('bg-success-bg');
        expect(badge.className).toContain('text-success-fg');

        rerender(<StatusBadge status="Menunggu konfirmasi" />);
        expect(screen.getByText('Menunggu konfirmasi')).toHaveAttribute('data-status-color', 'warning');
        expect(screen.getByText('Menunggu konfirmasi').className).toContain('bg-warning-bg');
    });

    it('menolak status di luar daftar PRD', () => {
        expect(() => statusColor('Status Karangan')).toThrow(RangeError);
        expect(() => render(<StatusBadge status="Status Karangan" />)).toThrow();
    });
});
