import { useState } from 'react';
import { Link, router } from '@inertiajs/react';
import Button from '../../Components/Button';
import ConfirmDialog from '../../Components/ConfirmDialog';
import StatusBadge from '../../Components/StatusBadge';
import LinkManager from '../../Components/Portal/LinkManager';
import {
    formatDateLong,
    formatWibDateTime,
    formatWibTime,
    isTentativeStatus,
    scheduleInterval,
} from '../../Components/Calendar/schedule';
import type { ScheduleRow } from '../../Components/Calendar/schedule';

interface SchedulePanelProps {
    schedule: ScheduleRow;
    onClose: () => void;
    onToast?: (message: string) => void;
}

const SOURCE_LABELS: Record<string, string> = {
    admin: 'Admin',
    bot: 'Bot Telegram',
    replay: 'Proses ulang',
    system: 'Sistem',
};

function panelTimeLabel(schedule: ScheduleRow): string {
    if (schedule.starts_at === null) {
        return 'Waktu belum sepakat';
    }

    const start = formatWibTime(schedule.starts_at);

    if (schedule.time_exact) {
        const interval = scheduleInterval(schedule);

        if (interval !== null) {
            const endHour = Math.floor(interval.endMin / 60) % 24;
            const endMinute = interval.endMin % 60;

            return `${start} - ${String(endHour).padStart(2, '0')}.${String(endMinute).padStart(2, '0')} WIB`;
        }

        return `${start} WIB`;
    }

    if (schedule.window_end !== null) {
        return `${start} - ${formatWibTime(schedule.window_end)} WIB`;
    }

    return `${start} WIB`;
}

