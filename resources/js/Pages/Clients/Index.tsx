import { useState } from 'react';
import { Link, router, usePage } from '@inertiajs/react';
import AppLayout from '../../Layouts/AppLayout';
import PageHeader from '../../Components/PageHeader';
import Table from '../../Components/Table';
import Pagination from '../../Components/Pagination';
import FilterChips from '../../Components/FilterChips';
import Button from '../../Components/Button';
import TextInput from '../../Components/TextInput';
import EmptyState from '../../Components/EmptyState';
import type { PageProps } from '../../types/inertia';

interface ClientRow {
    id: number;
    type: string;
    name: string;
    address: string | null;
    default_due_days: number | null;
    archived_at: string | null;
    updated_at: string | null;
    contact_summary: { name: string; phone: string | null } | null;
    contact_count: number;
    merged_into: { id: number; name: string } | null;
}

interface ClientsPaginator {
    data: ClientRow[];
    current_page: number;
    last_page: number;
    per_page: number;
    total: number;
}

interface Props extends PageProps {
    filters: { search: string; type: string; status: string };
    clients: ClientsPaginator;
}

const TYPE_LABELS: Record<string, string> = {
    perorangan: 'Perorangan',
    instansi: 'Instansi',
};

export default function ClientsIndex() {
    const { auth, nav, filters, clients } = usePage<Props>().props;
    const [search, setSearch] = useState(filters.search);

    const navigate = (next: { search?: string; type?: string; status?: string }) => {
        router.get(
            '/klien',
            {
                search: next.search ?? filters.search,
                type: next.type ?? filters.type,
                status: next.status ?? filters.status,
            },
            { preserveState: true, preserveScroll: true, replace: true },
        );
    };

    return (
        <AppLayout reviewCount={nav.reviewCount} currentPath="/klien" user={auth.user}>
            <PageHeader
                title="Klien"
                description="Kelola data klien, kontak, dan alias."
                actions={
                    <Link
                        href="/klien/baru"
                        className="inline-flex min-h-[44px] items-center justify-center rounded-control bg-primary px-4 text-label text-on-primary transition-colors duration-150 hover:bg-primary-hover"
                    >
                        Tambah klien
                    </Link>
                }
            />

            <div className="mb-4 flex flex-col gap-3">
                <form
                    className="flex flex-col gap-2 sm:flex-row"
                    onSubmit={(event) => {
                        event.preventDefault();
                        navigate({ search });
                    }}
                >
                    <label htmlFor="cari-klien" className="sr-only">
                        Cari klien
                    </label>
                    <TextInput
                        id="cari-klien"
                        value={search}
                        onChange={(event) => setSearch(event.target.value)}
                        placeholder="Cari nama klien, kontak, nomor, atau alias"
                    />
                    <Button type="submit" variant="secondary">
                        Cari
                    </Button>
                </form>

                <div className="flex flex-wrap gap-4">
                    <FilterChips
                        label="Jenis klien"
                        value={filters.type}
                        onChange={(value) => navigate({ type: value })}
                        options={[
                            { value: 'semua', label: 'Semua jenis' },
                            { value: 'perorangan', label: 'Perorangan' },
                            { value: 'instansi', label: 'Instansi' },
                        ]}
                    />
                    <FilterChips
                        label="Status arsip"
                        value={filters.status}
                        onChange={(value) => navigate({ status: value })}
                        options={[
                            { value: 'aktif', label: 'Aktif' },
                            { value: 'arsip', label: 'Arsip' },
                            { value: 'semua', label: 'Semua' },
                        ]}
                    />
                </div>
            </div>

            {clients.data.length === 0 ? (
                <EmptyState
                    title="Belum ada klien"
                    description="Tambahkan klien baru untuk mulai mencatat pekerjaan dan dokumen."
                    action={
                        <Link
                            href="/klien/baru"
                            className="inline-flex min-h-[44px] items-center justify-center rounded-control bg-primary px-4 text-label text-on-primary hover:bg-primary-hover"
                        >
                            Tambah klien
                        </Link>
                    }
                />
            ) : (
                <>
                    <Table
                        caption="Daftar klien"
                        columns={[
                            {
                                key: 'name',
                                header: 'Nama',
                                render: (row) => (
                                    <div className="flex flex-col gap-0.5">
                                        <span className="break-words font-medium">{row.name}</span>
                                        {row.merged_into ? (
                                            <Link
                                                href={`/klien/${row.merged_into.id}`}
                                                onClick={(event) => event.stopPropagation()}
                                                className="text-xs text-primary underline"
                                            >
                                                Digabung ke {row.merged_into.name}
                                            </Link>
                                        ) : null}
                                    </div>
                                ),
                            },
                            {
                                key: 'type',
                                header: 'Jenis',
                                render: (row) => TYPE_LABELS[row.type] ?? row.type,
                            },
                            {
                                key: 'contact',
                                header: 'Kontak',
                                render: (row) =>
                                    row.contact_summary
                                        ? `${row.contact_summary.name}${row.contact_summary.phone ? ` · ${row.contact_summary.phone}` : ''}`
                                        : '-',
                            },
                            {
                                key: 'status',
                                header: 'Status',
                                render: (row) => (
                                    <span
                                        className={`inline-flex rounded-pill px-2.5 py-0.5 text-xs font-medium ${
                                            row.archived_at
                                                ? 'bg-neutral-bg text-neutral-fg'
                                                : 'bg-success-bg text-success-fg'
                                        }`}
                                    >
                                        {row.archived_at ? 'Arsip' : 'Aktif'}
                                    </span>
                                ),
                            },
                        ]}
                        rows={clients.data}
                        rowKey={(row) => row.id}
                        onRowClick={(row) => router.visit(`/klien/${row.id}`)}
                    />

                    <Pagination
                        page={clients.current_page}
                        totalPages={clients.last_page}
                        onPageChange={(page) => router.get('/klien', { ...filters, page }, { preserveState: true })}
                    />
                </>
            )}
        </AppLayout>
    );
}
