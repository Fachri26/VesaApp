import type { PortalTokenSummary } from '../Portal/types';

export interface ScheduleHistoryItem {
    version: number;
    source: string;
    created_at: string | null;
    status: string | null;
}

export interface ScheduleRow {
    id: number;
    code: string;
    client_id: number;
    client_name: string;
    client_address: string | null;
    contact_id: number | null;
    contact_name: string | null;
    contact_phone: string | null;
    job_type: string;
    job_type_label: string;
    starts_at: string | null;
    window_end: string | null;
    duration_min: number;
    time_exact: boolean;
    location: string | null;
    problem: string | null;
    status: string;
    status_label: string;
    completed_on: string | null;
    version: number;
    reminder_enabled: boolean;
    deleted_at: string | null;
    is_cancelled: boolean;
    conflict_ids: number[];
    maps_url: string | null;
    whatsapp_message: string;
    history: ScheduleHistoryItem[];
    portal_tokens: PortalTokenSummary[];
}

export interface PreviewSchedule {
    id: number;
    code: string;
    client_name: string;
    job_type_label: string;
    status: string;
    status_label: string;
    starts_at: string | null;
    window_end: string | null;
    duration_min: number;
    time_exact: boolean;
    is_tentative: boolean;
}

export interface WindowOption {
    value: string;
    label: string;
    start: string;
    end: string;
    range: string;
}

export interface ClientOption {
    id: number;
    name: string;
    address: string | null;
    contacts: { id: number; name: string; phone: string | null }[];
}

export interface Interval {
    date: string;
    startMin: number;
    endMin: number;
}

export const JOB_TYPE_OPTIONS = [
    { value: 'laptop_komputer', label: 'Laptop/komputer' },
    { value: 'cctv', label: 'CCTV' },
    { value: 'listrik_jaringan', label: 'Listrik/jaringan' },
    { value: 'lainnya', label: 'Lainnya' },
];

export const STATUS_OPTIONS = [
    { value: 'terjadwal', label: 'Terjadwal' },
    { value: 'tentatif', label: 'Tentatif' },
    { value: 'menunggu_konfirmasi', label: 'Menunggu konfirmasi' },
    { value: 'selesai', label: 'Selesai' },
    { value: 'belum_sepakat', label: 'Belum sepakat' },
];

export const HARI_PANJANG = ['Minggu', 'Senin', 'Selasa', 'Rabu', 'Kamis', 'Jumat', 'Sabtu'];
export const HARI_PENDEK = ['Min', 'Sen', 'Sel', 'Rab', 'Kam', 'Jum', 'Sab'];
export const BULAN_PANJANG = [
    'Januari',
    'Februari',
    'Maret',
    'April',
    'Mei',
    'Juni',
    'Juli',
    'Agustus',
    'September',
    'Oktober',
    'November',
    'Desember',
];

const WIB_OFFSET_MS = 7 * 60 * 60 * 1000;

export function jobTypeLabel(value: string): string {
    return JOB_TYPE_OPTIONS.find((option) => option.value === value)?.label ?? 'Lainnya';
}

export function jobTypeColorClass(value: string): string {
    switch (value) {
        case 'laptop_komputer':
            return 'border-l-[#1e3a8a] bg-[#eef2ff]';
        case 'cctv':
            return 'border-l-[#0369a1] bg-[#e0f2fe]';
        case 'listrik_jaringan':
            return 'border-l-[#b45309] bg-[#fef3c7]';
        default:
            return 'border-l-neutral-fg bg-neutral-bg';
    }
}

export function jobTypeBarClass(value: string): string {
    switch (value) {
        case 'laptop_komputer':
            return 'bg-[#1e3a8a]';
        case 'cctv':
            return 'bg-[#0369a1]';
        case 'listrik_jaringan':
            return 'bg-[#b45309]';
        default:
            return 'bg-neutral-fg';
    }
}

export function parseDateKey(value: string): Date {
    const [year, month, day] = value.split('-').map(Number);

    return new Date(Date.UTC(year, (month || 1) - 1, day || 1));
}

export function dateKey(date: Date): string {
    const year = date.getUTCFullYear();
    const month = String(date.getUTCMonth() + 1).padStart(2, '0');
    const day = String(date.getUTCDate()).padStart(2, '0');

    return `${year}-${month}-${day}`;
}

export function addDays(value: string, days: number): string {
    const date = parseDateKey(value);
    date.setUTCDate(date.getUTCDate() + days);

    return dateKey(date);
}

export function startOfWeekMonday(value: string): string {
    const date = parseDateKey(value);
    const day = date.getUTCDay();
    const offset = day === 0 ? -6 : 1 - day;
    date.setUTCDate(date.getUTCDate() + offset);

    return dateKey(date);
}

