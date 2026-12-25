import { useState } from 'react';
import { Link, router, usePage } from '@inertiajs/react';
import AppLayout from '../../Layouts/AppLayout';
import PageHeader from '../../Components/PageHeader';
import Button from '../../Components/Button';
import FormField from '../../Components/FormField';
import Select from '../../Components/Select';
import Table from '../../Components/Table';
import StatusBadge from '../../Components/StatusBadge';
import EntryCode from '../../Components/EntryCode';
import ConfirmDialog from '../../Components/ConfirmDialog';
import Toast from '../../Components/Toast';
import { formatRupiah, formatTanggalTabel } from '../../lib/format';
import type { PageProps } from '../../types/inertia';

interface ClientOption {
    id: number;
    name: string;
    type: string;
    address: string | null;
    contact_count?: number;
}

interface PrimaryInfo {
    id: number;
    name: string;
    type: string;
    address: string | null;
}

interface PreviewSchedule {
    id: number;
    code: string;
    status: string;
    starts_at: string | null;
    deleted_at: string | null;
}

interface PreviewExpense {
    id: number;
    code: string;
    amount: number;
    spent_on: string | null;
    item_name: string | null;
}

interface PreviewDocument {
    id: number;
    type: string;
    subject: string | null;
    issued_on: string | null;
    total: number;
    version: number;
}

interface PreviewHeldExpense {
    id: number;
    code: string;
    amount: number;
    document_item_id: number;
    document_id: number | null;
    document_status: string | null;
}

interface PreviewHeldDocument {
    id: number;
    type: string;
    number: string | null;
    status: string;
    subject: string | null;
    issued_on: string | null;
    total: number;
}

interface PreviewConflict {
    id: number;
    kind: string;
    entry_type: string;
    entry_id: number;
}

interface MergePreview {
    primary: { id: number; name: string };
    duplicate: { id: number; name: string };
    schedules: PreviewSchedule[];
    expenses: PreviewExpense[];
    documents: PreviewDocument[];
    contacts: { id: number; name: string }[];
    aliases: { id: number; alias: string; contact_id: number }[];
    open_conflicts: PreviewConflict[];
    held_expenses: PreviewHeldExpense[];
    held_documents: PreviewHeldDocument[];
    counts: {
        schedules: number;
        expenses: number;
        documents: number;
        contacts: number;
        held_expenses: number;
        held_documents: number;
    };
    rejected_by_k5: boolean;
}

interface Props extends PageProps {
    primary: PrimaryInfo;
    candidates: ClientOption[];
    duplicate: ClientOption | null;
    preview: MergePreview | null;
    mergeError: string | null;
}

const TYPE_LABELS: Record<string, string> = {
    invoice: 'Invoice',
    quote: 'Penawaran',
    receipt: 'Kwitansi',
};

const SCHEDULE_STATUS_LABELS: Record<string, string> = {
    terjadwal: 'Terjadwal',
    tentatif: 'Tentatif',
    menunggu_konfirmasi: 'Menunggu konfirmasi',
    selesai: 'Selesai',
    dibatalkan: 'Dibatalkan',
    belum_sepakat: 'Belum sepakat',
};

