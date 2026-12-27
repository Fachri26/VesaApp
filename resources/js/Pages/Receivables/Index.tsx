import { useState } from 'react';
import { router, usePage } from '@inertiajs/react';
import { motion } from 'motion/react';
import AppLayout from '../../Layouts/AppLayout';
import PageHeader from '../../Components/PageHeader';
import Table from '../../Components/Table';
import type { TableColumn } from '../../Components/Table';
import StatusBadge from '../../Components/StatusBadge';
import EntryCode from '../../Components/EntryCode';
import FilterChips from '../../Components/FilterChips';
import TextInput from '../../Components/TextInput';
import Select from '../../Components/Select';
import Pagination from '../../Components/Pagination';
import { EASE_OUT } from '../../Components/MotionProvider';
import { formatRupiah, formatTanggalTabel } from '../../lib/format';
import type { PageProps } from '../../types/inertia';

const SUMMARY_CONTAINER = {
    hidden: {},
    show: { transition: { staggerChildren: 0.05, delayChildren: 0.04 } },
};

const SUMMARY_ITEM = {
    hidden: { opacity: 0, y: 8 },
    show: { opacity: 1, y: 0, transition: { duration: 0.28, ease: EASE_OUT } },
};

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

interface BucketSummary {
    total: string;
    count: number;
}

interface ReceivableSummary {
    total: string;
    count: number;
    overdue_total: string;
    overdue_count: number;
    buckets: Record<string, BucketSummary>;
}

interface ClientOption {
    id: number;
    name: string;
}

interface Filters {
    bucket: string;
    status: string;
    client_id: number | null;
    search: string;
    page: number;
}

interface Props extends PageProps {
    filters: Filters;
    summary: ReceivableSummary;
    rows: {
        data: ReceivableRow[];
        current_page: number;
        last_page: number;
        per_page: number;
        total: number;
    };
    clients: ClientOption[];
    bucketLabels: Record<string, string>;
}

const STATUS_OPTIONS = [
    { value: 'semua', label: 'Semua status' },
    { value: 'Terkirim', label: 'Terkirim' },
    { value: 'Menunggu Cair', label: 'Menunggu Cair' },
    { value: 'Dibayar sebagian', label: 'Dibayar sebagian' },
];

const BUCKET_BADGE: Record<string, string> = {
    '0-7': 'bg-neutral-bg text-neutral-fg',
    '8-30': 'bg-info-bg text-info-fg',
    '>30': 'bg-warning-bg text-warning-fg',
};

