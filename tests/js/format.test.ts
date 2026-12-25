import { describe, expect, it } from 'vitest';
import { formatJamWib, formatRupiah, formatTanggal, formatTanggalTabel } from '../../resources/js/lib/format';

describe('format.ts', () => {
    it('memformat rupiah dengan titik ribuan tanpa desimal', () => {
        expect(formatRupiah(375000)).toBe('Rp 375.000');
        expect(formatRupiah('1500000')).toBe('Rp 1.500.000');
        expect(formatRupiah('999999999999999999999')).toBe('Rp 999.999.999.999.999.999.999');
        expect(formatRupiah(0)).toBe('Rp 0');
        expect(formatRupiah(-25000)).toBe('-Rp 25.000');
        expect(formatRupiah('Rp 375.000')).toBe('Rp 375.000');
    });

    it('mengembalikan tanda hubung untuk nilai kosong atau tidak valid', () => {
        expect(formatRupiah(null)).toBe('-');
        expect(formatRupiah(undefined)).toBe('-');
        expect(formatRupiah('')).toBe('-');
        expect(formatRupiah('abc')).toBe('-');
        expect(formatRupiah(12.5)).toBe('Rp 12');
        expect(formatRupiah(Number.NaN)).toBe('-');
    });

    it('memformat tanggal panjang dan tabel dalam WIB', () => {
        expect(formatTanggal('2026-12-24')).toBe('24 Desember 2026');
        expect(formatTanggalTabel('2026-12-24')).toBe('24 Des 2026');
        expect(formatTanggal('2026-01-05')).toBe('5 Januari 2026');
        expect(formatTanggalTabel('2026-08-17')).toBe('17 Agu 2026');
        expect(formatTanggal('2026-12-24T18:30:00Z')).toBe('25 Desember 2026');
        expect(formatTanggalTabel('2026-12-24T18:30:00Z')).toBe('25 Des 2026');
    });

    it('mengembalikan tanda hubung untuk tanggal kosong atau rusak', () => {
        expect(formatTanggal(null)).toBe('-');
        expect(formatTanggal(undefined)).toBe('-');
        expect(formatTanggal('')).toBe('-');
        expect(formatTanggal('bukan-tanggal')).toBe('-');
        expect(formatTanggalTabel(null)).toBe('-');
        expect(formatTanggalTabel('2026-13-99')).toBe('-');
    });

    it('memformat jam WIB', () => {
        expect(formatJamWib('14:30 WIB')).toBe('14.30 WIB');
        expect(formatJamWib('14:30')).toBe('14.30 WIB');
        expect(formatJamWib('2026-12-24T07:30:00Z')).toBe('14.30 WIB');
        expect(formatJamWib('2026-12-24T18:05:00Z')).toBe('01.05 WIB');
    });

    it('mengembalikan tanda hubung untuk jam kosong atau rusak', () => {
        expect(formatJamWib(null)).toBe('-');
        expect(formatJamWib(undefined)).toBe('-');
        expect(formatJamWib('')).toBe('-');
        expect(formatJamWib('bukan-jam')).toBe('-');
    });
});