export function formatDateLong(value: string): string {
    const date = parseDateKey(value);

    return `${HARI_PANJANG[date.getUTCDay()]}, ${date.getUTCDate()} ${BULAN_PANJANG[date.getUTCMonth()]} ${date.getUTCFullYear()}`;
}

export function formatDateShort(value: string): string {
    const date = parseDateKey(value);

    return `${date.getUTCDate()} ${BULAN_PANJANG[date.getUTCMonth()].slice(0, 3)} ${date.getUTCFullYear()}`;
}

export function formatDayNumber(value: string): string {
    return String(parseDateKey(value).getUTCDate());
}

export function formatWeekRange(startKey: string): string {
    const start = parseDateKey(startKey);
    const end = parseDateKey(addDays(startKey, 6));
    const startMonth = BULAN_PANJANG[start.getUTCMonth()];
    const endMonth = BULAN_PANJANG[end.getUTCMonth()];

    if (start.getUTCMonth() === end.getUTCMonth() && start.getUTCFullYear() === end.getUTCFullYear()) {
        return `${start.getUTCDate()} - ${end.getUTCDate()} ${endMonth} ${end.getUTCFullYear()}`;
    }

    return `${start.getUTCDate()} ${startMonth} - ${end.getUTCDate()} ${endMonth} ${end.getUTCFullYear()}`;
}

export function formatMonthLabel(value: string): string {
    const date = parseDateKey(value);

    return `${BULAN_PANJANG[date.getUTCMonth()]} ${date.getUTCFullYear()}`;
}

export function wibParts(iso: string | null): { date: string; minutes: number; hour: number; minute: number } | null {
    if (!iso) {
        return null;
    }

    const parsed = new Date(iso);

    if (Number.isNaN(parsed.getTime())) {
        return null;
    }

    const wib = new Date(parsed.getTime() + WIB_OFFSET_MS);
    const year = wib.getUTCFullYear();
    const month = String(wib.getUTCMonth() + 1).padStart(2, '0');
    const day = String(wib.getUTCDate()).padStart(2, '0');
    const hour = wib.getUTCHours();
    const minute = wib.getUTCMinutes();

    return {
        date: `${year}-${month}-${day}`,
        minutes: hour * 60 + minute,
        hour,
        minute,
    };
}

export function formatWibTime(iso: string | null): string {
    const parts = wibParts(iso);

    if (parts === null) {
        return '-';
    }

    return `${String(parts.hour).padStart(2, '0')}.${String(parts.minute).padStart(2, '0')}`;
}

export function formatWibDateTime(iso: string | null): string {
    if (!iso) {
        return '-';
    }

    const parts = wibParts(iso);

    if (parts === null) {
        return '-';
    }

    return `${formatDateShort(parts.date)} ${formatWibTime(iso)} WIB`;
}

export function scheduleInterval(schedule: {
    starts_at: string | null;
    window_end: string | null;
    duration_min: number;
    status: string;
    time_exact: boolean;
}): Interval | null {
    if (schedule.status === 'belum_sepakat' || schedule.starts_at === null) {
        return null;
    }

    const start = wibParts(schedule.starts_at);

    if (start === null) {
        return null;
    }

    const usesWindow = schedule.status === 'tentatif' || schedule.status === 'menunggu_konfirmasi';

    if (usesWindow && schedule.window_end !== null) {
        const end = wibParts(schedule.window_end);

        if (end !== null) {
            return { date: start.date, startMin: start.minutes, endMin: end.minutes };
        }
    }

    const duration = Math.max(1, Number(schedule.duration_min) || 60);

    return { date: start.date, startMin: start.minutes, endMin: start.minutes + duration };
}

export function intervalsOverlap(a: Interval, b: Interval): boolean {
    return a.date === b.date && a.startMin < b.endMin && b.startMin < a.endMin;
}

export function scheduleTimeLabel(schedule: {
    starts_at: string | null;
    window_end: string | null;
    time_exact: boolean;
    status: string;
}): string {
    if (schedule.starts_at === null) {
        return 'waktu belum sepakat';
    }

    if (schedule.time_exact) {
        return `${formatWibTime(schedule.starts_at)} WIB`;
    }

    if (schedule.window_end !== null) {
        return `${formatWibTime(schedule.starts_at)} - ${formatWibTime(schedule.window_end)} WIB`;
    }

    return `${formatWibTime(schedule.starts_at)} WIB`;
}

export function isTentativeStatus(status: string): boolean {
    return status === 'tentatif' || status === 'menunggu_konfirmasi';
}

