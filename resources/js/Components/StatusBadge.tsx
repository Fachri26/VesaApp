export type StatusColor = 'neutral' | 'info' | 'warning' | 'success' | 'danger';

export const STATUS_COLORS: Record<string, StatusColor> = {
    Draft: 'neutral',
    Diterima: 'neutral',
    Kedaluwarsa: 'neutral',
    Terjadwal: 'info',
    Terkirim: 'info',
    Terbit: 'info',
    Diagnosa: 'info',
    Dikerjakan: 'info',
    Tentatif: 'warning',
    'Menunggu konfirmasi': 'warning',
    'Belum sepakat': 'warning',
    'Menunggu Cair': 'warning',
    'Dibayar sebagian': 'warning',
    'Menunggu persetujuan': 'warning',
    Selesai: 'success',
    Lunas: 'success',
    Disetujui: 'success',
    Diambil: 'success',
    Dibatalkan: 'danger',
    Ditolak: 'danger',
};

const COLOR_CLASSES: Record<StatusColor, string> = {
    neutral: 'bg-neutral-bg text-neutral-fg',
    info: 'bg-info-bg text-info-fg',
    warning: 'bg-warning-bg text-warning-fg',
    success: 'bg-success-bg text-success-fg',
    danger: 'bg-danger-bg text-danger-fg',
};

export function statusColor(status: string): StatusColor {
    const color = STATUS_COLORS[status];

    if (color === undefined) {
        throw new RangeError(`Status tidak dikenal: ${status}`);
    }

    return color;
}

interface StatusBadgeProps {
    status: string;
    className?: string;
}

export default function StatusBadge({ status, className = '' }: StatusBadgeProps) {
    const color = statusColor(status);

    return (
        <span
            data-status-color={color}
            className={`inline-flex items-center whitespace-nowrap rounded-pill px-2.5 py-0.5 text-xs font-medium ${COLOR_CLASSES[color]} ${className}`}
        >
            {status}
        </span>
    );
}
