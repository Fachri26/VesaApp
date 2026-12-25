const BULAN_PANJANG = [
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

const BULAN_PENDEK = ['Jan', 'Feb', 'Mar', 'Apr', 'Mei', 'Jun', 'Jul', 'Agu', 'Sep', 'Okt', 'Nov', 'Des'];

const WIB_OFFSET_MS = 7 * 60 * 60 * 1000;

type DateParts = { year: number; month: number; day: number };

function isBlank(value: unknown): boolean {
    return value === null || value === undefined || value === '';
}

function toWibDate(value: Date): Date {
    return new Date(value.getTime() + WIB_OFFSET_MS);
}

function parseDateParts(value: string | Date | number | null | undefined): DateParts | null {
    if (isBlank(value)) {
        return null;
    }

    if (value instanceof Date) {
        if (Number.isNaN(value.getTime())) {
            return null;
        }

        const wib = toWibDate(value);

        return { year: wib.getUTCFullYear(), month: wib.getUTCMonth() + 1, day: wib.getUTCDate() };
    }

    if (typeof value === 'string') {
        const text = value.trim();

        if (/^\d{4}-\d{2}-\d{2}$/.test(text)) {
            const [year, month, day] = text.split('-').map(Number);
            const check = new Date(Date.UTC(year, month - 1, day));

            if (
                month < 1 ||
                month > 12 ||
                day < 1 ||
                check.getUTCFullYear() !== year ||
                check.getUTCMonth() !== month - 1 ||
                check.getUTCDate() !== day
            ) {
                return null;
            }

            return { year, month, day };
        }

        if (/^\d{4}-\d{2}-\d{2}T/.test(text)) {
            const parsed = new Date(text);

            return Number.isNaN(parsed.getTime()) ? null : parseDateParts(parsed);
        }

        return null;
    }

    if (typeof value === 'number') {
        return parseDateParts(new Date(value));
    }

    return null;
}

export function formatRupiah(value: number | string | bigint | null | undefined): string {
    if (isBlank(value)) {
        return '-';
    }

    let digits: string;

    if (typeof value === 'bigint') {
        digits = value.toString();
    } else if (typeof value === 'number') {
        if (!Number.isFinite(value)) {
            return '-';
        }

        digits = Math.trunc(value).toString();
    } else {
        const original = String(value).trim();
        const text = original.replace(/^Rp\s*/i, '').replace(/\s+/g, '');

        if (text === '') {
            return '-';
        }

        if (/^-?\d+$/.test(text)) {
            digits = text;
        } else if (/^Rp\s*-?\d{1,3}(\.\d{3})+$/i.test(original)) {
            digits = text.replace(/\./g, '');
        } else {
            return '-';
        }
    }

    const negative = digits.startsWith('-');
    const absolute = negative ? digits.slice(1) : digits;
    const grouped = absolute.replace(/\B(?=(\d{3})+(?!\d))/g, '.');

    return `${negative ? '-' : ''}Rp ${grouped}`;
}

export function formatTanggal(value: string | Date | number | null | undefined): string {
    const parts = parseDateParts(value);

    if (parts === null) {
        return '-';
    }

    return `${parts.day} ${BULAN_PANJANG[parts.month - 1]} ${parts.year}`;
}

export function formatTanggalTabel(value: string | Date | number | null | undefined): string {
    const parts = parseDateParts(value);

    if (parts === null) {
        return '-';
    }

    return `${parts.day} ${BULAN_PENDEK[parts.month - 1]} ${parts.year}`;
}

export function formatJamWib(value: string | Date | number | null | undefined): string {
    if (isBlank(value)) {
        return '-';
    }

    if (typeof value === 'string') {
        const text = value.trim();

        if (text === '') {
            return '-';
        }

        const simple = text.match(/^(\d{1,2})[:.](\d{2})(?:\s*WIB)?$/i);

        if (simple !== null) {
            return `${simple[1].padStart(2, '0')}.${simple[2]} WIB`;
        }

        if (/^\d{4}-\d{2}-\d{2}T/.test(text)) {
            const parsed = new Date(text);

            return Number.isNaN(parsed.getTime()) ? '-' : formatJamWib(parsed);
        }

        return '-';
    }

    if (typeof value === 'number') {
        return formatJamWib(new Date(value));
    }

    if (Number.isNaN(value.getTime())) {
        return '-';
    }

    const wib = toWibDate(value);
    const hours = String(wib.getUTCHours()).padStart(2, '0');
    const minutes = String(wib.getUTCMinutes()).padStart(2, '0');

    return `${hours}.${minutes} WIB`;
}
