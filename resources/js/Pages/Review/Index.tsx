import { useEffect, useState } from 'react';
import { router, usePage } from '@inertiajs/react';
import { motion } from 'motion/react';
import AppLayout from '../../Layouts/AppLayout';
import PageHeader from '../../Components/PageHeader';
import EmptyState from '../../Components/EmptyState';
import Button from '../../Components/Button';
import Toast from '../../Components/Toast';
import ConfirmDialog from '../../Components/ConfirmDialog';
import ReplayComparison from '../../Components/ReplayComparison';
import type { ReplayComparisonData } from '../../Components/ReplayComparison';
import ConflictComparison from '../../Components/ConflictComparison';
import type { ConflictComparisonData, ConflictOption } from '../../Components/ConflictComparison';
import CountdownBadge from '../../Components/CountdownBadge';
import EntryEditDialog from '../../Components/EntryEditDialog';
import type {
    ExpenseEditData,
    ReviewCategoryOption,
    ReviewClientOption,
    ReviewScheduleOption,
    ReviewWindowOption,
    ScheduleEditData,
} from '../../Components/EntryEditDialog';
import { formatJamWib, formatTanggalTabel } from '../../lib/format';
import type { PageProps } from '../../types/inertia';

interface ReviewCounts {
    menunggu_konfirmasi: number;
    belum_sepakat: number;
    bentrok: number;
    pesan_gagal: number;
    total: number;
}

interface ReviewRow {
    key: string;
    type: 'schedule' | 'expense' | 'conflict' | 'message';
    id: number;
    message_id?: number;
    conflict_case_id?: number;
    code: string | null;
    kind?: string;
    kind_label?: string;
    reason: string;
    title: string;
    detail: string;
    client_name: string | null;
    source: string;
    source_label: string;
    time: string | null;
    status: string;
    status_label: string;
    version?: number;
    can_confirm: boolean;
    can_edit: boolean;
    can_delete: boolean;
    can_replay?: boolean;
    disabled_reason?: string | null;
    remaining_days?: number;
    retention_days?: number;
    last_error?: string | null;
    entry_type?: string;
    entry_id?: number | null;
    default_option?: string | null;
    options?: ConflictOption[];
    comparison?: ConflictComparisonData;
    edit?: ScheduleEditData | ExpenseEditData;
}

interface Props extends PageProps {
    tab: string;
    rows: ReviewRow[];
    counts: ReviewCounts;
    replayPreview: ReplayComparisonData | null;
    clients: ReviewClientOption[];
    categories: ReviewCategoryOption[];
    schedules: ReviewScheduleOption[];
    windows: ReviewWindowOption[];
    errors?: Record<string, string>;
}

type TabKey = 'menunggu_konfirmasi' | 'belum_sepakat' | 'bentrok' | 'pesan_gagal';

const TABS: { key: TabKey; label: string; countKey: TabKey }[] = [
    { key: 'menunggu_konfirmasi', label: 'Menunggu konfirmasi', countKey: 'menunggu_konfirmasi' },
    { key: 'belum_sepakat', label: 'Belum sepakat', countKey: 'belum_sepakat' },
    { key: 'bentrok', label: 'Bentrok', countKey: 'bentrok' },
    { key: 'pesan_gagal', label: 'Pesan gagal', countKey: 'pesan_gagal' },
];

const TAB_DESCRIPTIONS: Record<TabKey, string> = {
    menunggu_konfirmasi:
        'Konfirmasi jadwal dan pengeluaran yang belum dijawab. Periksa lalu konfirmasi, ubah, atau hapus.',
    belum_sepakat: 'Jadwal yang tanggal atau jamnya belum disepakati. Isi tanggal dan jam untuk mengaktifkannya.',
    bentrok: 'Data lama dan usulan baru ditampilkan berdampingan. Pilih penyelesaian sesuai jenis bentrok.',
    pesan_gagal: 'Pesan Telegram yang gagal diproses. Proses ulang atau abaikan sebelum pesan asli dihapus.',
};

const EMPTY_COPY: Record<TabKey, { title: string; description: string }> = {
    menunggu_konfirmasi: {
        title: 'Tidak ada entri menunggu konfirmasi',
        description: 'Konfirmasi jadwal dan pengeluaran dari bot akan muncul di sini.',
    },
    belum_sepakat: {
        title: 'Tidak ada jadwal belum sepakat',
        description: 'Jadwal yang tanggal atau jamnya belum disepakati akan muncul di sini.',
    },
    bentrok: {
        title: 'Tidak ada bentrok terbuka',
        description: 'Kasus mirip atau bentrok yang menunggu keputusan admin akan muncul di sini.',
    },
    pesan_gagal: {
        title: 'Tidak ada pesan gagal',
        description: 'Pesan Telegram yang gagal diproses akan muncul di sini beserta sisa hari retensinya.',
    },
};

