import { usePage } from '@inertiajs/react';
import PortalLayout from '../../Layouts/PortalLayout';
import StatusBadge from '../../Components/StatusBadge';
import StatusStepper from '../../Components/Portal/StatusStepper';
import type { PortalStatusStep } from '../../Components/Portal/StatusStepper';
import NoteList from '../../Components/Portal/NoteList';
import type { PortalNote } from '../../Components/Portal/NoteList';
import DocumentList from '../../Components/Portal/DocumentList';
import type { PortalDocument } from '../../Components/Portal/DocumentList';
import { formatJamWib, formatTanggal } from '../../lib/format';

interface UnitPortalData {
    code: string;
    status: string;
    status_label: string;
    steps: PortalStatusStep[];
    checklist: {
        bawaan: string[];
        kurang: string[];
        lebih: string[];
    };
    collected_at: string | null;
}

interface SchedulePortalData {
    code: string;
    date: string | null;
    starts_at: string | null;
    window_end: string | null;
    job_type: string;
    location: string | null;
    status: string;
}

interface PortalData {
    type: 'unit' | 'schedule';
    unit?: UnitPortalData;
    schedule?: SchedulePortalData;
    notes?: PortalNote[];
    documents: PortalDocument[];
}

interface Props {
    portal: PortalData;
    [key: string]: unknown;
}

const JOB_LABELS: Record<string, string> = {
    laptop_komputer: 'Laptop/komputer',
    cctv: 'CCTV',
    listrik_jaringan: 'Listrik/jaringan',
    lainnya: 'Lainnya',
};

const SCHEDULE_STATUS_LABELS: Record<string, string> = {
    terjadwal: 'Terjadwal',
    tentatif: 'Tentatif',
    menunggu_konfirmasi: 'Menunggu konfirmasi',
    selesai: 'Selesai',
    dibatalkan: 'Dibatalkan',
    belum_sepakat: 'Belum sepakat',
};

function scheduleTimeLabel(schedule: SchedulePortalData): string {
    if (schedule.starts_at === null) {
        return 'Waktu belum sepakat';
    }

    if (schedule.window_end !== null && schedule.window_end !== schedule.starts_at) {
        return `${formatJamWib(schedule.starts_at)} - ${formatJamWib(schedule.window_end)}`;
    }

    return formatJamWib(schedule.starts_at);
}

function ChecklistSummary({ checklist }: { checklist: UnitPortalData['checklist'] }) {
    const groups: { label: string; items: string[] }[] = [
        { label: 'Bawaan', items: checklist.bawaan },
        { label: 'Kurang', items: checklist.kurang },
        { label: 'Lebih', items: checklist.lebih },
    ];

    if (groups.every((group) => group.items.length === 0)) {
        return null;
    }

    return (
        <section className="rounded-card border border-outline bg-surface p-5">
            <h2 className="text-section-title text-text">Kelengkapan unit</h2>
            <dl className="mt-3 flex flex-col gap-3">
                {groups.map((group) => (
                    <div key={group.label} className="grid grid-cols-[88px_minmax(0,1fr)] gap-3 text-sm">
                        <dt className="text-text-muted">{group.label}</dt>
                        <dd className="break-words text-text">
                            {group.items.length > 0 ? group.items.join(', ') : '-'}
                        </dd>
                    </div>
                ))}
            </dl>
        </section>
    );
}

export default function PortalShow() {
    const { portal } = usePage<Props>().props;

    if (portal.type === 'unit' && portal.unit) {
        const unit = portal.unit;
        const collectedAt = unit.collected_at
            ? `${formatTanggal(unit.collected_at)} - ${formatJamWib(unit.collected_at)}`
            : null;

        return (
            <PortalLayout>
                <div>
                    <h1 className="text-page-title text-text">Status unit Anda</h1>
                    <p className="mt-1 text-sm text-text-muted">Unit {unit.code}</p>
                </div>

                <StatusStepper
                    status={unit.status}
                    statusLabel={unit.status_label}
                    steps={unit.steps}
                    collectedAt={collectedAt}
                    collectedLabel="Diambil pada"
                />

                <ChecklistSummary checklist={unit.checklist} />

                <NoteList notes={portal.notes ?? []} />

                <DocumentList documents={portal.documents} />
            </PortalLayout>
        );
    }

    if (portal.type === 'schedule' && portal.schedule) {
        const schedule = portal.schedule;
        const statusLabel = SCHEDULE_STATUS_LABELS[schedule.status] ?? schedule.status;

        return (
            <PortalLayout>
                <div>
                    <h1 className="text-page-title text-text">Jadwal layanan Anda</h1>
                    <p className="mt-1 text-sm text-text-muted">Jadwal {schedule.code}</p>
                </div>

                <section className="rounded-card border border-outline bg-surface p-5">
                    <div className="flex items-center justify-between gap-3 border-b border-outline pb-4">
                        <h2 className="text-section-title text-text">Rincian jadwal</h2>
                        <StatusBadge status={statusLabel} />
                    </div>
                    <dl className="mt-4 grid grid-cols-[104px_minmax(0,1fr)] gap-x-3 gap-y-3 text-sm">
                        <dt className="text-text-muted">Tanggal</dt>
                        <dd className="font-medium text-text">{formatTanggal(schedule.date)}</dd>
                        <dt className="text-text-muted">Waktu</dt>
                        <dd className="text-text">{scheduleTimeLabel(schedule)}</dd>
                        <dt className="text-text-muted">Pekerjaan</dt>
                        <dd className="text-text">{JOB_LABELS[schedule.job_type] ?? schedule.job_type}</dd>
                        <dt className="text-text-muted">Lokasi</dt>
                        <dd className="break-words text-text">{schedule.location ?? '-'}</dd>
                    </dl>
                </section>

                <DocumentList documents={portal.documents} />
            </PortalLayout>
        );
    }

    return (
        <PortalLayout>
            <section className="rounded-card border border-outline bg-surface p-5">
                <h1 className="text-section-title text-text">Data tidak tersedia</h1>
                <p className="mt-2 text-sm text-text-muted">Tautan ini tidak memiliki data yang dapat ditampilkan.</p>
            </section>
        </PortalLayout>
    );
}