export default function ReceivablesIndex() {
    const { auth, nav, filters, summary, rows, clients, bucketLabels } = usePage<Props>().props;
    const [search, setSearch] = useState(filters.search);

    const navigate = (overrides: Partial<Filters>) => {
        const next = { ...filters, ...overrides, page: overrides.page ?? 1 };
        const query: Record<string, string | number> = {};

        if (next.bucket !== 'semua') query.bucket = next.bucket;
        if (next.status !== 'semua') query.status = next.status;
        if (next.client_id !== null) query.client_id = next.client_id;
        if (next.search.trim() !== '') query.search = next.search.trim();
        if (next.page > 1) query.page = next.page;

        router.get('/piutang', query, { preserveState: true, preserveScroll: true, replace: true });
    };

    const columns: TableColumn<ReceivableRow>[] = [
        {
            key: 'number',
            header: 'Invoice',
            render: (row) => <EntryCode code={row.number ?? '-'} />,
        },
        {
            key: 'client_name',
            header: 'Klien',
            render: (row) => row.client_name ?? '-',
        },
        {
            key: 'subject',
            header: 'Perihal',
            render: (row) => row.subject ?? '-',
        },
        {
            key: 'issued_on',
            header: 'Tanggal invoice',
            render: (row) => formatTanggalTabel(row.issued_on),
        },
        {
            key: 'due_on',
            header: 'Jatuh tempo',
            render: (row) => (
                <span>
                    {formatTanggalTabel(row.due_on)}
                    {row.days_overdue > 0 ? (
                        <span className="block text-xs text-danger-fg">Lewat {row.days_overdue} hari</span>
                    ) : null}
                </span>
            ),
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
        {
            key: 'age_days',
            header: 'Umur',
            render: (row) => (
                <span className="flex flex-col gap-1">
                    <span>
                        {row.age_days < 0
                            ? 'Tanggal di masa depan'
                            : `${row.age_days} hari`}
                    </span>
                    <span
                        className={`inline-flex w-fit items-center whitespace-nowrap rounded-pill px-2.5 py-0.5 text-xs font-medium ${
                            BUCKET_BADGE[row.bucket] ?? 'bg-neutral-bg text-neutral-fg'
                        }`}
                    >
                        {bucketLabels[row.bucket] ?? row.bucket}
                    </span>
                </span>
            ),
        },
        {
            key: 'status',
            header: 'Status',
            render: (row) => <StatusBadge status={row.status} />,
        },
    ];

    const firstRow = rows.total === 0 ? 0 : (rows.current_page - 1) * rows.per_page + 1;
    const lastRow = Math.min(rows.current_page * rows.per_page, rows.total);

    return (
        <AppLayout reviewCount={nav.reviewCount} currentPath="/piutang" user={auth.user}>
            <PageHeader
                title="Piutang"
                description="Tagihan yang belum lunas, dikelompokkan menurut umur sejak tanggal invoice."
            />

            <motion.section
                aria-label="Ringkasan piutang"
                className="mb-6 grid gap-4 sm:grid-cols-2 xl:grid-cols-5"
                variants={SUMMARY_CONTAINER}
                initial="hidden"
                animate="show"
            >
                <motion.div
                    variants={SUMMARY_ITEM}
                    className="rounded-card border border-outline bg-accent-soft p-4"
                >
                    <p className="text-table font-medium text-accent-strong">Total piutang</p>
                    <p className="mt-1 break-words text-page-title tabular-nums text-text">
                        {formatRupiah(summary.total)}
                    </p>
                    <p className="mt-1 text-table text-text-muted">{summary.count} invoice belum lunas</p>
                </motion.div>
                <motion.div variants={SUMMARY_ITEM} className="rounded-card border border-outline bg-surface p-4">
                    <p className="text-table font-medium text-text-muted">Lewat jatuh tempo</p>
                    <p className="mt-1 break-words text-page-title tabular-nums text-danger-fg">
                        {formatRupiah(summary.overdue_total)}
                    </p>
                    <p className="mt-1 text-table text-text-muted">{summary.overdue_count} invoice lewat jatuh tempo</p>
                </motion.div>
                {['0-7', '8-30', '>30'].map((bucket) => {
                    const data = summary.buckets[bucket] ?? { total: '0', count: 0 };

                    return (
                        <motion.div
                            key={bucket}
                            variants={SUMMARY_ITEM}
                            className="rounded-card border border-outline bg-surface p-4"
                        >
                            <p className="text-table font-medium text-text-muted">
                                Umur {bucketLabels[bucket] ?? bucket}
                            </p>
                            <p className="mt-1 break-words text-page-title tabular-nums text-text">
                                {formatRupiah(data.total)}
                            </p>
                            <p className="mt-1 text-table text-text-muted">{data.count} invoice</p>
                        </motion.div>
                    );
                })}
            </motion.section>

            <section aria-label="Filter piutang" className="mb-6 flex flex-col gap-4 rounded-card bg-surface p-4">
                <div className="flex flex-col gap-2">
                    <p className="text-label font-medium text-text">Kelompok umur</p>
                    <FilterChips
                        label="Filter kelompok umur"
                        value={filters.bucket}
                        onChange={(value) => navigate({ bucket: value })}
                        options={[
                            { value: 'semua', label: 'Semua' },
                            ...['0-7', '8-30', '>30'].map((bucket) => ({
                                value: bucket,
                                label: bucketLabels[bucket] ?? bucket,
                                count: summary.buckets[bucket]?.count,
                            })),
                        ]}
                    />
                </div>

                <div className="flex flex-col gap-2">
                    <p className="text-label font-medium text-text">Status</p>
                    <FilterChips
                        label="Filter status"
                        value={filters.status}
                        onChange={(value) => navigate({ status: value })}
                        options={STATUS_OPTIONS.map((option) => ({ value: option.value, label: option.label }))}
                    />
                </div>

                <div className="flex flex-col gap-3 sm:flex-row sm:items-end">
                    <form
                        className="flex flex-1 flex-col gap-1"
                        onSubmit={(event) => {
                            event.preventDefault();
                            navigate({ search });
                        }}
                    >
                        <label htmlFor="piutang-search" className="text-label font-medium text-text">
                            Cari
                        </label>
                        <div className="flex gap-2">
                            <TextInput
                                id="piutang-search"
                                value={search}
                                onChange={(event) => setSearch(event.target.value)}
                                placeholder="Nomor, nama klien, atau perihal"
                            />
                            <button
                                type="submit"
                                className="inline-flex min-h-[44px] shrink-0 items-center justify-center rounded-pill border-[1.5px] border-primary bg-surface px-5 text-label font-semibold text-primary transition-colors duration-150 hover:bg-accent-soft"
                            >
                                Cari
                            </button>
                        </div>
                    </form>

                    <div className="flex flex-col gap-1 sm:w-64">
                        <label htmlFor="piutang-client" className="text-label font-medium text-text">
                            Klien
                        </label>
                        <Select
                            id="piutang-client"
                            value={filters.client_id === null ? '' : String(filters.client_id)}
                            onChange={(event) =>
                                navigate({
                                    client_id: event.target.value === '' ? null : Number(event.target.value),
                                })
                            }
                        >
                            <option value="">Semua klien</option>
                            {clients.map((client) => (
                                <option key={client.id} value={client.id}>
                                    {client.name}
                                </option>
                            ))}
                        </Select>
                    </div>
                </div>
            </section>

            <section aria-labelledby="receivables-table-title">
                <h2 id="receivables-table-title" className="sr-only">
                    Daftar piutang
                </h2>
                <Table
                    caption="Daftar piutang"
                    columns={columns}
                    rows={rows.data}
                    rowKey={(row) => row.document_id}
                    onRowClick={(row) => router.visit(`/dokumen/${row.document_id}`)}
                    empty={
                        <p className="text-table text-text-muted">
                            Tidak ada invoice belum lunas yang cocok dengan filter.
                        </p>
                    }
                />
                <p className="mt-3 text-table text-text-muted">
                    Menampilkan {firstRow}-{lastRow} dari {rows.total} invoice belum lunas
                </p>
                <Pagination
                    page={rows.current_page}
                    totalPages={rows.last_page}
                    onPageChange={(page) => navigate({ page })}
                />
            </section>

            <p className="mt-4 text-table text-text-muted">
                Umur dihitung dari tanggal invoice. Jatuh tempo hanya penanda lewat tempo.
            </p>
        </AppLayout>
    );
}
