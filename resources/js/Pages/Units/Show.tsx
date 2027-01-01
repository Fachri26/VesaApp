import { useEffect, useState } from 'react';
import { Link, router, usePage } from '@inertiajs/react';
import AppLayout from '../../Layouts/AppLayout';
import PageHeader from '../../Components/PageHeader';
import StatusBadge from '../../Components/StatusBadge';
import ConfirmDialog from '../../Components/ConfirmDialog';
import Toast from '../../Components/Toast';
import StatusStepper from '../../Components/Units/StatusStepper';
import ChecklistEditor from '../../Components/Units/ChecklistEditor';
import NoteList from '../../Components/Units/NoteList';
import ApprovalForm from '../../Components/Units/ApprovalForm';
import type { UnitChecklistData } from '../../Components/Units/ChecklistEditor';
import type { UnitNoteRow } from '../../Components/Units/NoteList';
import type { UnitNoteChannelOption, UnitStatusLogRow } from '../../Components/Units/types';
import { formatJamWib, formatRupiah, formatTanggalTabel } from '../../lib/format';
import type { PageProps } from '../../types/inertia';

interface UnitDetail {
    id: number;
    code: string;
    client: { id: number; name: string; address: string | null } | null;
    schedule: { id: number; code: string; starts_at: string | null } | null;
    checklist: UnitChecklistData;
    status: string;
    status_label: string;
    collected_at: string | null;
    version: number;
    created_at: string | null;
    updated_at: string | null;
}

interface Props extends PageProps {
    unit: UnitDetail;
    notes: UnitNoteRow[];
    statusLogs: UnitStatusLogRow[];
    statuses: { value: string; label: string }[];
    nextStatus: { value: string; label: string } | null;
    channels: UnitNoteChannelOption[];
    statusLinkAvailable: boolean;
}

