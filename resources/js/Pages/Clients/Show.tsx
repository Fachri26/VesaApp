import { useState } from 'react';
import { Link, router, useForm, usePage } from '@inertiajs/react';
import AppLayout from '../../Layouts/AppLayout';
import PageHeader from '../../Components/PageHeader';
import Button from '../../Components/Button';
import FormField from '../../Components/FormField';
import TextInput from '../../Components/TextInput';
import Textarea from '../../Components/Textarea';
import Select from '../../Components/Select';
import Table from '../../Components/Table';
import StatusBadge from '../../Components/StatusBadge';
import EntryCode from '../../Components/EntryCode';
import EmptyState from '../../Components/EmptyState';
import ConfirmDialog from '../../Components/ConfirmDialog';
import Toast from '../../Components/Toast';
import { formatJamWib, formatRupiah, formatTanggalTabel } from '../../lib/format';
import type { PageProps } from '../../types/inertia';

interface ClientDetail {
    id: number;
    type: string;
    name: string;
    address: string | null;
    notes: string | null;
    default_due_days: number | null;
    archived_at: string | null;
    merged_into: { id: number; name: string } | null;
}

interface ContactItem {
    id: number;
    name: string;
    phone: string | null;
    notes: string | null;
    aliases: { id: number; alias: string }[];
    clients?: { id: number; name: string }[];
}

interface ScheduleRow {
    id: number;
    code: string;
    job_type_label: string;
    status_label: string;
    starts_at: string | null;
    location: string | null;
    problem: string | null;
    deleted_at: string | null;
}

interface DocumentRow {
    id: number;
    type: string;
    number: string | null;
    display_number: string;
    status: string;
    client_id: number;
    client_name: string | null;
    subject: string | null;
    issued_on: string | null;
    due_on: string | null;
    total: number;
    locked: boolean;
}

interface ReceivableRow {
    document_id: number;
    number: string | null;
    client_name: string | null;
    subject: string | null;
    issued_on: string | null;
    due_on: string | null;
    total: string;
    paid: string;
    remaining: string;
    credit: string;
    age_days: number;
    bucket: string;
    days_overdue: number;
    status: string;
}

const TYPE_LABELS: Record<string, string> = {
    invoice: 'Invoice',
    quote: 'Penawaran',
    receipt: 'Kwitansi',
};

interface Props extends PageProps {
    client: ClientDetail;
    contacts: ContactItem[];
    availableContacts: ContactItem[];
    schedules: ScheduleRow[];
    documents: DocumentRow[];
    receivables: ReceivableRow[];
    canDelete: boolean;
}

type Tab = 'kontak' | 'pekerjaan' | 'dokumen' | 'piutang';

const TABS: { key: Tab; label: string }[] = [
    { key: 'kontak', label: 'Kontak' },
    { key: 'pekerjaan', label: 'Pekerjaan' },
    { key: 'dokumen', label: 'Dokumen' },
    { key: 'piutang', label: 'Piutang' },
];