export default function SchedulePanel({ schedule, onClose, onToast }: SchedulePanelProps) {
    const [processing, setProcessing] = useState(false);
    const [cancelOpen, setCancelOpen] = useState(false);
    const [copied, setCopied] = useState(false);
    const [actionError, setActionError] = useState<string | null>(null);

    const startParts = schedule.starts_at ? new Date(new Date(schedule.starts_at).getTime() + 7 * 60 * 60 * 1000) : null;
    const dateKey = startParts
        ? `${startParts.getUTCFullYear()}-${String(startParts.getUTCMonth() + 1).padStart(2, '0')}-${String(
              startParts.getUTCDate(),
          ).padStart(2, '0')}`
        : null;
    const headingDate = dateKey ? formatDateLong(dateKey) : 'Waktu belum sepakat';
    const address = (schedule.location && schedule.location.trim() !== '' ? schedule.location : schedule.client_address) ?? null;
    const tentative = isTentativeStatus(schedule.status);
    const canComplete = !schedule.is_cancelled && schedule.status !== 'selesai' && schedule.status !== 'belum_sepakat';
    const canCancel = !schedule.is_cancelled;

    const complete = () => {
        setActionError(null);
        setProcessing(true);
        router.post(
            `/jadwal/${schedule.id}/selesai`,
            { version: schedule.version },
            {
                onFinish: () => setProcessing(false),
                onError: (errors) => setActionError(errors.version ?? errors.schedule ?? 'Gagal menandai selesai.'),
            },
        );
    };

    const cancel = (reason: string) => {
        setActionError(null);
        setProcessing(true);
        router.post(
            `/jadwal/${schedule.id}/batalkan`,
            { version: schedule.version, reason: reason.trim() },
            {
                onFinish: () => {
                    setProcessing(false);
                    setCancelOpen(false);
                },
                onError: (errors) =>
                    setActionError(errors.version ?? errors.schedule ?? errors.reason ?? 'Gagal membatalkan jadwal.'),
            },
        );
    };

    const copyMessage = async () => {
        try {
            if (typeof navigator !== 'undefined' && navigator.clipboard?.writeText) {
                await navigator.clipboard.writeText(schedule.whatsapp_message);
                setCopied(true);
                onToast?.('Pesan WhatsApp disalin.');
            } else {
                onToast?.('Browser tidak mendukung salin otomatis.');
            }
        } catch {
            onToast?.('Gagal menyalin pesan.');
        }
    };

    return (
        <>
            <div className="fixed inset-0 z-30 bg-black/30 md:hidden" aria-hidden="true" onClick={onClose} />
            <aside
                aria-label={`Detail jadwal ${schedule.code}`}
                className="fixed inset-0 z-40 flex w-full flex-col overflow-y-auto bg-surface md:inset-y-0 md:left-auto md:right-0 md:w-[400px] md:border-l md:border-outline md:shadow-sm"
            >
                <div className="flex items-start justify-between gap-3 border-b border-outline p-4">
                    <div className="min-w-0">
                        <p className="text-xs font-semibold uppercase tracking-wide text-text-muted">{headingDate}</p>
                        <h2 className="mt-1 break-words text-section-title text-text">{schedule.client_name}</h2>
                        <div className="mt-1 flex flex-wrap items-center gap-2">
                            <span className="font-mono text-xs text-text-muted">{schedule.code}</span>
                            <StatusBadge status={schedule.status_label} />
                            {tentative ? <span className="text-xs italic text-text-muted">belum pasti</span> : null}
                        </div>
                    </div>
                    <button
                        type="button"
                        aria-label="Tutup panel"
                        onClick={onClose}
                        className="inline-flex h-11 w-11 min-h-[44px] min-w-[44px] shrink-0 items-center justify-center rounded-control text-lg text-text hover:bg-surface-muted"
                    >
                        ×
                    </button>
                </div>

                <div className="flex flex-col gap-4 p-4">
                    {schedule.conflict_ids.length > 0 ? (
                        <p
                            role="alert"
                            className="rounded-card border border-danger-fg/30 bg-danger-bg px-3 py-2 text-sm text-danger-fg"
                        >
                            Jadwal ini bentrok dengan jadwal lain pada waktu yang sama.
                        </p>
                    ) : null}

                    {actionError ? (
                        <p role="alert" className="rounded-card border border-danger-fg/30 bg-danger-bg px-3 py-2 text-sm text-danger-fg">
                            {actionError}
                        </p>
                    ) : null}

                    <dl className="grid grid-cols-[96px_minmax(0,1fr)] gap-x-3 gap-y-2 text-sm">
                        <dt className="text-text-muted">Waktu</dt>
                        <dd className="font-medium text-text">{panelTimeLabel(schedule)}</dd>
                        <dt className="text-text-muted">Pekerjaan</dt>
                        <dd className="text-text">{schedule.job_type_label}</dd>
                        <dt className="text-text-muted">Alamat</dt>
                        <dd className="break-words text-text">{address ?? '-'}</dd>
                        {schedule.problem ? (
                            <>
                                <dt className="text-text-muted">Catatan</dt>
                                <dd className="break-words text-text">{schedule.problem}</dd>
                            </>
                        ) : null}
                    </dl>

                    <div className="rounded-card border border-outline bg-surface-muted/40 p-3">
                        <h3 className="mb-2 text-label font-semibold text-text">Rincian</h3>
                        <dl className="grid grid-cols-[96px_minmax(0,1fr)] gap-x-3 gap-y-1.5 text-sm">
                            <dt className="text-text-muted">Pengingat</dt>
                            <dd className="text-text">
                                {schedule.reminder_enabled ? 'Aktif · 30 menit sebelum' : 'Nonaktif'}
                            </dd>
                            <dt className="text-text-muted">Konfirmasi</dt>
                            <dd className="text-text">{schedule.status_label}</dd>
                            <dt className="text-text-muted">Teknisi</dt>
                            <dd className="text-text">
                                {schedule.contact_name
                                    ? `${schedule.contact_name}${schedule.contact_phone ? ` · ${schedule.contact_phone}` : ''}`
                                    : '-'}
                            </dd>
                        </dl>
                    </div>

                    <LinkManager
                        subjectType="schedule"
                        subjectId={schedule.id}
                        tokens={schedule.portal_tokens}
                        onToast={onToast}
                    />

                    <section aria-label="Riwayat jadwal">
                        <h3 className="mb-2 text-label font-semibold text-text">Riwayat</h3>
                        {schedule.history.length === 0 ? (
                            <p className="text-sm text-text-muted">Belum ada riwayat.</p>
                        ) : (
                            <ol className="flex flex-col gap-2">
                                {schedule.history.map((item) => (
                                    <li key={`${item.version}-${item.created_at ?? ''}`} className="flex gap-2 text-sm">
                                        <span
                                            aria-hidden="true"
                                            className="mt-1.5 h-2 w-2 shrink-0 rounded-pill bg-primary"
                                        />
                                        <span className="min-w-0">
                                            <span className="block text-text">
                                                Versi {item.version} · {SOURCE_LABELS[item.source] ?? item.source}
                                            </span>
                                            <span className="block text-xs text-text-muted">
                                                {formatWibDateTime(item.created_at)}
                                            </span>
                                        </span>
                                    </li>
                                ))}
                            </ol>
                        )}
                    </section>

                    <div className="flex flex-col gap-2">
                        <div className="flex flex-wrap gap-2">
                            {canComplete ? (
                                <Button onClick={complete} loading={processing} disabled={processing}>
                                    Tandai selesai
                                </Button>
                            ) : null}
                            {!schedule.is_cancelled ? (
                                <Link
                                    href={`/jadwal/${schedule.id}/ubah`}
                                    className="inline-flex min-h-[44px] items-center justify-center rounded-control border border-outline-input bg-surface px-4 text-label text-text hover:bg-surface-muted"
                                >
                                    Ubah
                                </Link>
                            ) : null}
                            <Link
                                href={`/unit/baru?client_id=${schedule.client_id}&schedule_id=${schedule.id}`}
                                className="inline-flex min-h-[44px] items-center justify-center rounded-control border border-outline-input bg-surface px-4 text-label text-text hover:bg-surface-muted"
                            >
                                Catat unit
                            </Link>
                            {canCancel ? (
                                <Button variant="danger" onClick={() => setCancelOpen(true)} disabled={processing}>
                                    Batalkan
                                </Button>
                            ) : null}
                        </div>

                        <div className="flex flex-wrap gap-2">
                            <Button variant="secondary" onClick={copyMessage}>
                                Salin pesan WhatsApp
                            </Button>
                            {schedule.maps_url ? (
                                <a
                                    href={schedule.maps_url}
                                    target="_blank"
                                    rel="noopener noreferrer"
                                    className="inline-flex min-h-[44px] items-center justify-center rounded-control border border-outline-input bg-surface px-4 text-label text-text hover:bg-surface-muted"
                                >
                                    Buka Maps
                                </a>
                            ) : null}
                        </div>
                        {copied ? (
                            <p role="status" className="text-xs text-success-fg">
                                Pesan disalin.
                            </p>
                        ) : null}
                    </div>
                </div>
            </aside>

            <ConfirmDialog
                open={cancelOpen}
                title={`Batalkan jadwal ${schedule.code}?`}
                description={`Jadwal untuk ${schedule.client_name} akan berstatus dibatalkan dan disembunyikan dari kalender. Tindakan ini dicatat di riwayat.`}
                confirmLabel="Batalkan jadwal"
                variant="danger"
                processing={processing}
                requireReason
                reasonLabel="Alasan pembatalan"
                reasonRequiredMessage="Tulis alasan pembatalan sebelum melanjutkan."
                onConfirm={cancel}
                onCancel={() => setCancelOpen(false)}
            />
        </>
    );
}
