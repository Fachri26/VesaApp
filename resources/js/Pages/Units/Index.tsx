import { useState } from 'react';
import { Link, router, usePage } from '@inertiajs/react';
import AppLayout from '../../Layouts/AppLayout';
import PageHeader from '../../Components/PageHeader';
import FilterChips from '../../Components/FilterChips';
import Button from '../../Components/Button';
import TextInput from '../../Components/TextInput';
import EmptyState from '../../Components/EmptyState';
import EntryCode from '../../Components/EntryCode';
import { formatTanggalTabel } from '../../lib/format';
import type { PageProps } from '../../types/inertia';

interface UnitRow {
    id: number;
    code: string;
    client_id: number;
    client_name: string;
    schedule_id: number | null;
    schedule_code: string | null;
    status: string;
    status_label: string;
    kurang_count: number;
    lebih_count: number;
    collected_at: string | null;
    version: number;
    updated_at: string | null;
    created_at: string | null;
}

interface Props extends PageProps {
    filters: { status: string; search: string };
    units: UnitRow[];
    counts: Record<string, number>;
    statuses: { value: string; label: string }[];
}

export default function UnitsIndex() {
    const { auth, nav, filters, units, counts, statuses } = usePage<Props>().props;
    const [search, setSearch] = useState(filters.search);

    const navigate = (next: { search?: string; status?: string }) => {
        router.get(
            '/unit',
            {
                search: next.search ?? filters.search,
                status: next.status ?? filters.status,
            },
            { preserveState: true, preserveScroll: true, replace: true },
        );
    };

    const visibleStatuses =
        filters.status === 'semua' ? statuses : statuses.filter((item) => item.value === filters.status);

    return (
        <AppLayout reviewCount={nav.reviewCount} currentPath="/unit" user={auth.user}>
            <PageHeader
                title="Unit"
                description="Unit servis per tahapan status. Klik kartu untuk membuka detail, checklist, dan catatan kondisi."
                actions={
                    <Link
                        href="/unit/baru"
                        className="inline-flex min-h-[44px] items-center justify-center rounded-pill bg-primary bg-linear-to-b from-primary to-primary-deep px-5 text-[0.9375rem] font-semibold leading-5 text-on-primary transition-colors duration-150 hover:from-primary-deep hover:to-primary-deep"
                    >
                        Catat unit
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
                    <label htmlFor="cari-unit" className="sr-only">
                        Cari unit
                    </label>
                    <TextInput
                        id="cari-unit"
                        value={search}
                        onChange={(event) => setSearch(event.target.value)}
                        placeholder="Cari kode unit atau nama klien"
                    />
                    <Button type="submit" variant="secondary">
                        Cari
                    </Button>
                </form>

                <FilterChips
                    label="Tahap status unit"
                    value={filters.status}
                    onChange={(value) => navigate({ status: value })}
                    options={[
                        { value: 'semua', label: 'Semua', count: counts.semua ?? 0 },
                        ...statuses.map((item) => ({
                            value: item.value,
                            label: item.label,
                            count: counts[item.value] ?? 0,
                        })),
                    ]}
                />
            </div>

            {units.length === 0 ? (
                <EmptyState
                    title="Belum ada unit"
                    description="Catat unit servis yang dibawa pulang klien untuk mulai memantau tahapan pengerjaannya."
                    action={
                        <Link
                            href="/unit/baru"
                            className="inline-flex min-h-[44px] items-center justify-center rounded-pill bg-primary px-5 text-label text-on-primary hover:bg-primary-hover"
                        >
                            Catat unit
                        </Link>
                    }
                />
            ) : (
                <div className="grid grid-cols-1 gap-3 sm:grid-cols-2 lg:grid-cols-3 xl:grid-cols-6">
                    {visibleStatuses.map((status) => {
                        const columnUnits = units.filter((unit) => unit.status === status.value);

                        return (
                            <section
                                key={status.value}
                                aria-label={`Tahap ${status.label}`}
                                className="flex min-w-0 flex-col gap-3 rounded-card bg-accent-soft/60 p-3"
                            >
                                <div className="px-1">
                                    <h2 className="text-label font-semibold text-text">{status.label}</h2>
                                    <p className="text-xs text-text-muted">{columnUnits.length} unit</p>
                                </div>

                                {columnUnits.length === 0 ? (
                                    <p className="rounded-card border border-dashed border-outline bg-surface/70 px-3 py-4 text-xs text-text-muted">
                                        Belum ada unit.
                                    </p>
                                ) : (
                                    <ul className="flex flex-col gap-2">
                                        {columnUnits.map((unit) => (
                                            <li key={unit.id}>
                                                <Link
                                                    href={`/unit/${unit.id}`}
                                                    className="block rounded-card border border-outline bg-surface p-3 transition-colors duration-150 hover:border-accent"
                                                >
                                                    <EntryCode code={unit.code} />
                                                    <p className="mt-1 break-words text-sm font-semibold leading-5 text-text">
                                                        {unit.client_name}
                                                    </p>
                                                    <p className="mt-2 text-xs text-text-muted">
                                                        {formatTanggalTabel(unit.created_at ?? unit.updated_at)}
                                                    </p>
                                                    {unit.kurang_count > 0 || unit.lebih_count > 0 ? (
                                                        <p className="mt-1 text-xs text-text-muted">
                                                            {unit.kurang_count > 0 ? `Kurang ${unit.kurang_count}` : ''}
                                                            {unit.kurang_count > 0 && unit.lebih_count > 0 ? ' · ' : ''}
                                                            {unit.lebih_count > 0 ? `Lebih ${unit.lebih_count}` : ''}
                                                        </p>
                                                    ) : null}
                                                </Link>
                                            </li>
                                        ))}
                                    </ul>
                                )}
                            </section>
                        );
                    })}
                </div>
            )}
        </AppLayout>
    );
}
