import { useState } from 'react';
import { Link, router, usePage } from '@inertiajs/react';
import AppLayout from '../../Layouts/AppLayout';
import PageHeader from '../../Components/PageHeader';
import Table from '../../Components/Table';
import Pagination from '../../Components/Pagination';
import Button from '../../Components/Button';
import TextInput from '../../Components/TextInput';
import Select from '../../Components/Select';
import EmptyState from '../../Components/EmptyState';
import StatusBadge from '../../Components/StatusBadge';
import EntryCode from '../../Components/EntryCode';
import { formatRupiah, formatTanggalTabel } from '../../lib/format';
import type { PageProps } from '../../types/inertia';

interface DocumentRow {
    id: number;
    type: string;
    number: string | null;
    display_number: string;
    status: string;
    client_id: number | null;
    client_name: string | null;
    subject: string | null;
    issued_on: string | null;
    due_on: string | null;
    total: number;
    version: number;
    locked: boolean;
    can_convert: boolean;
}

interface DocumentsPaginator {
    data: DocumentRow[];
    current_page: number;
    last_page: number;
    per_page: number;
    total: number;
}

interface FilterState {
    tab: string;
    search: string;
    status: string;
    from: string;
    to: string;
}

interface Props extends PageProps {
    filters: FilterState;
    documents: DocumentsPaginator;
    counts: { penawaran: number; invoice: number; kwitansi: number };
    statusOptions: string[];
    canCreate: boolean;
}

const TABS: { key: string; label: string; countKey: 'penawaran' | 'invoice' | 'kwitansi' }[] = [
    { key: 'penawaran', label: 'Penawaran', countKey: 'penawaran' },
    { key: 'invoice', label: 'Invoice', countKey: 'invoice' },
    { key: 'kwitansi', label: 'Kwitansi', countKey: 'kwitansi' },
];

function LockIcon() {
    return (
        <svg aria-hidden="true" viewBox="0 0 16 16" className="h-3.5 w-3.5 shrink-0 text-text-muted" fill="currentColor">
            <path d="M5 7V5a3 3 0 0 1 6 0v2h1a1 1 0 0 1 1 1v5a1 1 0 0 1-1 1H4a1 1 0 0 1-1-1V8a1 1 0 0 1 1-1h1Zm1.5 0h3V5a1.5 1.5 0 0 0-3 0v2Z" />
        </svg>
    );
}