export function candidateInterval(input: {
    date: string;
    start_time: string;
    duration_min: number | string;
    time_exact: boolean;
    window: string;
    status: string;
    windows: WindowOption[];
}): Interval | null {
    if (input.status === 'belum_sepakat') {
        return null;
    }

    const timeExact = input.time_exact && input.status !== 'tentatif';

    if (!timeExact) {
        const window = input.windows.find((item) => item.value === input.window);

        if (!window) {
            return null;
        }

        return {
            date: input.date,
            startMin: timeToMinutes(window.start),
            endMin: timeToMinutes(window.end),
        };
    }

    const startMin = timeToMinutes(input.start_time);

    if (startMin === null) {
        return null;
    }

    return {
        date: input.date,
        startMin,
        endMin: startMin + Math.max(1, Number(input.duration_min) || 60),
    };
}

export function timeToMinutes(value: string): number | null {
    const match = /^([01]\d|2[0-3]):([0-5]\d)$/.exec(value);

    if (match === null) {
        return null;
    }

    return Number(match[1]) * 60 + Number(match[2]);
}

export function minutesToTime(minutes: number): string {
    const normalized = ((Math.round(minutes) % 1440) + 1440) % 1440;
    const hour = Math.floor(normalized / 60);
    const minute = normalized % 60;

    return `${String(hour).padStart(2, '0')}:${String(minute).padStart(2, '0')}`;
}

export function findConflicts(
    candidate: Interval | null,
    schedules: PreviewSchedule[],
    excludeId?: number | null,
): PreviewSchedule[] {
    if (candidate === null) {
        return [];
    }

    return schedules.filter((schedule) => {
        if (excludeId !== null && excludeId !== undefined && schedule.id === excludeId) {
            return false;
        }

        const interval = scheduleInterval(schedule);

        return interval !== null && intervalsOverlap(candidate, interval);
    });
}

export function suggestSlots(
    input: {
        date: string;
        start_time: string;
        duration_min: number | string;
        windows: WindowOption[];
    },
    schedules: PreviewSchedule[],
    excludeId?: number | null,
): { date: string; start_time: string; label: string }[] {
    const duration = Math.max(1, Number(input.duration_min) || 60);
    const suggestions: { date: string; start_time: string; label: string }[] = [];
    const baseDate = input.date;
    const baseStart = timeToMinutes(input.start_time) ?? 8 * 60;
    const offsets = [60, 120, -60, 180, -120];
    const dayOffsets = [0, 1, 2, 3];

    for (const dayOffset of dayOffsets) {
        const date = addDays(baseDate, dayOffset);

        for (const minuteOffset of offsets) {
            const start = baseStart + minuteOffset;

            if (start < 7 * 60 || start + duration > 21 * 60) {
                continue;
            }

            const candidate: Interval = { date, startMin: start, endMin: start + duration };

            if (findConflicts(candidate, schedules, excludeId).length === 0) {
                const startTime = minutesToTime(start);

                suggestions.push({
                    date,
                    start_time: startTime,
                    label: `${formatDateShort(date)} · ${startTime.replace(':', '.')} WIB`,
                });
            }

            if (suggestions.length >= 3) {
                return suggestions;
            }
        }
    }

    return suggestions;
}

export function mapsUrl(location: string, clientAddress: string | null | undefined): string | null {
    const query = location.trim() !== '' ? location.trim() : (clientAddress ?? '').trim();

    if (query === '') {
        return null;
    }

    return `https://www.google.com/maps/search/?api=1&query=${encodeURIComponent(query)}`;
}

export function clientMessage(input: {
    code: string;
    clientName: string;
    date: string;
    start_time: string;
    duration_min: number | string;
    time_exact: boolean;
    window: string;
    windows: WindowOption[];
    job_type: string;
    location: string;
    clientAddress: string | null | undefined;
    status: string;
}): string {
    const lines = [`Halo ${input.clientName || 'Klien'}, berikut jadwal kunjungan kami:`];

    if (input.status === 'belum_sepakat') {
        lines.push('Tanggal: belum sepakat');
        lines.push('Waktu: belum pasti');
    } else {
        lines.push(`Tanggal: ${formatDateLong(input.date)}`);
        const timeExact = input.time_exact && input.status !== 'tentatif';

        if (timeExact) {
            lines.push(`Waktu: ${input.start_time.replace(':', '.')} WIB`);
        } else {
            const window = input.windows.find((item) => item.value === input.window);

            if (window) {
                lines.push(`Waktu: ${window.start.replace(':', '.')} - ${window.end.replace(':', '.')} WIB`);
            } else {
                lines.push(`Waktu: ${input.start_time.replace(':', '.')} WIB`);
            }
        }
    }

    lines.push(`Pekerjaan: ${jobTypeLabel(input.job_type)}`);

    const address = input.location.trim() !== '' ? input.location.trim() : (input.clientAddress ?? '').trim();

    if (address !== '') {
        lines.push(`Alamat: ${address}`);
    }

    lines.push(`Kode jadwal: ${input.code}`);

    return lines.join('\n');
}
