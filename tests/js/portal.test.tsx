// @vitest-environment jsdom
import * as React from 'react';
import { render, screen, within } from '@testing-library/react';
import { beforeEach, describe, expect, it, vi } from 'vitest';

let pageProps: Record<string, unknown> = {};

vi.mock('@inertiajs/react', () => ({
    usePage: () => ({ props: pageProps }),
}));

import PortalShow from '../../resources/js/Pages/Portal/Show';

const steps = [
    { value: 'diterima', label: 'Diterima' },
    { value: 'diagnosa', label: 'Diagnosa' },
    { value: 'menunggu_persetujuan', label: 'Menunggu persetujuan' },
    { value: 'dikerjakan', label: 'Dikerjakan' },
    { value: 'selesai', label: 'Selesai' },
    { value: 'diambil', label: 'Diambil' },
];

describe('Portal/Show', () => {
    beforeEach(() => {
        pageProps = {};
    });

    it('menampilkan status unit, checklist, catatan klien, dan dokumen yang dapat diunduh', () => {
        pageProps = {
            portal: {
                type: 'unit',
                unit: {
                    code: 'U-7',
                    status: 'dikerjakan',
                    status_label: 'Dikerjakan',
                    steps,
                    checklist: { bawaan: ['unit', 'charger'], kurang: ['tas'], lebih: [] },
                    collected_at: null,
                },
                notes: [
                    { body: 'Unit siap diambil', created_at: '2026-12-30T02:00:00Z' },
                ],
                documents: [
                    {
                        id: 1,
                        number: 'INV-1/VC/I/2027',
                        type: 'invoice',
                        issued_on: '2027-01-05',
                        subject: 'Servis laptop',
                        status: 'Terkirim',
                        download_url: '/portal/token-uji/dokumen/1',
                    },
                ],
            },
        };

        render(<PortalShow />);

        expect(screen.getByRole('heading', { name: 'Status unit Anda' })).toBeInTheDocument();
        expect(screen.getByText('Unit U-7')).toBeInTheDocument();
        expect(screen.getByRole('heading', { name: 'Tahap perbaikan' })).toBeInTheDocument();
        const currentStep = document.querySelector('[aria-current="step"]');
        expect(currentStep?.textContent).toContain('Dikerjakan');
        expect(screen.getByRole('heading', { name: 'Kelengkapan unit' })).toBeInTheDocument();
        expect(screen.getByText('unit, charger')).toBeInTheDocument();
        expect(screen.getByText('tas')).toBeInTheDocument();
        expect(screen.getByText('Unit siap diambil')).toBeInTheDocument();
        expect(screen.getByText('INV-1/VC/I/2027 - Invoice')).toBeInTheDocument();
        expect(screen.getByText('Servis laptop')).toBeInTheDocument();

        const download = screen.getByRole('link', { name: 'Unduh PDF' });
        expect(download).toHaveAttribute('href', '/portal/token-uji/dokumen/1');
        expect(download).toHaveAttribute('rel', 'noreferrer');
    });

    it('menampilkan jadwal portal tanpa sidebar admin', () => {
        pageProps = {
            portal: {
                type: 'schedule',
                schedule: {
                    code: 'J-9',
                    date: '2027-01-06',
                    starts_at: '2027-01-06T03:00:00Z',
                    window_end: '2027-01-06T05:00:00Z',
                    job_type: 'cctv',
                    location: 'Jl. Melati 9',
                    status: 'terjadwal',
                },
                documents: [],
            },
        };

        render(<PortalShow />);

        expect(screen.getByRole('heading', { name: 'Jadwal layanan Anda' })).toBeInTheDocument();
        expect(screen.getByText('Jadwal J-9')).toBeInTheDocument();
        const detail = screen.getByRole('heading', { name: 'Rincian jadwal' }).closest('section');
        expect(detail).not.toBeNull();
        expect(within(detail as HTMLElement).getByText('Terjadwal')).toBeInTheDocument();
        expect(within(detail as HTMLElement).getByText('6 Januari 2027')).toBeInTheDocument();
        expect(within(detail as HTMLElement).getByText('10.00 WIB - 12.00 WIB')).toBeInTheDocument();
        expect(within(detail as HTMLElement).getByText('CCTV')).toBeInTheDocument();
        expect(within(detail as HTMLElement).getByText('Jl. Melati 9')).toBeInTheDocument();
        expect(screen.getByText('Belum ada dokumen.')).toBeInTheDocument();
        expect(screen.queryByRole('navigation')).toBeNull();
    });

    it('menampilkan pesan data tidak tersedia untuk payload kosong', () => {
        pageProps = {
            portal: {
                type: 'unit',
                documents: [],
            },
        };

        render(<PortalShow />);

        expect(screen.getByRole('heading', { name: 'Data tidak tersedia' })).toBeInTheDocument();
    });
});