export default function ClientMerge() {
    const { auth, nav, primary, candidates, duplicate, preview, mergeError } = usePage<Props>().props;
    const [selected, setSelected] = useState(duplicate ? String(duplicate.id) : '');
    const [confirmOpen, setConfirmOpen] = useState(false);
    const [processing, setProcessing] = useState(false);
    const [toast, setToast] = useState<string | null>(null);
    const [error, setError] = useState<string | null>(mergeError);

    const viewPreview = () => {
        if (selected === '') {
            return;
        }

        router.get(
            `/klien/${primary.id}/gabung`,
            { duplikat: selected },
            { preserveScroll: true, replace: true },
        );
    };

    const merge = () => {
        if (!duplicate) {
            return;
        }

        setProcessing(true);
        setError(null);
        router.post(
            `/klien/${primary.id}/gabung`,
            { duplicate_id: duplicate.id },
            {
                preserveScroll: true,
                onSuccess: () => {
                    setConfirmOpen(false);
                    setProcessing(false);
                },
                onError: (errors) => {
                    setConfirmOpen(false);
                    setProcessing(false);
                    setError(errors.merge ?? errors.duplicate_id ?? 'Penggabungan gagal.');
                },
                onFinish: () => setProcessing(false),
            },
        );
    };

    const markSuspect = () => {
        if (!duplicate) {
            return;
        }

        setError(null);
        router.post(
            `/klien/${primary.id}/gabung/tandai`,
            { duplicate_id: duplicate.id },
            {
                preserveScroll: true,
                onSuccess: () => setToast('Pasangan klien ditandai untuk ditinjau (kasus K5).'),
                onError: (errors) => setError(errors.merge ?? errors.duplicate_id ?? 'Gagal menandai pasangan klien.'),
            },
        );
    };

    const counts = preview?.counts;

    return (
        <AppLayout reviewCount={nav.reviewCount} currentPath="/klien" user={auth.user}>
            <PageHeader
                title="Gabung klien duplikat"
                description="Pindahkan jadwal, pengeluaran bebas, dan dokumen Draft dari klien duplikat ke klien utama. Dokumen terkunci dan pengeluaran yang tertaut ke dokumen terkunci tetap tersimpan pada klien duplikat dan dibaca lewat riwayat gabungan."
                actions={
                    <Link
                        href={`/klien/${primary.id}`}
                        className="inline-flex min-h-[44px] items-center justify-center rounded-control border border-outline-input bg-surface px-4 text-label text-text hover:bg-surface-muted"
                    >
                        Kembali ke klien
                    </Link>
                }
            />

            <section className="mb-6 rounded-card border border-outline bg-surface p-4" aria-label="Klien utama">
                <p className="text-xs uppercase tracking-wide text-text-muted">Klien utama</p>
                <p className="mt-1 font-semibold text-text">{primary.name}</p>
                <p className="text-sm text-text-muted">
                    {primary.type === 'instansi' ? 'Instansi' : 'Perorangan'}
                    {primary.address ? ` · ${primary.address}` : ''}
                </p>
            </section>

            <form
                className="mb-6 flex flex-col gap-3 rounded-card border border-outline bg-surface p-4 sm:flex-row sm:items-end"
                onSubmit={(event) => {
                    event.preventDefault();
                    viewPreview();
                }}
            >
                <div className="flex-1">
                    <FormField label="Pilih klien duplikat" htmlFor="duplicate-id" required>
                        <Select
                            id="duplicate-id"
                            value={selected}
                            onChange={(event) => setSelected(event.target.value)}
                        >
                            <option value="">Pilih klien</option>
                            {candidates.map((candidate) => (
                                <option key={candidate.id} value={candidate.id}>
                                    {candidate.name}
                                    {candidate.type === 'instansi' ? ' (Instansi)' : ''}
                                    {candidate.address ? ` · ${candidate.address}` : ''}
                                </option>
                            ))}
                        </Select>
                    </FormField>
                </div>
                <Button type="submit" disabled={selected === ''}>
                    Lihat pratinjau
                </Button>
            </form>

            {error ? (
                <p role="alert" className="mb-4 rounded-card border border-danger-fg/30 bg-danger-bg px-4 py-3 text-sm text-danger-fg">
                    {error}
                </p>
            ) : null}

            {duplicate && preview && counts ? (
                <div className="flex flex-col gap-6">
                    <section className="rounded-card border border-outline bg-surface p-4" aria-label="Ringkasan pratinjau">
                        <h2 className="text-section-title text-text">
                            Pratinjau: {duplicate.name} → {primary.name}
                        </h2>
                        <dl className="mt-3 grid grid-cols-2 gap-3 text-sm sm:grid-cols-4">
                            <div>
                                <dt className="text-text-muted">Jadwal dipindah</dt>
                                <dd className="text-lg font-semibold tabular-nums text-text">{counts.schedules}</dd>
                            </div>
                            <div>
                                <dt className="text-text-muted">Pengeluaran dipindah</dt>
                                <dd className="text-lg font-semibold tabular-nums text-text">{counts.expenses}</dd>
                            </div>
                            <div>
                                <dt className="text-text-muted">Dokumen Draft dipindah</dt>
                                <dd className="text-lg font-semibold tabular-nums text-text">{counts.documents}</dd>
                            </div>
                            <div>
                                <dt className="text-text-muted">Kontak ditautkan</dt>
                                <dd className="text-lg font-semibold tabular-nums text-text">{counts.contacts}</dd>
                            </div>
                        </dl>

                        {preview.rejected_by_k5 ? (
                            <p role="alert" className="mt-4 rounded-card border border-danger-fg/30 bg-danger-bg px-4 py-3 text-sm text-danger-fg">
                                Kedua klien memiliki dokumen Terkirim dan pengaturan K5 memilih opsi C (tolak penggabungan).
                                Penggabungan akan ditolak; selesaikan secara manual.
                            </p>
                        ) : null}

                        <div className="mt-4 flex flex-wrap gap-2">
                            <Button onClick={() => setConfirmOpen(true)} disabled={preview.rejected_by_k5}>
                                Gabungkan klien
                            </Button>
                            <Button variant="secondary" onClick={markSuspect}>
                                Tandai ragu (K5)
                            </Button>
                        </div>
                    </section>

                    <section aria-label="Jadwal yang dipindahkan">
                        <h3 className="mb-2 text-section-title text-text">Jadwal dipindahkan</h3>
                        {preview.schedules.length === 0 ? (
                            <p className="text-sm text-text-muted">Tidak ada jadwal.</p>
                        ) : (
                            <Table
                                caption="Jadwal yang akan dipindahkan"
                                columns={[
                                    { key: 'code', header: 'Kode', render: (row) => <EntryCode code={row.code} /> },
                                    {
                                        key: 'status',
                                        header: 'Status',
                                        render: (row) => (
                                            <span className="inline-flex items-center gap-1.5">
                                                <StatusBadge status={SCHEDULE_STATUS_LABELS[row.status] ?? row.status} />
                                                {row.deleted_at ? (
                                                    <span className="text-xs text-text-muted">(dihapus)</span>
                                                ) : null}
                                            </span>
                                        ),
                                    },
                                    {
                                        key: 'starts_at',
                                        header: 'Jadwal',
                                        render: (row) => (row.starts_at ? formatTanggalTabel(row.starts_at) : '-'),
                                    },
                                ]}
                                rows={preview.schedules}
                                rowKey={(row) => row.id}
                            />
                        )}
                    </section>

                    <section aria-label="Pengeluaran yang dipindahkan">
                        <h3 className="mb-2 text-section-title text-text">Pengeluaran bebas dipindahkan</h3>
                        {preview.expenses.length === 0 ? (
                            <p className="text-sm text-text-muted">Tidak ada pengeluaran bebas.</p>
                        ) : (
                            <Table
                                caption="Pengeluaran yang akan dipindahkan"
                                columns={[
                                    { key: 'code', header: 'Kode', render: (row) => <EntryCode code={row.code} /> },
                                    { key: 'item_name', header: 'Nama barang', render: (row) => row.item_name ?? '-' },
                                    {
                                        key: 'spent_on',
                                        header: 'Tanggal',
                                        render: (row) => (row.spent_on ? formatTanggalTabel(row.spent_on) : '-'),
                                    },
                                    {
                                        key: 'amount',
                                        header: 'Nominal',
                                        align: 'right',
                                        render: (row) => formatRupiah(row.amount),
                                    },
                                ]}
                                rows={preview.expenses}
                                rowKey={(row) => row.id}
                            />
                        )}
                    </section>

                    <section aria-label="Dokumen Draft yang dipindahkan">
                        <h3 className="mb-2 text-section-title text-text">Dokumen Draft dipindahkan</h3>
                        {preview.documents.length === 0 ? (
                            <p className="text-sm text-text-muted">Tidak ada dokumen Draft.</p>
                        ) : (
                            <Table
                                caption="Dokumen Draft yang akan dipindahkan"
                                columns={[
                                    { key: 'type', header: 'Jenis', render: (row) => TYPE_LABELS[row.type] ?? row.type },
                                    { key: 'subject', header: 'Perihal', render: (row) => row.subject ?? '-' },
                                    {
                                        key: 'issued_on',
                                        header: 'Tanggal',
                                        render: (row) => (row.issued_on ? formatTanggalTabel(row.issued_on) : '-'),
                                    },
                                    {
                                        key: 'total',
                                        header: 'Total',
                                        align: 'right',
                                        render: (row) => formatRupiah(row.total),
                                    },
                                ]}
                                rows={preview.documents}
                                rowKey={(row) => row.id}
                            />
                        )}
                    </section>

                    <section aria-label="Kontak dan alias">
                        <h3 className="mb-2 text-section-title text-text">Kontak ditautkan</h3>
                        {preview.contacts.length === 0 ? (
                            <p className="text-sm text-text-muted">Tidak ada kontak baru untuk ditautkan.</p>
                        ) : (
                            <ul className="flex flex-wrap gap-2">
                                {preview.contacts.map((contact) => (
                                    <li
                                        key={contact.id}
                                        className="rounded-pill bg-accent-soft px-2.5 py-0.5 text-xs text-accent-strong"
                                    >
                                        {contact.name}
                                    </li>
                                ))}
                            </ul>
                        )}
                        {preview.aliases.length > 0 ? (
                            <p className="mt-2 text-sm text-text-muted">
                                {preview.aliases.length} alias kontak tetap melekat pada kontaknya dan tidak diubah.
                            </p>
                        ) : null}
                    </section>

                    {preview.open_conflicts.length > 0 ? (
                        <section aria-label="Kasus bentrok terbuka">
                            <h3 className="mb-2 text-section-title text-text">Kasus bentrok terbuka terkait</h3>
                            <ul className="flex flex-col gap-1 text-sm text-text">
                                {preview.open_conflicts.map((conflict) => (
                                    <li key={conflict.id}>
                                        {conflict.kind} · {conflict.entry_type} #{conflict.entry_id}
                                    </li>
                                ))}
                            </ul>
                        </section>
                    ) : null}

                    {preview.held_expenses.length > 0 ? (
                        <section aria-label="Pengeluaran ditahan">
                            <h3 className="mb-2 text-section-title text-text">
                                Pengeluaran ditahan (tertaut ke dokumen bukan Draft, K12)
                            </h3>
                            <p className="mb-2 text-sm text-text-muted">
                                Pengeluaran ini tidak dipindahkan. Catatan kliennya tetap pada klien duplikat dan dibaca
                                lewat riwayat gabungan.
                            </p>
                            <Table
                                caption="Pengeluaran yang ditahan"
                                columns={[
                                    { key: 'code', header: 'Kode', render: (row) => <EntryCode code={row.code} /> },
                                    {
                                        key: 'document_status',
                                        header: 'Status dokumen',
                                        render: (row) => row.document_status ?? '-',
                                    },
                                    {
                                        key: 'amount',
                                        header: 'Nominal',
                                        align: 'right',
                                        render: (row) => formatRupiah(row.amount),
                                    },
                                ]}
                                rows={preview.held_expenses}
                                rowKey={(row) => row.id}
                            />
                        </section>
                    ) : null}

                    {preview.held_documents.length > 0 ? (
                        <section aria-label="Dokumen terkunci ditahan">
                            <h3 className="mb-2 text-section-title text-text">
                                Dokumen bukan Draft ditahan (B-4)
                            </h3>
                            <p className="mb-2 text-sm text-text-muted">
                                Dokumen terkunci dan pembayarannya tidak diubah. Riwayatnya tampil di halaman klien utama
                                melalui rantai penggabungan.
                            </p>
                            <Table
                                caption="Dokumen yang ditahan"
                                columns={[
                                    {
                                        key: 'number',
                                        header: 'Nomor',
                                        render: (row) => <EntryCode code={row.number ?? 'Draft'} />,
                                    },
                                    { key: 'type', header: 'Jenis', render: (row) => TYPE_LABELS[row.type] ?? row.type },
                                    {
                                        key: 'status',
                                        header: 'Status',
                                        render: (row) => <StatusBadge status={row.status} />,
                                    },
                                    {
                                        key: 'total',
                                        header: 'Total',
                                        align: 'right',
                                        render: (row) => formatRupiah(row.total),
                                    },
                                ]}
                                rows={preview.held_documents}
                                rowKey={(row) => row.id}
                            />
                        </section>
                    ) : null}
                </div>
            ) : null}

            {duplicate && !preview && !mergeError ? (
                <p className="text-sm text-text-muted">Pilih klien duplikat lalu muat pratinjau.</p>
            ) : null}

            <ConfirmDialog
                open={confirmOpen}
                title={`Gabungkan ${duplicate?.name ?? ''} ke ${primary.name}?`}
                description={`Semua jadwal (${counts?.schedules ?? 0}), pengeluaran bebas (${counts?.expenses ?? 0}), dokumen Draft (${counts?.documents ?? 0}), dan kontak baru (${counts?.contacts ?? 0}) milik ${duplicate?.name ?? ''} dipindahkan ke ${primary.name}. ${duplicate?.name ?? ''} diarsipkan dan diarahkan ke ${primary.name}. Penggabungan tidak dapat dibatalkan otomatis.`}
                confirmLabel="Gabungkan klien"
                processing={processing}
                onCancel={() => setConfirmOpen(false)}
                onConfirm={merge}
            />

            <Toast message={toast} onClose={() => setToast(null)} />
        </AppLayout>
    );
}
