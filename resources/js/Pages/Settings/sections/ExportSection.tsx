import { useState } from 'react';
import { router, useForm, usePage } from '@inertiajs/react';
import Button, { buttonClassName } from '../../../Components/Button';
import Table from '../../../Components/Table';
import ConfirmDialog from '../../../Components/ConfirmDialog';
import { formatJamWib, formatTanggalTabel } from '../../../lib/format';
import type { ExportRow } from '../types';

interface ExportSectionProps {
    exports: ExportRow[];
    encryptionConfigured: boolean;
}

function formatBytes(bytes: number): string {
    if (!Number.isFinite(bytes) || bytes < 0) {
        return '-';
    }

    if (bytes < 1024) {
        return `${bytes} B`;
    }

    const units = ['KB', 'MB', 'GB'];
    let value = bytes / 1024;
    let index = 0;

    while (value >= 1024 && index < units.length - 1) {
        value /= 1024;
        index++;
    }

    return `${value.toLocaleString('id-ID', { maximumFractionDigits: 1 })} ${units[index]}`;
}

export default function ExportSection({ exports, encryptionConfigured }: ExportSectionProps) {
    const [confirmCreate, setConfirmCreate] = useState(false);
    const [deleteTarget, setDeleteTarget] = useState<ExportRow | null>(null);
    const [deleting, setDeleting] = useState(false);

    const page = usePage() as unknown as { flash?: Record<string, unknown> };
    const flashStatus = typeof page.flash?.status === 'string' ? page.flash.status : null;

    const form = useForm({});

    const createExport = () => {
        form.post('/pengaturan/ekspor', {
            preserveScroll: true,
            onSuccess: () => setConfirmCreate(false),
            onFinish: () => setConfirmCreate(false),
        });
    };

    const confirmDelete = () => {
        if (deleteTarget === null) {
            return;
        }

        const id = deleteTarget.id;
        setDeleting(true);
        router.delete(`/pengaturan/ekspor/${encodeURIComponent(id)}`, {
            preserveScroll: true,
            onFinish: () => {
                setDeleting(false);
                setDeleteTarget(null);
            },
        });
    };

    const exportError = (form.errors as Record<string, string | undefined>).export;

    return (
        <section id="ekspor" className="scroll-mt-4 rounded-card border border-outline bg-surface p-4 md:p-6">
            <h2 className="text-section-title text-text">Ekspor data</h2>
            <p className="mt-1 text-sm text-text-muted">
                Buat arsip terenkripsi berisi dump database, CSV/JSON data, PDF final, dan aset profil usaha. Salinan
                di server disimpan maksimal 30 hari atau 3 ekspor terakhir.
            </p>

            <div className="mt-4 flex flex-wrap items-center gap-2 rounded-control border border-outline bg-surface-muted px-3 py-2">
                <span className="text-label font-medium text-text">Kunci enkripsi</span>
                <span
                    className={`inline-flex rounded-pill px-2.5 py-0.5 text-xs font-medium ${
                        encryptionConfigured ? 'bg-success-bg text-success-fg' : 'bg-warning-bg text-warning-fg'
                    }`}
                >
                    {encryptionConfigured ? 'Terkonfigurasi' : 'Belum diisi'}
                </span>
                <span className="text-xs text-text-muted">
                    {encryptionConfigured
                        ? 'Ekspor dienkripsi dengan kunci publik sebelum disimpan.'
                        : 'Kunci publik age/GPG belum dikonfigurasi di .env; ekspor akan ditolak sampai diisi.'}
                </span>
            </div>

            <div className="mt-4 flex flex-wrap items-center gap-3">
                <Button
                    type="button"
                    onClick={() => setConfirmCreate(true)}
                    loading={form.processing}
                    disabled={form.processing || !encryptionConfigured}
                >
                    Buat ekspor sekarang
                </Button>
                <span className="text-xs text-text-muted">
                    Ekspor juga dijadwalkan otomatis setiap tanggal 1 pukul 02.00 WIB.
                </span>
            </div>

            {flashStatus ? (
                <p
                    role="status"
                    className="mt-3 rounded-control border border-success-fg/30 bg-success-bg px-3 py-2 text-sm text-success-fg"
                >
                    {flashStatus}
                </p>
            ) : null}

            {exportError ? (
                <p
                    role="alert"
                    className="mt-3 rounded-control border border-danger-fg/30 bg-danger-bg px-3 py-2 text-sm text-danger-fg"
                >
                    {exportError}
                </p>
            ) : null}

            <div className="mt-4">
                <h3 className="mb-2 text-label font-semibold text-text">Arsip terbaru</h3>
                <Table
                    caption="Daftar arsip ekspor terbaru"
                    columns={[
                        {
                            key: 'id',
                            header: 'Nama berkas',
                            render: (row) => <span className="break-all font-mono text-xs">{row.id}</span>,
                        },
                        {
                            key: 'created_at',
                            header: 'Waktu dibuat',
                            render: (row) => `${formatTanggalTabel(row.created_at)} ${formatJamWib(row.created_at)}`,
                        },
                        {
                            key: 'size',
                            header: 'Ukuran',
                            align: 'right',
                            render: (row) => <span className="tabular-nums">{formatBytes(row.size)}</span>,
                        },
                        {
                            key: 'action',
                            header: 'Aksi',
                            render: (row) => (
                                <div className="flex flex-wrap gap-2">
                                    <a
                                        href={`/pengaturan/ekspor/${encodeURIComponent(row.id)}/unduh`}
                                        className={buttonClassName('secondary')}
                                    >
                                        Unduh
                                    </a>
                                    <Button variant="danger" onClick={() => setDeleteTarget(row)}>
                                        Hapus
                                    </Button>
                                </div>
                            ),
                        },
                    ]}
                    rows={exports}
                    rowKey={(row) => row.id}
                    empty="Belum ada arsip ekspor."
                />
            </div>

            <ConfirmDialog
                open={confirmCreate}
                title="Buat arsip ekspor seluruh data?"
                description="Arsip memuat data pribadi (klien, kontak, dokumen, dan PDF final). Arsip terenkripsi dengan kunci publik, tetapi tetap wajib diunduh ke komputer pribadi, disimpan aman, dan tidak boleh diunggah ke repositori atau kanal publik."
                confirmLabel="Buat ekspor"
                processing={form.processing}
                onConfirm={createExport}
                onCancel={() => setConfirmCreate(false)}
            />

            <ConfirmDialog
                open={deleteTarget !== null}
                title="Hapus arsip ekspor?"
                description={
                    deleteTarget
                        ? `Arsip ${deleteTarget.id} akan dihapus dari server. Data dokumen, PDF final, dan aset tidak ikut terhapus. Pastikan arsip sudah diunduh ke komputer pribadi.`
                        : ''
                }
                confirmLabel="Hapus arsip"
                variant="danger"
                processing={deleting}
                onConfirm={confirmDelete}
                onCancel={() => setDeleteTarget(null)}
            />
        </section>
    );
}
