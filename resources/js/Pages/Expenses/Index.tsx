import { useEffect, useState } from 'react';
import { Link, router, usePage } from '@inertiajs/react';
import AppLayout from '../../Layouts/AppLayout';
import PageHeader from '../../Components/PageHeader';
import Table from '../../Components/Table';
import type { TableColumn } from '../../Components/Table';
import Pagination from '../../Components/Pagination';
import Button from '../../Components/Button';
import TextInput from '../../Components/TextInput';
import Select from '../../Components/Select';
import EmptyState from '../../Components/EmptyState';
import { formatRupiah, formatTanggalTabel } from '../../lib/format';
import type { PageProps } from '../../types/inertia';

interface ExpenseRow {
    id: number;
    code: string;
    category_id: number;
    category_name: string;
    client_id: number | null;
    client_name: string | null;
    schedule_id: number | null;
    schedule_code: string | null;
    amount: number;
    spent_on: string | null;
    paid_on: string | null;
    item_name: string | null;
    supplier: string | null;
    notes: string | null;
    status: string;
    status_key: string;
    status_label: string;
    version: number;
    document_item_id: number | null;
    document_status: string | null;
    locked: boolean;
}

interface ExpensesPaginator {
    data: ExpenseRow[];
    current_page: number;
    last_page: number;
    per_page: number;
    total: number;
}

interface FilterState {
    tab: string;
    search: string;
    from: string;
    to: string;
    category_id: string;
    client_id: string;
    status: string;
}

interface SelectionState {
    ids: number[];
    total: string;
    count: number;
}

interface Props extends PageProps {
    filters: FilterState;
    expenses: ExpensesPaginator;
    total: string;
    selection: SelectionState;
    counts: { semua: number; belum_ditagihkan: number; utang: number };
    categories: { id: number; name: string; is_active: boolean }[];
    clients: { id: number; name: string }[];
    errors?: Record<string, string>;
}

const TABS: { key: string; label: string; countKey: 'semua' | 'belum_ditagihkan' | 'utang' }[] = [
    { key: 'semua', label: 'Semua', countKey: 'semua' },
    { key: 'belum_ditagihkan', label: 'Belum ditagihkan', countKey: 'belum_ditagihkan' },
    { key: 'utang', label: 'Utang pemasok', countKey: 'utang' },
];

const STATUS_BADGE_CLASSES: Record<string, string> = {
    utang: 'bg-warning-bg text-warning-fg',
    belum_ditagihkan: 'bg-warning-bg text-warning-fg',
    lunas: 'bg-success-bg text-success-fg',
};