const REVIEW_BADGE_CLASSES: Record<string, string> = {
    'Menunggu konfirmasi': 'bg-warning-bg text-warning-fg',
    'Belum sepakat': 'bg-warning-bg text-warning-fg',
    Bentrok: 'bg-danger-bg text-danger-fg',
    'Pesan gagal': 'bg-danger-bg text-danger-fg',
};

function isTabKey(value: string): value is TabKey {
    return TABS.some((tab) => tab.key === value);
}

export default function ReviewIndex() {
    const page = usePage<Props>();
    const { auth, nav, tab, rows, counts, replayPreview, clients, categories, schedules, windows } = page.props;
    const activeTab: TabKey = isTabKey(tab) ? tab : 'menunggu_konfirmasi';
    const errors = (page.props.errors ?? {}) as Record<string, string | undefined>;
    const flash = (page as unknown as { flash?: Record<string, unknown> }).flash;
    const flashStatus = typeof flash?.status === 'string' ? flash.status : null;
    const flashError = typeof flash?.error === 'string' ? flash.error : null;
    const versionError = errors.version ?? null;

    const [processingKey, setProcessingKey] = useState<string | null>(null);
    const [actionError, setActionError] = useState<string | null>(null);
    const [toast, setToast] = useState<{ message: string; tone: 'success' | 'danger' | 'info' } | null>(null);
    const [editTarget, setEditTarget] = useState<{ type: 'schedule' | 'expense'; row: ReviewRow } | null>(null);
    const [deleteTarget, setDeleteTarget] = useState<ReviewRow | null>(null);

    useEffect(() => {
        if (flashStatus) {
            setToast({ message: flashStatus, tone: 'success' });
        } else if (flashError) {
            setToast({ message: flashError, tone: 'danger' });
        }
    }, [flashStatus, flashError]);

    const navigateTab = (next: TabKey) => {
        setActionError(null);
        router.get(
            '/perlu-ditinjau',
            { tab: next },
            { preserveState: true, preserveScroll: true, replace: true },
        );
    };

    const onRequestError = (nextErrors: Record<string, string>) => {
        const message =
            nextErrors.version ??
            nextErrors.option ??
            nextErrors.reason ??
            Object.values(nextErrors)[0] ??
            'Aksi gagal diproses. Muat ulang halaman lalu coba lagi.';

        setActionError(message);
        setProcessingKey(null);
    };

    const confirmRow = (row: ReviewRow) => {
        setActionError(null);
        setProcessingKey(row.key);
        router.post(
            `/perlu-ditinjau/konfirmasi/${row.type}/${row.id}`,
            { version: row.version ?? 1 },
            {
                preserveScroll: true,
                onError: onRequestError,
                onFinish: () => setProcessingKey(null),
            },
        );
    };

    const deleteRow = (row: ReviewRow) => {
        setActionError(null);
        setProcessingKey(row.key);
        router.delete(`/perlu-ditinjau/${row.type}/${row.id}`, {
            data: { version: row.version ?? 1 },
            preserveScroll: true,
            onSuccess: () => setDeleteTarget(null),
            onError: (nextErrors) => {
                setDeleteTarget(null);
                onRequestError(nextErrors as Record<string, string>);
            },
            onFinish: () => setProcessingKey(null),
        });
    };

    const replayMessage = (row: ReviewRow) => {
        setActionError(null);
        setProcessingKey(row.key);
        router.post(
            `/perlu-ditinjau/pesan/${row.message_id ?? row.id}/proses-ulang`,
            {},
            {
                preserveScroll: true,
                onError: onRequestError,
                onFinish: () => setProcessingKey(null),
            },
        );
    };

    const ignoreMessage = (row: ReviewRow) => {
        setActionError(null);
        setProcessingKey(row.key);
        router.post(
            `/perlu-ditinjau/pesan/${row.message_id ?? row.id}/abaikan`,
            {},
            {
                preserveScroll: true,
                onError: onRequestError,
                onFinish: () => setProcessingKey(null),
            },
        );
    };

    const resolveConflict = (row: ReviewRow, option: string) => {
        setActionError(null);
        setProcessingKey(row.key);
        router.post(
            `/perlu-ditinjau/bentrok/${row.conflict_case_id ?? row.id}/selesaikan`,
            { option },
            {
                preserveScroll: true,
                onError: onRequestError,
                onFinish: () => setProcessingKey(null),
            },
        );
    };

    const reload = () => {
        router.reload();
    };

    const renderActions = (row: ReviewRow) => {
        const busy = processingKey === row.key;

        if (row.type === 'message') {
            const canReplay = Boolean(row.can_replay);

            return (
                <div className="flex flex-col items-stretch gap-2 sm:flex-row sm:items-center">
                    <Button
                        variant="primary"
                        onClick={() => replayMessage(row)}
                        loading={busy}
                        disabled={!canReplay || busy}
                        title={canReplay ? undefined : (row.disabled_reason ?? 'Pesan asli sudah dihapus.')}
                    >
                        Proses ulang
                    </Button>
                    <Button variant="secondary" onClick={() => ignoreMessage(row)} disabled={busy}>
                        Abaikan
                    </Button>
                </div>
            );
        }

        if (row.type === 'conflict') {
            return null;
        }

        return (
            <div className="flex flex-wrap items-center gap-2">
                {row.can_confirm ? (
                    <Button
                        variant="secondary"
                        className="border-primary text-primary"
                        onClick={() => confirmRow(row)}
                        loading={busy}
                        disabled={busy}
                    >
                        Konfirmasi
                    </Button>
                ) : null}
                {row.can_edit ? (
                    <Button
                        variant="secondary"
                        onClick={() => setEditTarget({ type: row.type as 'schedule' | 'expense', row })}
                        disabled={busy}
                    >
                        Ubah
                    </Button>
                ) : null}
                {row.can_delete ? (
                    <Button variant="danger" onClick={() => setDeleteTarget(row)} disabled={busy}>
                        Hapus
                    </Button>
                ) : null}
            </div>
        );
    };

    const renderRow = (row: ReviewRow) => {
        const busy = processingKey === row.key;
        const statusClass = REVIEW_BADGE_CLASSES[row.status_label] ?? 'bg-neutral-bg text-neutral-fg';
        const metaParts = [row.source_label, row.code, row.client_name ? `percakapan dengan ${row.client_name}` : null].filter(
            (part): part is string => typeof part === 'string' && part !== '',
        );
        const timePrefix = row.type === 'message' ? 'Diterima' : row.type === 'conflict' ? 'Dibuat' : 'Dikirim';

        return (
            <article
                key={row.key}
                data-testid={`review-row-${row.key}`}
                className="rounded-card border border-outline bg-surface p-4 md:p-5"
            >
                <div className="flex flex-col gap-4 md:flex-row md:items-start md:justify-between">
                    <div className="min-w-0 flex-1">
                        <div className="flex flex-wrap items-center gap-2">
                            <h2 className="text-section-title text-text">{row.title}</h2>
                            <span
                                className={`inline-flex items-center whitespace-nowrap rounded-pill px-2.5 py-0.5 text-xs font-medium ${statusClass}`}
                            >
                                {row.status_label}
                            </span>
                        </div>
                        <p className="mt-1 text-sm text-text-muted">{metaParts.join(' · ')}</p>
                        <p className="mt-2 break-words text-sm text-text">{row.detail}</p>

                        {row.type === 'message' ? (
                            <div className="mt-3 flex flex-col gap-2">
                                <div className="flex flex-wrap items-center gap-2">
                                    <CountdownBadge
                                        remainingDays={row.remaining_days ?? 0}
                                        retentionDays={row.retention_days ?? 30}
                                    />
                                    <span className="text-xs text-text-muted">
                                        Alasan: <span className="font-mono">{row.last_error ?? row.reason}</span>
                                    </span>
                                </div>
                                {row.disabled_reason ? (
                                    <p className="text-xs text-danger-fg">{row.disabled_reason}</p>
                                ) : null}
                            </div>
                        ) : null}
                    </div>

                    <div className="shrink-0">{renderActions(row)}</div>
                </div>

                {row.type === 'conflict' && row.comparison ? (
                    <div className="mt-4 border-t border-outline pt-4">
                        <ConflictComparison
                            kind={row.kind ?? 'K1'}
                            comparison={row.comparison}
                            options={row.options ?? []}
                            processing={busy}
                            onResolve={(option) => resolveConflict(row, option)}
                        />
                    </div>
                ) : null}

                <div className="mt-4 flex justify-end">
                    <p className="text-xs text-text-muted">
                        {timePrefix} {formatTanggalTabel(row.time)} · {formatJamWib(row.time)}
                    </p>
                </div>
            </article>
        );
    };

    const empty = EMPTY_COPY[activeTab];

    return (
        <AppLayout reviewCount={nav.reviewCount} currentPath="/perlu-ditinjau" user={auth.user}>
            <PageHeader
                title="Perlu ditinjau"
                description={`${counts.total} entri menunggu tindakan admin`}
            />

            <div
                role="tablist"
                aria-label="Kategori perlu ditinjau"
                className="mb-4 flex flex-wrap gap-4 border-b border-outline"
            >
                {TABS.map((item) => {
                    const selected = activeTab === item.key;

                    return (
                        <button
                            key={item.key}
                            type="button"
                            role="tab"
                            aria-selected={selected}
                            onClick={() => navigateTab(item.key)}
                            className={`relative -mb-px inline-flex min-h-[44px] items-center gap-1.5 border-b-2 border-transparent px-1 text-label transition-colors duration-150 ${
                                selected
                                    ? 'font-semibold text-accent-strong'
                                    : 'text-text-muted hover:text-text'
                            }`}
                        >
                            {item.label} ({counts[item.countKey]})
                            {selected ? (
                                <motion.span
                                    layoutId="review-tab-indicator"
                                    aria-hidden="true"
                                    className="absolute inset-x-0 -bottom-px h-0.5 rounded-pill bg-accent-strong"
                                    transition={{ type: 'spring', bounce: 0, duration: 0.4 }}
                                />
                            ) : null}
                        </button>
                    );
                })}
            </div>

            <p className="mb-4 text-sm text-text-muted">{TAB_DESCRIPTIONS[activeTab]}</p>

            {versionError ? (
                <div
                    role="alert"
                    className="mb-4 flex flex-col gap-3 rounded-card border border-danger-fg/30 bg-danger-bg px-4 py-3 text-sm text-danger-fg sm:flex-row sm:items-center sm:justify-between"
                >
                    <span>{versionError}</span>
                    <Button variant="secondary" onClick={reload}>
                        Muat ulang
                    </Button>
                </div>
            ) : null}

            {actionError && actionError !== versionError ? (
                <div
                    role="alert"
                    className="mb-4 flex flex-col gap-3 rounded-card border border-danger-fg/30 bg-danger-bg px-4 py-3 text-sm text-danger-fg sm:flex-row sm:items-center sm:justify-between"
                >
                    <span>{actionError}</span>
                    <Button variant="secondary" onClick={reload}>
                        Muat ulang
                    </Button>
                </div>
            ) : null}

            {replayPreview ? (
                <section
                    aria-label="Proses ulang pesan"
                    className="mb-6 rounded-card border border-outline bg-surface p-4 md:p-6"
                    data-testid="review-replay-preview"
                >
                    <h2 className="text-section-title text-text">Proses ulang pesan</h2>
                    <p className="mb-4 mt-1 text-sm text-text-muted">
                        Periksa perubahan sebelum berlaku. Data baru belum disimpan sampai Anda konfirmasi.
                    </p>
                    <ReplayComparison preview={replayPreview} />
                </section>
            ) : null}

            <motion.div
                key={activeTab}
                initial={{ opacity: 0, y: 6 }}
                animate={{ opacity: 1, y: 0 }}
                transition={{ duration: 0.2, ease: [0.22, 1, 0.36, 1] }}
            >
                {rows.length === 0 ? (
                    <EmptyState title={empty.title} description={empty.description} />
                ) : (
                    <div className="flex flex-col gap-4">{rows.map(renderRow)}</div>
                )}
            </motion.div>

            <EntryEditDialog
                open={editTarget !== null}
                type={editTarget?.type ?? 'schedule'}
                schedule={
                    editTarget?.type === 'schedule'
                        ? (editTarget.row.edit as ScheduleEditData | undefined)
                        : null
                }
                expense={
                    editTarget?.type === 'expense'
                        ? (editTarget.row.edit as ExpenseEditData | undefined)
                        : null
                }
                clients={clients ?? []}
                categories={categories ?? []}
                schedules={schedules ?? []}
                windows={windows ?? []}
                onClose={() => setEditTarget(null)}
                onError={(message) => setActionError(message)}
            />

            <ConfirmDialog
                open={deleteTarget !== null}
                title={deleteTarget ? `Hapus ${deleteTarget.type === 'schedule' ? 'jadwal' : 'pengeluaran'} ${deleteTarget.code ?? ''}` : 'Hapus entri'}
                description="Entri akan dihapus lunak dan tercatat di audit. Tindakan ini tidak dapat dibatalkan dari halaman ini."
                confirmLabel="Hapus"
                cancelLabel="Batal"
                variant="danger"
                processing={deleteTarget !== null && processingKey === deleteTarget.key}
                onCancel={() => setDeleteTarget(null)}
                onConfirm={() => {
                    if (deleteTarget) {
                        deleteRow(deleteTarget);
                    }
                }}
            />

            <Toast
                message={toast?.message ?? null}
                tone={toast?.tone ?? 'success'}
                onClose={() => setToast(null)}
            />
        </AppLayout>
    );
}
