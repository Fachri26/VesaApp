import { describe, expect, it } from 'vitest';
import {
    clientMessage,
    findConflicts,
    mapsUrl,
    scheduleInterval,
    suggestSlots,
} from '../../resources/js/Components/Calendar/schedule';
import type { PreviewSchedule, WindowOption } from '../../resources/js/Components/Calendar/schedule';

const WINDOWS: WindowOption[] = [
    { value: 'pagi', label: 'Pagi', start: '07:00', end: '11:00', range: '07.00 - 11.00' },
    { value: 'siang', label: 'Siang', start: '11:00', end: '15:00', range: '11.00 - 15.00' },
    { value: 'sore', label: 'Sore', start: '15:00', end: '18:00', range: '15.00 - 18.00' },
    { value: 'malam', label: 'Malam', start: '18:00', end: '21:00', range: '18.00 - 21.00' },
];

function preview(overrides: Partial<PreviewSchedule> = {}): PreviewSchedule {
    return {
        id: 1,
        code: 'J-1',
        client_name: 'Bu Sari',
        job_type_label: 'Laptop/komputer',
        status: 'terjadwal',
        status_label: 'Terjadwal',
        starts_at: '2026-12-17T03:00:00Z',
        window_end: null,
        duration_min: 60,
        time_exact: true,
        is_tentative: false,
        ...overrides,
    };
}

describe('Calendar/schedule', () => {
    it('menghitung interval pasti dari durasi dan tentatif dari jendela waktu', () => {
        expect(
            scheduleInterval({
                starts_at: '2026-12-17T03:00:00Z',
                window_end: null,
                duration_min: 60,
                status: 'terjadwal',
                time_exact: true,
            }),
        ).toEqual({ date: '2026-12-17', startMin: 600, endMin: 660 });

        expect(
            scheduleInterval({
                starts_at: '2026-12-17T00:00:00Z',
                window_end: '2026-12-17T04:00:00Z',
                duration_min: 60,
                status: 'tentatif',
                time_exact: false,
            }),
        ).toEqual({ date: '2026-12-17', startMin: 420, endMin: 660 });

        expect(
            scheduleInterval({
                starts_at: null,
                window_end: null,
                duration_min: 60,
                status: 'belum_sepakat',
                time_exact: false,
            }),
        ).toBeNull();
    });

    it('mendeteksi bentrok tumpang tindih tetapi tidak untuk jadwal bersebelahan', () => {
        const schedules = [preview()];
        const candidate = { date: '2026-12-17', startMin: 630, endMin: 690 };

        expect(findConflicts(candidate, schedules).map((item) => item.id)).toEqual([1]);
        expect(findConflicts({ date: '2026-12-17', startMin: 660, endMin: 720 }, schedules)).toEqual([]);
        expect(findConflicts(candidate, schedules, 1)).toEqual([]);
    });

    it('memberi saran slot yang tidak bentrok dengan jadwal lain', () => {
        const suggestions = suggestSlots(
            { date: '2026-12-17', start_time: '10:00', duration_min: 60, windows: WINDOWS },
            [preview()],
        );

        expect(suggestions.length).toBeGreaterThan(0);

        for (const suggestion of suggestions) {
            expect(findConflicts(
                {
                    date: suggestion.date,
                    startMin: Number(suggestion.start_time.slice(0, 2)) * 60 + Number(suggestion.start_time.slice(3)),
                    endMin:
                        Number(suggestion.start_time.slice(0, 2)) * 60 +
                        Number(suggestion.start_time.slice(3)) +
                        60,
                },
                [preview()],
            )).toEqual([]);
        }
    });

    it('membuat tautan Maps hanya bila lokasi atau alamat tersedia', () => {
        expect(mapsUrl('', null)).toBeNull();
        expect(mapsUrl('   ', '  ')).toBeNull();
        expect(mapsUrl('Jl. Melati 1', null)).toBe(
            'https://www.google.com/maps/search/?api=1&query=Jl.%20Melati%201',
        );
        expect(mapsUrl('', 'Jl. Mawar 2')).toBe(
            'https://www.google.com/maps/search/?api=1&query=Jl.%20Mawar%202',
        );
    });

    it('menyusun pesan salin dengan tanggal lengkap, waktu, alamat, dan kode', () => {
        const message = clientMessage({
            code: 'J-7',
            clientName: 'Bu Sari',
            date: '2026-12-17',
            start_time: '10:00',
            duration_min: 60,
            time_exact: false,
            window: 'pagi',
            windows: WINDOWS,
            job_type: 'laptop_komputer',
            location: '',
            clientAddress: 'Jl. Melati 1',
            status: 'tentatif',
        });

        expect(message).toContain('Kamis, 17 Desember 2026');
        expect(message).toContain('07.00 - 11.00 WIB');
        expect(message).toContain('Alamat: Jl. Melati 1');
        expect(message).toContain('Kode jadwal: J-7');
    });
});