export default function ExpensesIndex() {
    const { auth, nav, filters, expenses, total, selection, counts, categories, clients, errors } =
        usePage<Props>().props;
    const [search, setSearch] = useState(filters.search);
    const [selectedIds, setSelectedIds] = useState<number[]>(selection?.ids ?? []);
    const isBillableTab = filters.tab === 'belum_ditagihkan';
    const selectionError = errors?.expense_ids ?? errors?.items;

    useEffect(() => {
        const next = selection?.ids ?? [];

        setSelectedIds((current) =>
            next.length === current.length && next.every((id, index) => id === current[index]) ? current : next,
        );
    }, [selection?.ids]);

    const navigate = (next: Partial<FilterState> & { page?: number }) => {
        const merged = { ...filters, ...next };

        setSelectedIds([]);
        router.get(
            '/pengeluaran',
            {
                tab: merged.tab,
                search: merged.search,
                from: merged.from,
                to: merged.to,
                category_id: merged.category_id,
                client_id: merged.client_id,
                status: merged.status,
                page: next.page ?? 1,
            },
            { preserveState: true, preserveScroll: true, replace: true },
        );
    };

    const updateSelection = (nextIds: number[]) => {
        setSelectedIds(nextIds);
        router.get(
            '/pengeluaran',
            {
                tab: filters.tab,
                search: filters.search,
                from: filters.from,
                to: filters.to,
                category_id: filters.category_id,
                client_id: filters.client_id,
                status: filters.status,
                selected: nextIds,
                page: expenses.current_page,
            },
            { preserveState: true, preserveScroll: true, replace: true, only: ['selection'] },
        );
    };

    const toggleRow = (id: number) => {
        updateSelection(selectedIds.includes(id) ? selectedIds.filter((value) => value !== id) : [...selectedIds, id]);
    };

    const bill = (documentType: 'invoice' | 'quote') => {
        if (selectedIds.length === 0) {
            return;
        }

        router.post('/pengeluaran/tagihkan', {
            type: documentType,
            expense_ids: selectedIds,
        });
    };

    const columns: TableColumn<ExpenseRow>[] = [
        ...(isBillableTab
            ? [
                  {
                      key: 'select',
                      header: 'Pilih',
                      render: (row: ExpenseRow) => (
                          <input
                              type="checkbox"
                              aria-label={`Pilih ${row.item_name ?? row.code}`}
                              checked={selectedIds.includes(row.id)}
                              onClick={(event) => event.stopPropagation()}
                              onKeyDown={(event) => event.stopPropagation()}
                              onChange={() => toggleRow(row.id)}
                          />
                      ),
                  } satisfies TableColumn<ExpenseRow>,
              ]
            : []),
        {
            key: 'spent_on',
            header: 'Tanggal',
            render: (row) => formatTanggalTabel(row.spent_on),
        },
        {
            key: 'code',
            header: 'Kode',
            render: (row) => row.code,
        },
        {
            key: 'item',
            header: 'Nama barang / pemasok',
            render: (row) => (
                <div className="flex flex-col gap-0.5">
                    <span className="break-words font-medium">{row.item_name ?? '-'}</span>
                    <span className="text-xs text-text-muted">{row.supplier ?? '-'}</span>
                </div>
            ),
        },
        {
            key: 'category_name',
            header: 'Kategori',
            render: (row) => row.category_name,
        },
        {
            key: 'client_name',
            header: 'Klien',
            render: (row) => row.client_name ?? '-',
        },
        {
            key: 'status',
            header: 'Status',
            render: (row) => (
                <span
                    className={`inline-flex whitespace-nowrap rounded-pill px-2.5 py-0.5 text-xs font-medium ${
                        STATUS_BADGE_CLASSES[row.status_key] ?? 'bg-neutral-bg text-neutral-fg'
                    }`}
                >
                    {row.status_label}
                </span>
            ),
        },
        {
            key: 'amount',
            header: 'Nominal',
            money: true,
            render: (row) => formatRupiah(row.amount),
        },
    ];

    return (
        <AppLayout reviewCount={nav.reviewCount} currentPath="/pengeluaran" user={auth.user}>
            <PageHeader
                title="Pengeluaran"
                description="Catat biaya pembelian dan jasa, lalu tagihkan ke klien atau tandai sebagai utang pemasok."
                actions={
                    <>
                        <Link
                            href="/pengeluaran/kategori"
                            className="inline-flex min-h-[44px] items-center justify-center rounded-control border border-outline-input bg-surface px-4 text-label text-text hover:bg-surface-muted"
                        >
                            Kelola kategori
                        </Link>
                        <Link
                            href="/pengeluaran/baru"
                            className="inline-flex min-h-[44px] items-center justify-center rounded-control bg-primary px-4 text-label text-on-primary transition-colors duration-150 hover:bg-primary-hover"
                        >
                            Catat pengeluaran
                        </Link>
                    </>
                }
            />

            <div role="tablist" aria-label="Filter tab pengeluaran" className="mb-4 flex flex-wrap gap-4 border-b border-outline">
                {TABS.map((tab) => {
                    const selected = filters.tab === tab.key;

                    return (
                        <button
                            key={tab.key}
                            type="button"
                            role="tab"
                            aria-selected={selected}
                            onClick={() => navigate({ tab: tab.key })}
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
                    <label htmlFor="cari-pengeluaran" className="sr-only">
                        Cari pengeluaran
                    </label>
                    <TextInput
                        id="cari-pengeluaran"
                        value={search}
                        onChange={(event) => setSearch(event.target.value)}
                        placeholder="Cari nama barang atau pemasok..."
                    />
                    <Button type="submit" variant="secondary">
                        Cari
                    </Button>
                </form>

                <div className="grid grid-cols-1 gap-2 sm:grid-cols-2 lg:grid-cols-5">
                    <div>
                        <label htmlFor="filter-dari" className="mb-1 block text-xs text-text-muted">
                            Tanggal dari
                        </label>
                        <TextInput
                            id="filter-dari"
                            type="date"
                            value={filters.from}
                            onChange={(event) => navigate({ from: event.target.value })}
                        />
                    </div>
                    <div>
                        <label htmlFor="filter-sampai" className="mb-1 block text-xs text-text-muted">
                            Tanggal sampai
                        </label>
                        <TextInput
                            id="filter-sampai"
                            type="date"
                            value={filters.to}
                            onChange={(event) => navigate({ to: event.target.value })}
                        />
                    </div>
                    <div>
                        <label htmlFor="filter-kategori" className="mb-1 block text-xs text-text-muted">
                            Kategori
                        </label>
                        <Select
                            id="filter-kategori"
                            value={filters.category_id}
                            onChange={(event) => navigate({ category_id: event.target.value })}
                        >
                            <option value="">Semua kategori</option>
                            {categories.map((category) => (
                                <option key={category.id} value={String(category.id)}>
                                    {category.name}
                                    {category.is_active ? '' : ' (nonaktif)'}
                                </option>
                            ))}
                        </Select>
                    </div>
                    <div>
                        <label htmlFor="filter-klien" className="mb-1 block text-xs text-text-muted">
                            Klien
                        </label>
                        <Select
                            id="filter-klien"
                            value={filters.client_id}
                            onChange={(event) => navigate({ client_id: event.target.value })}
                        >
                            <option value="">Semua klien</option>
                            {clients.map((client) => (
                                <option key={client.id} value={String(client.id)}>
                                    {client.name}
                                </option>
                            ))}
                        </Select>
                    </div>
                    <div>
                        <label htmlFor="filter-status" className="mb-1 block text-xs text-text-muted">
                            Status bayar
                        </label>
                        <Select
                            id="filter-status"
                            value={filters.status}
                            onChange={(event) => navigate({ status: event.target.value })}
                        >
                            <option value="semua">Semua status</option>
                            <option value="sudah_dibayar">Sudah dibayar</option>
                            <option value="belum_dibayar">Belum dibayar</option>
                        </Select>
                    </div>
                </div>
            </div>

            <div className="mb-4 flex flex-col gap-1 rounded-card border border-outline bg-surface px-4 py-3 sm:flex-row sm:items-center sm:justify-between">
                <div>
                    <p className="text-xs text-text-muted">Total sesuai filter</p>
                    <p className="text-section-title tabular-nums text-text">{formatRupiah(total)}</p>
                </div>
                <p className="text-xs text-text-muted">
                    {expenses.total} entri · {counts.belum_ditagihkan} belum ditagihkan · {counts.utang} utang pemasok
                </p>
            </div>

            {isBillableTab ? (
                <div className="mb-4 flex flex-col gap-3 rounded-card border border-outline bg-surface px-4 py-3 sm:flex-row sm:items-center sm:justify-between">
                    <div>
                        <p className="text-xs text-text-muted">
                            {selectedIds.length} dipilih · total pilihan (harga beli internal, tidak diisikan ke harga jual)
                        </p>
                        <p className="text-section-title tabular-nums text-text">{formatRupiah(selection.total)}</p>
                        {selectionError ? (
                            <p role="alert" className="mt-1 text-sm text-danger-fg">
                                {selectionError}
                            </p>
                        ) : null}
                    </div>
                    <div className="flex flex-wrap gap-2">
                        <Button
                            type="button"
                            variant="secondary"
                            disabled={selectedIds.length === 0}
                            onClick={() => bill('quote')}
                        >
                            Buat penawaran
                        </Button>
                        <Button type="button" disabled={selectedIds.length === 0} onClick={() => bill('invoice')}>
                            Buat invoice
                        </Button>
                    </div>
                </div>
            ) : null}

            {expenses.data.length === 0 ? (
                <EmptyState
                    title="Belum ada pengeluaran"
                    description="Catat pengeluaran baru untuk mulai memantau biaya dan utang pemasok."
                    action={
                        <Link
                            href="/pengeluaran/baru"
                            className="inline-flex min-h-[44px] items-center justify-center rounded-control bg-primary px-4 text-label text-on-primary hover:bg-primary-hover"
                        >
                            Catat pengeluaran
                        </Link>
                    }
                />
            ) : (
                <>
                    <Table
                        caption="Daftar pengeluaran"
                        columns={columns}
                        rows={expenses.data}
                        rowKey={(row) => row.id}
                        onRowClick={isBillableTab ? undefined : (row) => router.visit(`/pengeluaran/${row.id}/ubah`)}
                    />

                    <Pagination
                        page={expenses.current_page}
                        totalPages={expenses.last_page}
                        onPageChange={(page) => navigate({ page })}
                    />
                </>
            )}
        </AppLayout>
    );
}
