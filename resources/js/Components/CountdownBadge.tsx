interface CountdownBadgeProps {
    remainingDays: number;
    retentionDays?: number;
    className?: string;
}

export default function CountdownBadge({ remainingDays, retentionDays = 30, className = '' }: CountdownBadgeProps) {
    const days = Math.max(0, Math.trunc(remainingDays));
    const expired = days <= 0;
    const urgent = days <= 3;
    const tone = expired
        ? 'bg-danger-bg text-danger-fg'
        : urgent
          ? 'bg-warning-bg text-warning-fg'
          : 'bg-info-bg text-info-fg';

    return (
        <span
            data-testid="countdown-badge"
            data-remaining-days={days}
            title={`Pesan asli dihapus setelah ${retentionDays} hari sejak diterima.`}
            className={`inline-flex items-center whitespace-nowrap rounded-pill px-2.5 py-0.5 text-xs font-semibold tabular-nums ${tone} ${className}`}
        >
            {expired ? 'Batas retensi tercapai' : `Sisa ${days} hari`}
        </span>
    );
}