export default function UnitShow() {
    const page = usePage<Props>();
    const { auth, nav, unit, notes, statusLogs, statuses, nextStatus, channels, statusLinkAvailable } = page.props;
    const errors = (page.props.errors ?? {}) as Record<string, string | undefined>;
    const flash = (page as unknown as { flash?: Record<string, unknown> }).flash;
    const flashStatus = typeof flash?.status === 'string' ? flash.status : null;

    const [toast, setToast] = useState<{ message: string; tone: 'success' | 'danger' | 'info' } | null>(null);
    const [transitionProcessing, setTransitionProcessing] = useState(false);
    const [checklistProcessing, setChecklistProcessing] = useState(false);
    const [noteProcessing, setNoteProcessing] = useState(false);
    const [approveProcessing, setApproveProcessing] = useState(false);
    const [confirmDiambil, setConfirmDiambil] = useState(false);
    const [noteReset, setNoteReset] = useState(0);
    const [amount, setAmount] = useState('');
    const [channel, setChannel] = useState('');
    const [evidence, setEvidence] = useState('');

    useEffect(() => {
        if (flashStatus) {
            setToast({ message: flashStatus, tone: 'success' });
        }
    }, [flashStatus]);

    const latestApproval =
        [...statusLogs].reverse().find((log) => log.approved_amount !== null) ?? null;

    const transition = (target: string) => {
        setTransitionProcessing(true);
        setToast(null);

        const payload: Record<string, unknown> = {
            status: target,
            version: unit.version,
        };

        if (unit.status === 'menunggu_persetujuan' && target === 'dikerjakan') {
            if (amount !== '') {
                payload.approved_amount = Number(amount);
                payload.channel = channel;
            }

            if (evidence.trim() !== '') {
                payload.evidence = evidence.trim();
            }
        }

        router.post(`/unit/${unit.id}/transisi`, payload, {
            preserveScroll: true,
            onSuccess: () => {
                setConfirmDiambil(false);
                setAmount('');
                setChannel('');
                setEvidence('');
            },
            onError: (serverErrors) => {
                const failure = serverErrors as Record<string, string | undefined>;
                setConfirmDiambil(false);
                setToast({
                    message:
                        failure.status ??
                        failure.version ??
                        failure.channel ??
                        failure.approved_amount ??
                        'Gagal mengubah status unit.',
                    tone: 'danger',
                });
            },
            onFinish: () => setTransitionProcessing(false),
        });
    };

    const handleNext = () => {
        if (nextStatus === null) {
            return;
        }

        if (nextStatus.value === 'diambil') {
            setConfirmDiambil(true);
            return;
        }

        transition(nextStatus.value);
    };

    const saveChecklist = (checklist: UnitChecklistData) => {
        setChecklistProcessing(true);
        setToast(null);

        router.post(
            `/unit/${unit.id}/checklist`,
            { checklist, version: unit.version },
            {
                preserveScroll: true,
                onSuccess: () => setToast({ message: 'Checklist unit diperbarui.', tone: 'success' }),
                onError: (serverErrors) => {
                    const failure = serverErrors as Record<string, string | undefined>;
                    setToast({
                        message: failure.checklist ?? failure.version ?? 'Checklist gagal disimpan.',
                        tone: 'danger',
                    });
                },
                onFinish: () => setChecklistProcessing(false),
            },
        );
    };

    const addNote = (body: string, clientVisible: boolean) => {
        setNoteProcessing(true);
        setToast(null);

        router.post(
            `/unit/${unit.id}/catatan`,
            { body, client_visible: clientVisible },
            {
                preserveScroll: true,
                onSuccess: () => {
                    setNoteReset((value) => value + 1);
                    setToast({ message: 'Catatan kondisi ditambahkan.', tone: 'success' });
                },
                onError: (serverErrors) => {
                    const failure = serverErrors as Record<string, string | undefined>;
                    setToast({
                        message: failure.body ?? 'Catatan gagal ditambahkan.',
                        tone: 'danger',
                    });
                },
                onFinish: () => setNoteProcessing(false),
            },
        );
    };

    const approve = () => {
        if (amount === '') {
            setToast({ message: 'Nominal persetujuan wajib diisi.', tone: 'danger' });
            return;
        }

        if (channel === '') {
            setToast({ message: 'Saluran persetujuan wajib dipilih.', tone: 'danger' });
            return;
        }

        setApproveProcessing(true);
        setToast(null);

        router.post(
            `/unit/${unit.id}/persetujuan`,
            {
                approved_amount: Number(amount),
                channel,
                evidence: evidence.trim() !== '' ? evidence.trim() : null,
            },
            {
                preserveScroll: true,
                onSuccess: () => {
                    setAmount('');
                    setChannel('');
                    setEvidence('');
                    setToast({ message: 'Persetujuan biaya dicatat.', tone: 'success' });
                },
                onError: (serverErrors) => {
                    const failure = serverErrors as Record<string, string | undefined>;
                    setToast({
                        message:
                            failure.approved_amount ??
                            failure.channel ??
                            failure.evidence ??
                            'Persetujuan gagal dicatat.',
                        tone: 'danger',
                    });
                },
                onFinish: () => setApproveProcessing(false),
            },
        );
    };

    const subtitleParts = [
        unit.client ? `Klien ${unit.client.name}` : null,
        unit.created_at ? `masuk ${formatTanggalTabel(unit.created_at)}` : null,
        unit.schedule ? `jadwal ${unit.schedule.code}` : null,
    ].filter((part): part is string => part !== null);

    return (
        <AppLayout reviewCount={nav.reviewCount} currentPath="/unit" user={auth.user}>
            <div className="mb-2">
                <Link href="/unit" className="text-sm font-medium text-primary underline">
                    ← Kembali ke unit
                </Link>
            </div>

            <PageHeader
                title={`${unit.code} · ${unit.client?.name ?? 'Klien'}`}
                description={subtitleParts.join(' · ')}
                actions={<StatusBadge status={unit.status_label} />}
            />

            <div className="grid grid-cols-1 gap-6 lg:grid-cols-3">
                <div className="flex min-w-0 flex-col gap-6 lg:col-span-2">
                    <StatusStepper
                        status={unit.status}
                        statuses={statuses}
                        nextStatus={nextStatus}
                        processing={transitionProcessing}
                        onNext={handleNext}
                    />

                    <ChecklistEditor
                        checklist={unit.checklist}
                        version={unit.version}
                        processing={checklistProcessing}
                        error={errors.checklist ?? null}
                        onSave={saveChecklist}
                    />

                    <NoteList
                        notes={notes}
                        processing={noteProcessing}
                        error={errors.body ?? null}
                        resetSignal={noteReset}
                        onSubmit={addNote}
                    />
                </div>

                <div className="flex min-w-0 flex-col gap-6">
                    <ApprovalForm
                        status={unit.status}
                        version={unit.version}
                        channels={channels}
                        amount={amount}
                        channel={channel}
                        evidence={evidence}
                        latestApproval={latestApproval}
                        processing={approveProcessing || transitionProcessing}
                        errors={errors}
                        onChange={(field, value) => {
                            if (field === 'amount') {
                                setAmount(value);
                            } else if (field === 'channel') {
                                setChannel(value);
                            } else {
                                setEvidence(value);
                            }
                        }}
                        onApprove={approve}
                    />

                    <section className="rounded-card border border-outline bg-surface p-5">
                        <h2 className="text-section-title text-text">Tautan status klien</h2>
                        <p className="mt-1 text-sm text-text-muted">
                            Bagikan tautan ini agar klien melihat tahap dan catatan yang tampil ke klien.
                        </p>
                        <div className="mt-3 flex items-center gap-2">
                            <input
                                type="text"
                                readOnly
                                disabled
                                value=""
                                data-available={statusLinkAvailable}
                                placeholder="Belum tersedia"
                                aria-label="Tautan status klien"
                                className="min-h-[44px] min-w-0 flex-1 rounded-control border border-outline-input bg-surface-muted px-3 text-sm text-text-muted disabled:cursor-not-allowed"
                            />
                            <button
                                type="button"
                                disabled
                                className="inline-flex min-h-[44px] items-center justify-center rounded-control border border-outline-input bg-surface px-4 text-label font-semibold text-text-muted opacity-60 disabled:cursor-not-allowed"
                            >
                                Salin
                            </button>
                        </div>
                        <p className="mt-2 text-xs text-text-muted">
                            Tombol salin tautan aktif setelah portal klien tersedia (T-058).
                        </p>
                    </section>

                    <section className="rounded-card border border-outline bg-surface p-5">
                        <h2 className="text-section-title text-text">Riwayat status</h2>
                        {statusLogs.length === 0 ? (
                            <p className="mt-2 text-sm text-text-muted">Belum ada perubahan status.</p>
                        ) : (
                            <ol className="mt-3 flex flex-col gap-3">
                                {statusLogs.map((log) => (
                                    <li key={log.id} className="flex gap-2 text-sm">
                                        <span
                                            aria-hidden="true"
                                            className="mt-1.5 h-2 w-2 shrink-0 rounded-pill bg-primary"
                                        />
                                        <span className="min-w-0">
                                            <span className="block font-medium text-text">{log.status_label}</span>
                                            <span className="block text-xs text-text-muted">
                                                {formatTanggalTabel(log.created_at)} · {formatJamWib(log.created_at)} ·{' '}
                                                {log.actor}
                                            </span>
                                            {log.approved_amount !== null ? (
                                                <span className="mt-0.5 block text-xs text-text">
                                                    Disetujui {formatRupiah(log.approved_amount)}
                                                    {log.channel ? ` via ${log.channel}` : ''}
                                                </span>
                                            ) : null}
                                        </span>
                                    </li>
                                ))}
                            </ol>
                        )}
                    </section>
                </div>
            </div>

            <ConfirmDialog
                open={confirmDiambil}
                title={`Tandai unit ${unit.code} diambil?`}
                description="Status Diambil bersifat final dan mencatat waktu pengambilan. Catatan kondisi akan dihapus otomatis 7 hari setelah pengambilan."
                confirmLabel="Tandai diambil"
                processing={transitionProcessing}
                onConfirm={() => transition('diambil')}
                onCancel={() => setConfirmDiambil(false)}
            />

            <Toast
                message={toast?.message ?? null}
                tone={toast?.tone ?? 'success'}
                onClose={() => setToast(null)}
            />
        </AppLayout>
    );
}