export default function DocumentsIndex() {
    const { auth, nav, filters, documents, counts, statusOptions, canCreate } = usePage<Props>().props;
    const [search, setSearch] = useState(filters.search);

    const navigate = (next: Partial<FilterState> & { page?: number }) => {
        const merged = { ...filters, ...next };

        router.get(
            '/dokumen',
            {
                tab: merged.tab,
                search: merged.search,
                status: merged.status,
                from: merged.from,
                to: merged.to,
                page: next.page ?? 1,
            },
            { preserveState: true, preserveScroll: true, replace: true },
        );
    };

    const createHref =
        filters.tab === 'penawaran'
            ? '/dokumen/baru?type=penawaran'
            : filters.tab === 'kwitansi'
              ? '/dokumen/kwitansi/baru'
              : '/dokumen/baru?type=invoice';
    const createLabel =
        filters.tab === 'penawaran' ? 'Buat penawaran' : filters.tab === 'kwitansi' ? 'Buat kwitansi' : 'Buat invoice';

    return (
        <AppLayout reviewCount={nav.reviewCount} currentPath="/dokumen" user={auth.user}>
            <PageHeader
                title="Dokumen"
                description="Penawaran, invoice, dan kwitansi. Finalkan dokumen untuk memberi nomor dan mengunci isinya."
                actions={
                    canCreate ? (
                        <Link
                            href={createHref}
                            className="inline-flex min-h-[44px] items-center justify-center rounded-control bg-primary px-4 text-label text-on-primary transition-colors duration-150 hover:bg-primary-hover"
                        >
                            {createLabel}
                        </Link>
                    ) : null
                }
            />

            <div role="tablist" aria-label="Filter tab dokumen" className="mb-4 flex flex-wrap gap-4 border-b border-outline">
                {TABS.map((tab) => {
                    const selected = filters.tab === tab.key;

                    return (
                        <button
                            key={tab.key}
                            type="button"
                            role="tab"
                            aria-selected={selected}
                            onClick={() => navigate({ tab: tab.key, status: 'semua' })}
                            className={`-mb-px inline-flex min-h-[44px] items-center gap-1.5 border-b-2 px-1 text-label transition-colors duration-150 ${
                                selected
                                    ? 'border-primary font-semibold text-primary'
                                    : 'border-transparent text-text-muted hover:text-text'
                            }`}
                        >
                            <span>{tab.label}</span>
                            <span className="text-xs tabular-nums">({counts[tab.countKey]})</span>
                        </button>
                    );
                })}
            </div>

            <div className="mb-4 flex flex-col gap-3">
                <form
                    className="flex flex-col gap-2 sm:flex-row"
                    onSubmit={(event) => {
                        event.preventDefault();
                        navigate({ search });
                    }}
                >
                    <label htmlFor="cari-dokumen" className="sr-only">
                        Cari dokumen
                    </label>
                    <TextInput
                        id="cari-dokumen"
                        value={search}
                        onChange={(event) => setSearch(event.target.value)}
                        placeholder="Cari kode, klien, atau perihal..."
                    />
                    <Button type="submit" variant="secondary">
                        Cari
                    </Button>
                </form>

                <div className="grid grid-cols-1 gap-2 sm:grid-cols-2 lg:grid-cols-4">
                    <div>
                        <label htmlFor="filter-status-dokumen" className="mb-1 block text-xs text-text-muted">
                            Status
                        </label>
                        <Select
                            id="filter-status-dokumen"
                            value={filters.status}
                            onChange={(event) => navigate({ status: event.target.value })}
                        >
                            <option value="semua">Semua status</option>
                            {statusOptions.map((status) => (
                                <option key={status} value={status}>
                                    {status}
                                </option>
                            ))}
                        </Select>
                    </div>
                    <div>
                        <label htmlFor="filter-dari-dokumen" className="mb-1 block text-xs text-text-muted">
                            Tanggal dari
                        </label>
                        <TextInput
                            id="filter-dari-dokumen"
                            type="date"
                            value={filters.from}
                            onChange={(event) => navigate({ from: event.target.value })}
                        />
                    </div>
                    <div>
                        <label htmlFor="filter-sampai-dokumen" className="mb-1 block text-xs text-text-muted">
                            Tanggal sampai
                        </label>
                        <TextInput
                            id="filter-sampai-dokumen"
                            type="date"
                            value={filters.to}
                            onChange={(event) => navigate({ to: event.target.value })}
                        />
                    </div>
                </div>
            </div>

            {documents.data.length === 0 ? (
                <EmptyState
                    title="Belum ada dokumen"
                    description="Buat penawaran atau invoice baru untuk mulai mencatat dokumen usaha."
                    action={
                        canCreate ? (
                            <Link
                                href={createHref}
                                className="inline-flex min-h-[44px] items-center justify-center rounded-control bg-primary px-4 text-label text-on-primary hover:bg-primary-hover"
                            >
                                {createLabel}
                            </Link>
                        ) : undefined
                    }
                />
            ) : (
                <>
                    <Table
                        caption="Daftar dokumen"
                        columns={[
                            {
                                key: 'display_number',
                                header: 'Kode',
                                render: (row) => (
                                    <div className="flex items-center gap-1.5">
                                        {row.locked ? <LockIcon /> : null}
                                        {row.number !== null ? (
                                            <EntryCode code={row.number} />
                                        ) : (
                                            <span className="text-xs font-medium text-text-muted">{row.display_number}</span>
                                        )}
                                    </div>
                                ),
                            },
                            {
                                key: 'client_name',
                                header: 'Klien / perihal',
                                render: (row) => (
                                    <div className="flex flex-col gap-0.5">
                                        <span className="break-words font-medium">{row.client_name ?? '-'}</span>
                                        <span className="break-words text-xs text-text-muted">{row.subject ?? '-'}</span>
                                    </div>
                                ),
                            },
                            {
                                key: 'issued_on',
                                header: 'Tanggal',
                                render: (row) => formatTanggalTabel(row.issued_on),
                            },
                            {
                                key: 'due_on',
                                header: 'Jatuh tempo',
                                render: (row) => formatTanggalTabel(row.due_on),
                            },
                            {
                                key: 'status',
                                header: 'Status',
                                render: (row) => <StatusBadge status={row.status} />,
                            },
                            {
                                key: 'total',
                                header: 'Total',
                                money: true,
                                render: (row) => formatRupiah(row.total),
                            },
                        ]}
                        rows={documents.data}
                        rowKey={(row) => row.id}
                        onRowClick={(row) =>
                            router.visit(
                                row.type === 'receipt'
                                    ? `/dokumen/kwitansi/${row.id}/ubah`
                                    : `/dokumen/${row.id}/ubah`,
                            )
                        }
                    />

                    <Pagination
                        page={documents.current_page}
                        totalPages={documents.last_page}
                        onPageChange={(page) => navigate({ page })}
                    />
                </>
            )}
        </AppLayout>
    );
}