export default function ClientShow() {
    const { auth, nav, client, contacts, availableContacts, schedules, documents, receivables, canDelete } =
        usePage<Props>().props;
    const [tab, setTab] = useState<Tab>('kontak');
    const [confirm, setConfirm] = useState<'archive' | 'delete' | null>(null);
    const [toast, setToast] = useState<string | null>(null);
    const [selectedContact, setSelectedContact] = useState('');

    const contactForm = useForm({ name: '', phone: '', notes: '', client_id: client.id });
    const archiveForm = useForm({});

    const submitContact = (event: React.FormEvent) => {
        event.preventDefault();
        contactForm.post('/kontak', {
            preserveScroll: true,
            onSuccess: () => {
                contactForm.reset();
                setToast('Kontak berhasil ditambahkan.');
            },
        });
    };

    const attachExisting = () => {
        if (selectedContact === '') {
            return;
        }
        router.post(
            `/klien/${client.id}/kontak/${selectedContact}`,
            {},
            {
                preserveScroll: true,
                onSuccess: () => {
                    setSelectedContact('');
                    setToast('Kontak ditautkan ke klien.');
                },
            },
        );
    };

    const detach = (contact: ContactItem) => {
        router.delete(`/klien/${client.id}/kontak/${contact.id}`, {
            preserveScroll: true,
            onSuccess: () => setToast('Kontak dilepas dari klien.'),
        });
    };

    return (
        <AppLayout reviewCount={nav.reviewCount} currentPath="/klien" user={auth.user}>
            <PageHeader
                title={client.name}
                description={`${client.type === 'instansi' ? 'Instansi' : 'Perorangan'}${
                    client.address ? ` · ${client.address}` : ''
                }`}
                actions={
                    <>
                        <Link
                            href={`/klien/${client.id}/ubah`}
                            className="inline-flex min-h-[44px] items-center justify-center rounded-control border border-outline-input bg-surface px-4 text-label text-text hover:bg-surface-muted"
                        >
                            Ubah
                        </Link>
                        {client.archived_at === null && client.merged_into === null ? (
                            <Link
                                href={`/klien/${client.id}/gabung`}
                                className="inline-flex min-h-[44px] items-center justify-center rounded-control border border-outline-input bg-surface px-4 text-label text-text hover:bg-surface-muted"
                            >
                                Gabung klien
                            </Link>
                        ) : null}
                        {client.archived_at === null ? (
                            <Button variant="secondary" onClick={() => setConfirm('archive')}>
                                Arsipkan
                            </Button>
                        ) : null}
                        {canDelete ? (
                            <Button variant="danger" onClick={() => setConfirm('delete')}>
                                Hapus
                            </Button>
                        ) : null}
                    </>
                }
            />

            {client.archived_at ? (
                <p className="mb-4 rounded-card border border-outline bg-surface-muted px-4 py-3 text-sm text-text">
                    Klien ini sudah diarsipkan. Riwayat tetap dapat dilihat, tetapi klien tidak dapat dipilih pada
                    jadwal atau dokumen baru.
                </p>
            ) : null}

            {client.merged_into ? (
                <p className="mb-4 rounded-card border border-outline bg-surface-muted px-4 py-3 text-sm text-text">
                    Klien ini digabung ke{' '}
                    <Link href={`/klien/${client.merged_into.id}`} className="text-primary underline">
                        {client.merged_into.name}
                    </Link>
                    .
                </p>
            ) : null}

            <div role="tablist" aria-label="Detail klien" className="mb-4 flex flex-wrap gap-2 border-b border-outline">
                {TABS.map((item) => (
                    <button
                        key={item.key}
                        type="button"
                        role="tab"
                        id={`tab-${item.key}`}
                        aria-selected={tab === item.key}
                        aria-controls={`panel-${item.key}`}
                        onClick={() => setTab(item.key)}
                        className={`min-h-[44px] border-b-2 px-3 text-label transition-colors duration-150 ${
                            tab === item.key
                                ? 'border-primary font-semibold text-primary'
                                : 'border-transparent text-text hover:bg-surface-muted'
                        }`}
                    >
                        {item.label}
                    </button>
                ))}
            </div>

            {tab === 'kontak' ? (
                <section id="panel-kontak" role="tabpanel" aria-labelledby="tab-kontak" className="flex flex-col gap-6">
                    {contacts.length === 0 ? (
                        <EmptyState title="Belum ada kontak" description="Tambahkan kontak untuk klien ini." />
                    ) : (
                        <ul className="flex flex-col gap-3">
                            {contacts.map((contact) => (
                                <li key={contact.id} className="rounded-card border border-outline bg-surface p-4">
                                    <div className="flex flex-col gap-2 sm:flex-row sm:items-start sm:justify-between">
                                        <div className="min-w-0">
                                            <p className="break-words font-semibold text-text">{contact.name}</p>
                                            <p className="text-sm text-text-muted">{contact.phone ?? '-'}</p>
                                            {contact.notes ? (
                                                <p className="mt-1 text-sm text-text-muted">{contact.notes}</p>
                                            ) : null}
                                            {contact.aliases.length > 0 ? (
                                                <div className="mt-2 flex flex-wrap gap-1.5">
                                                    {contact.aliases.map((alias) => (
                                                        <span
                                                            key={alias.id}
                                                            className="rounded-pill bg-accent-soft px-2.5 py-0.5 text-xs text-accent-strong"
                                                        >
                                                            {alias.alias}
                                                        </span>
                                                    ))}
                                                </div>
                                            ) : null}
                                            {contact.clients && contact.clients.length > 0 ? (
                                                <p className="mt-2 text-xs text-text-muted">
                                                    Terhubung ke:{' '}
                                                    {contact.clients.map((linked, index) => (
                                                        <span key={linked.id}>
                                                            {index > 0 ? ', ' : ''}
                                                            <Link
                                                                href={`/klien/${linked.id}`}
                                                                className="text-primary underline"
                                                            >
                                                                {linked.name}
                                                            </Link>
                                                        </span>
                                                    ))}
                                                </p>
                                            ) : null}
                                        </div>
                                        <div className="flex shrink-0 flex-wrap gap-2">
                                            <Link
                                                href={`/kontak/${contact.id}/ubah`}
                                                className="inline-flex min-h-[44px] items-center justify-center rounded-control border border-outline-input bg-surface px-4 text-label text-text hover:bg-surface-muted"
                                            >
                                                Ubah kontak
                                            </Link>
                                            <Button variant="secondary" onClick={() => detach(contact)}>
                                                Lepas
                                            </Button>
                                        </div>
                                    </div>
                                </li>
                            ))}
                        </ul>
                    )}

                    <div className="grid gap-4 md:grid-cols-2">
                        <form
                            onSubmit={submitContact}
                            className="rounded-card border border-outline bg-surface p-4"
                            aria-label="Tambah kontak baru"
                        >
                            <h2 className="mb-3 text-section-title text-text">Tambah kontak baru</h2>
                            <div className="flex flex-col gap-3">
                                <FormField label="Nama kontak" htmlFor="contact-name" required error={contactForm.errors.name}>
                                    <TextInput
                                        id="contact-name"
                                        value={contactForm.data.name}
                                        onChange={(event) => contactForm.setData('name', event.target.value)}
                                        invalid={Boolean(contactForm.errors.name)}
                                    />
                                </FormField>
                                <FormField label="Nomor telepon" htmlFor="contact-phone" error={contactForm.errors.phone}>
                                    <TextInput
                                        id="contact-phone"
                                        value={contactForm.data.phone}
                                        onChange={(event) => contactForm.setData('phone', event.target.value)}
                                        invalid={Boolean(contactForm.errors.phone)}
                                    />
                                </FormField>
                                <FormField label="Catatan" htmlFor="contact-notes" error={contactForm.errors.notes}>
                                    <Textarea
                                        id="contact-notes"
                                        value={contactForm.data.notes}
                                        onChange={(event) => contactForm.setData('notes', event.target.value)}
                                        invalid={Boolean(contactForm.errors.notes)}
                                    />
                                </FormField>
                            </div>
                            <div className="mt-4">
                                <Button type="submit" loading={contactForm.processing}>
                                    Simpan kontak
                                </Button>
                            </div>
                        </form>

                        <div className="rounded-card border border-outline bg-surface p-4">
                            <h2 className="mb-3 text-section-title text-text">Tautkan kontak yang sudah ada</h2>
                            {availableContacts.length === 0 ? (
                                <p className="text-sm text-text-muted">Semua kontak sudah tertaut ke klien ini.</p>
                            ) : (
                                <div className="flex flex-col gap-3">
                                    <FormField label="Pilih kontak" htmlFor="existing-contact">
                                        <Select
                                            id="existing-contact"
                                            value={selectedContact}
                                            onChange={(event) => setSelectedContact(event.target.value)}
                                        >
                                            <option value="">Pilih kontak</option>
                                            {availableContacts.map((contact) => (
                                                <option key={contact.id} value={contact.id}>
                                                    {contact.name}
                                                    {contact.phone ? ` · ${contact.phone}` : ''}
                                                </option>
                                            ))}
                                        </Select>
                                    </FormField>
                                    <div>
                                        <Button
                                            variant="secondary"
                                            onClick={attachExisting}
                                            disabled={selectedContact === ''}
                                        >
                                            Tautkan kontak
                                        </Button>
                                    </div>
                                </div>
                            )}
                        </div>
                    </div>
                </section>
            ) : null}

            {tab === 'pekerjaan' ? (
                <section id="panel-pekerjaan" role="tabpanel" aria-labelledby="tab-pekerjaan">
                    {schedules.length === 0 ? (
                        <EmptyState title="Belum ada pekerjaan" description="Jadwal klien akan tampil di sini." />
                    ) : (
                        <Table
                            caption="Riwayat pekerjaan klien"
                            columns={[
                                {
                                    key: 'code',
                                    header: 'Kode',
                                    render: (row) => <EntryCode code={row.code} />,
                                },
                                { key: 'job_type_label', header: 'Jenis pekerjaan' },
                                {
                                    key: 'status_label',
                                    header: 'Status',
                                    render: (row) => (
                                        <span className="inline-flex items-center gap-1.5">
                                            <StatusBadge status={row.status_label} />
                                            {row.deleted_at ? (
                                                <span className="text-xs text-text-muted">(dihapus)</span>
                                            ) : null}
                                        </span>
                                    ),
                                },
                                {
                                    key: 'starts_at',
                                    header: 'Jadwal',
                                    render: (row) =>
                                        row.starts_at
                                            ? `${formatTanggalTabel(row.starts_at)} ${formatJamWib(row.starts_at)}`
                                            : '-',
                                },
                                { key: 'location', header: 'Lokasi', render: (row) => row.location ?? '-' },
                            ]}
                            rows={schedules}
                            rowKey={(row) => row.id}
                        />
                    )}
                </section>
            ) : null}

            {tab === 'dokumen' ? (
                <section id="panel-dokumen" role="tabpanel" aria-labelledby="tab-dokumen">
                    {documents.length === 0 ? (
                        <EmptyState title="Belum ada dokumen" description="Penawaran, invoice, dan kwitansi klien akan tampil di sini." />
                    ) : (
                        <Table
                            caption="Riwayat dokumen klien"
                            columns={[
                                {
                                    key: 'display_number',
                                    header: 'Nomor',
                                    render: (row) => <EntryCode code={row.display_number} />,
                                },
                                {
                                    key: 'type',
                                    header: 'Jenis',
                                    render: (row) => TYPE_LABELS[row.type] ?? row.type,
                                },
                                {
                                    key: 'status',
                                    header: 'Status',
                                    render: (row) => <StatusBadge status={row.status} />,
                                },
                                {
                                    key: 'issued_on',
                                    header: 'Tanggal',
                                    render: (row) => (row.issued_on ? formatTanggalTabel(row.issued_on) : '-'),
                                },
                                {
                                    key: 'client_name',
                                    header: 'Klien',
                                    render: (row) =>
                                        row.client_id === client.id ? (
                                            row.client_name ?? '-'
                                        ) : (
                                            <span>
                                                {row.client_name ?? '-'}{' '}
                                                <span className="text-xs text-text-muted">(riwayat gabungan)</span>
                                            </span>
                                        ),
                                },
                                {
                                    key: 'total',
                                    header: 'Total',
                                    align: 'right',
                                    render: (row) => formatRupiah(row.total),
                                },
                            ]}
                            rows={documents}
                            rowKey={(row) => row.id}
                        />
                    )}
                </section>
            ) : null}

            {tab === 'piutang' ? (
                <section id="panel-piutang" role="tabpanel" aria-labelledby="tab-piutang">
                    {receivables.length === 0 ? (
                        <EmptyState title="Belum ada piutang" description="Invoice yang belum lunas akan tampil di sini." />
                    ) : (
                        <Table
                            caption="Piutang klien"
                            columns={[
                                {
                                    key: 'number',
                                    header: 'Nomor',
                                    render: (row) => <EntryCode code={row.number ?? '-'} />,
                                },
                                {
                                    key: 'subject',
                                    header: 'Perihal',
                                    render: (row) => row.subject ?? '-',
                                },
                                {
                                    key: 'issued_on',
                                    header: 'Tanggal invoice',
                                    render: (row) => (row.issued_on ? formatTanggalTabel(row.issued_on) : '-'),
                                },
                                {
                                    key: 'due_on',
                                    header: 'Jatuh tempo',
                                    render: (row) => (row.due_on ? formatTanggalTabel(row.due_on) : '-'),
                                },
                                {
                                    key: 'age_days',
                                    header: 'Umur',
                                    render: (row) => (row.age_days < 0 ? 'Tanggal di masa depan' : `${row.age_days} hari`),
                                },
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
                                {
                                    key: 'paid',
                                    header: 'Dibayar',
                                    align: 'right',
                                    render: (row) => formatRupiah(row.paid),
                                },
                                {
                                    key: 'remaining',
                                    header: 'Sisa',
                                    align: 'right',
                                    render: (row) => formatRupiah(row.remaining),
                                },
                            ]}
                            rows={receivables}
                            rowKey={(row) => row.document_id}
                            onRowClick={(row) => router.visit(`/dokumen/${row.document_id}`)}
                        />
                    )}
                </section>
            ) : null}

            <ConfirmDialog
                open={confirm === 'archive'}
                title={`Arsipkan ${client.name}?`}
                description="Klien diarsipkan dan tidak muncul di pencarian default atau pilihan form baru. Riwayat tetap dapat dibuka."
                confirmLabel="Arsipkan"
                processing={archiveForm.processing}
                onCancel={() => setConfirm(null)}
                onConfirm={() => {
                    archiveForm.post(`/klien/${client.id}/arsipkan`, {
                        preserveScroll: true,
                        onSuccess: () => {
                            setConfirm(null);
                            setToast('Klien diarsipkan.');
                        },
                    });
                }}
            />

            <ConfirmDialog
                open={confirm === 'delete'}
                title={`Hapus ${client.name}?`}
                description="Klien tanpa riwayat akan dihapus permanen. Tindakan ini tidak dapat dibatalkan."
                confirmLabel="Hapus klien"
                variant="danger"
                onCancel={() => setConfirm(null)}
                onConfirm={() => {
                    router.delete(`/klien/${client.id}`, {
                        onSuccess: () => setConfirm(null),
                    });
                }}
            />

            <Toast message={toast} onClose={() => setToast(null)} />
        </AppLayout>
    );
}
