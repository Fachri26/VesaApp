import { Link, router, usePage } from '@inertiajs/react';
import { motion } from 'motion/react';
import AppLayout from '../../Layouts/AppLayout';
import PageHeader from '../../Components/PageHeader';
import Table from '../../Components/Table';
import type { TableColumn } from '../../Components/Table';
import { EASE_OUT } from '../../Components/MotionProvider';
import { formatRupiah } from '../../lib/format';
import type { PageProps } from '../../types/inertia';

const SUMMARY_CONTAINER = {
    hidden: {},
    show: { transition: { staggerChildren: 0.05, delayChildren: 0.04 } },
};

const SUMMARY_ITEM = {
    hidden: { opacity: 0, y: 8 },
    show: { opacity: 1, y: 0, transition: { duration: 0.28, ease: EASE_OUT } },
};

interface DailyPoint {
    day: number;
    date: string;
    income: string;
    expense: string;
}

interface CategoryRow {
    name: string;
    total: string;
    percentage: string;
}

interface IncomeSource {
    key: string;
    label: string;
    amount: string;
}

interface PendingCounts {
    expense_waiting: number;
    conflict_cases: number;
    failed_messages: number;
    total: number;
}

interface CashReportData {
    year: number;
    month: number;
    label: string;
    bulan: string;
    income: string;
    expense: string;
    net: string;
    payment_count: number;
    expense_count: number;
    daily: DailyPoint[];
    categories: CategoryRow[];
    income_sources: IncomeSource[];
    pending: PendingCounts;
}

interface Props extends PageProps {
    bulan: string;
    prevBulan: string;
    nextBulan: string;
    report: CashReportData;
    errors?: Record<string, string>;
}

function toDisplayNumber(value: string): number {
    const parsed = Number(value);

    return Number.isFinite(parsed) ? parsed : 0;
}

export default function CashReportIndex() {
    const { auth, nav, bulan, prevBulan, nextBulan, report, errors } = usePage<Props>().props;
    const monthError = errors?.bulan ?? null;

    const goToMonth = (target: string) => {
        router.get('/rekap-kas', { bulan: target }, { preserveState: true, preserveScroll: true, replace: true });
    };

    const maxValue = report.daily.reduce((max, point) => {
        return Math.max(max, toDisplayNumber(point.income), toDisplayNumber(point.expense));
    }, 0);
    const chartMax = maxValue > 0 ? maxValue : 1;
    const chartHeight = 160;
    const barGap = 1;
    const dayWidth = 720 / Math.max(report.daily.length, 1);
    const barWidth = Math.max(1, (dayWidth - barGap * 2) / 2);

    const categoryColumns: TableColumn<CategoryRow>[] = [
        { key: 'name', header: 'Kategori' },
        {
            key: 'total',
            header: 'Total',
            money: true,
            render: (row) => formatRupiah(row.total),
        },
        {
            key: 'percentage',
            header: 'Persentase',
            align: 'right',
            render: (row) => `${row.percentage}%`,
        },
    ];

    const netNegative = report.net.startsWith('-');

    return (
        <AppLayout reviewCount={nav.reviewCount} currentPath="/rekap-kas" user={auth.user}>
            <PageHeader
                title="Rekap kas"
                description="Uang masuk, uang keluar, dan laba per bulan."
                actions={
                    <>
                        <a
                            href={`/rekap-kas/ekspor?bulan=${bulan}&format=csv`}
                            className="inline-flex min-h-[44px] items-center justify-center rounded-control border border-outline-input bg-surface px-4 text-label text-text transition-colors duration-150 hover:bg-surface-muted"
                        >
                            Ekspor CSV
                        </a>
                        <a
                            href={`/rekap-kas/ekspor?bulan=${bulan}&format=xlsx`}
                            className="inline-flex min-h-[44px] items-center justify-center rounded-control border border-outline-input bg-surface px-4 text-label text-text transition-colors duration-150 hover:bg-surface-muted"
                        >
                            Ekspor Excel
                        </a>
                    </>
                }
            />

            {monthError ? (
                <p role="alert" className="mb-4 rounded-control bg-danger-bg px-3 py-2 text-table text-danger-fg">
                    {monthError}
                </p>
            ) : null}

            <div className="mb-6 flex flex-wrap items-center gap-2">
                <div className="inline-flex min-h-[44px] items-center rounded-control border border-outline bg-surface">
                    <button
                        type="button"
                        aria-label="Bulan sebelumnya"
                        onClick={() => goToMonth(prevBulan)}
                        className="flex min-h-[44px] min-w-[44px] items-center justify-center px-3 text-text-muted transition-colors duration-150 hover:bg-surface-muted"
                    >
                        <span aria-hidden="true">&lt;</span>
                    </button>
                    <span aria-live="polite" className="min-w-[150px] px-2 text-center text-label font-medium text-text">
                        {report.label}
                    </span>
                    <button
                        type="button"
                        aria-label="Bulan berikutnya"
                        onClick={() => goToMonth(nextBulan)}
                        className="flex min-h-[44px] min-w-[44px] items-center justify-center px-3 text-text-muted transition-colors duration-150 hover:bg-surface-muted"
                    >
                        <span aria-hidden="true">&gt;</span>
                    </button>
                </div>
            </div>

            <motion.section
                aria-label="Ringkasan kas"
                className="mb-6 grid gap-4 md:grid-cols-3"
                variants={SUMMARY_CONTAINER}
                initial="hidden"
                animate="show"
            >
                <motion.div variants={SUMMARY_ITEM} className="rounded-card border border-outline bg-accent-soft p-4">
                    <p className="text-table text-text-muted">Uang masuk</p>
                    <p className="mt-1 break-words text-page-title tabular-nums text-text">{formatRupiah(report.income)}</p>
                    <p className="mt-1 text-table text-text-muted">{report.payment_count} pembayaran diterima</p>
                </motion.div>
                <motion.div variants={SUMMARY_ITEM} className="rounded-card border border-outline bg-surface p-4">
                    <p className="text-table text-text-muted">Uang keluar</p>
                    <p className="mt-1 break-words text-page-title tabular-nums text-text">{formatRupiah(report.expense)}</p>
                    <p className="mt-1 text-table text-text-muted">{report.expense_count} pengeluaran dibayar</p>
                </motion.div>
                <motion.div variants={SUMMARY_ITEM} className="rounded-card border border-outline bg-primary p-4 text-on-primary">
                    <p className="text-table">Laba bersih kas</p>
                    <p className="mt-1 break-words text-page-title tabular-nums">{formatRupiah(report.net)}</p>
                    <p className="mt-1 text-table">Uang masuk dikurangi uang keluar</p>
                </motion.div>
            </motion.section>

            <div className="mb-6 grid gap-4 lg:grid-cols-[2fr_1fr]">
                <section aria-labelledby="cash-chart-title" className="rounded-card border border-outline bg-surface p-4">
                    <div className="mb-3 flex flex-wrap items-center justify-between gap-2">
                        <h2 id="cash-chart-title" className="text-section-title text-text">
                            Arus kas harian
                        </h2>
                        <div className="flex items-center gap-4 text-table text-text-muted">
                            <span className="inline-flex items-center gap-1.5">
                                <span aria-hidden="true" className="inline-block h-2 w-2 rounded-pill bg-success-fg" />
                                Uang masuk
                            </span>
                            <span className="inline-flex items-center gap-1.5">
                                <span aria-hidden="true" className="inline-block h-2 w-2 rounded-pill bg-danger-solid" />
                                Uang keluar
                            </span>
                        </div>
                    </div>

                    {maxValue === 0 ? (
                        <p className="py-10 text-center text-table text-text-muted">Belum ada arus kas pada bulan ini.</p>
                    ) : (
                        <div className="overflow-x-auto">
                            <svg
                                key={report.label}
                                viewBox={`0 0 720 ${chartHeight + 24}`}
                                role="img"
                                aria-label={`Grafik batang arus kas harian ${report.label}`}
                                className="h-56 w-full min-w-[600px]"
                            >
                                <line
                                    x1="0"
                                    y1={chartHeight}
                                    x2="720"
                                    y2={chartHeight}
                                    stroke="currentColor"
                                    className="text-outline"
                                />
                                {report.daily.map((point, index) => {
                                    const incomeHeight = (toDisplayNumber(point.income) / chartMax) * chartHeight;
                                    const expenseHeight = (toDisplayNumber(point.expense) / chartMax) * chartHeight;
                                    const x = index * dayWidth + barGap;
                                    const showLabel = point.day === 1 || point.day % 5 === 0;

                                    const barMotion = {
                                        initial: { scaleY: 0 },
                                        animate: { scaleY: 1 },
                                        transition: {
                                            duration: 0.35,
                                            ease: EASE_OUT,
                                            delay: Math.min(index * 0.008, 0.12),
                                        },
                                        style: { transformBox: 'fill-box' as const, transformOrigin: 'bottom' },
                                    };

                                    return (
                                        <g key={point.date}>
                                            <motion.rect
                                                x={x}
                                                y={chartHeight - incomeHeight}
                                                width={barWidth}
                                                height={Math.max(incomeHeight, 0)}
                                                fill="currentColor"
                                                className="text-success-fg"
                                                {...barMotion}
                                            >
                                                <title>{`${point.day}: masuk ${formatRupiah(point.income)}`}</title>
                                            </motion.rect>
                                            <motion.rect
                                                x={x + barWidth}
                                                y={chartHeight - expenseHeight}
                                                width={barWidth}
                                                height={Math.max(expenseHeight, 0)}
                                                fill="currentColor"
                                                className="text-danger-solid"
                                                {...barMotion}
                                            >
                                                <title>{`${point.day}: keluar ${formatRupiah(point.expense)}`}</title>
                                            </motion.rect>
                                            {showLabel ? (
                                                <text
                                                    x={x + barWidth}
                                                    y={chartHeight + 16}
                                                    textAnchor="middle"
                                                    fontSize="10"
                                                    fill="currentColor"
                                                    className="text-text-muted"
                                                >
                                                    {point.day}
                                                </text>
                                            ) : null}
                                        </g>
                                    );
                                })}
                            </svg>
                        </div>
                    )}
                </section>

                <section aria-labelledby="cash-category-title" className="rounded-card border border-outline bg-surface p-4">
                    <h2 id="cash-category-title" className="mb-3 text-section-title text-text">
                        Rincian per kategori
                    </h2>
                    <Table
                        columns={categoryColumns}
                        rows={report.categories}
                        rowKey={(row) => row.name}
                        caption="Rincian pengeluaran per kategori"
                        empty={<p className="text-table text-text-muted">Belum ada pengeluaran terbayar.</p>}
                    />
                    <p className="mt-3 text-table text-text-muted">Hanya pengeluaran yang sudah dibayar.</p>
                </section>
            </div>

            <section aria-labelledby="cash-source-title" className="mb-6 rounded-card border border-outline bg-surface p-4">
                <h2 id="cash-source-title" className="mb-3 text-section-title text-text">
                    Sumber uang masuk
                </h2>
                <dl className="grid gap-3 sm:grid-cols-2">
                    {report.income_sources.map((source) => (
                        <div key={source.key} className="rounded-control bg-surface-muted px-3 py-2">
                            <dt className="text-table text-text-muted">{source.label}</dt>
                            <dd className="mt-0.5 text-section-title tabular-nums text-text">
                                {formatRupiah(source.amount)}
                            </dd>
                        </div>
                    ))}
                </dl>
            </section>

            <section
                aria-labelledby="cash-pending-title"
                className="rounded-card border border-outline bg-warning-bg p-4 text-warning-fg"
            >
                <div className="flex flex-wrap items-start justify-between gap-3">
                    <div>
                        <h2 id="cash-pending-title" className="text-section-title">
                            {report.pending.total} entri belum dihitung
                        </h2>
                        <p className="mt-1 text-table">
                            {report.pending.expense_waiting} pengeluaran menunggu konfirmasi,{' '}
                            {report.pending.conflict_cases} bentrok terbuka, {report.pending.failed_messages} pesan gagal
                            belum ditinjau. Entri ini tidak ditambahkan ke uang masuk, uang keluar, atau laba.
                        </p>
                    </div>
                    <Link
                        href="/perlu-ditinjau"
                        className="inline-flex min-h-[44px] items-center justify-center rounded-control border border-warning-fg bg-surface px-4 text-label text-warning-fg transition-colors duration-150 hover:bg-surface-muted"
                    >
                        Tinjau entri
                    </Link>
                </div>
            </section>

            {netNegative ? (
                <p className="mt-4 text-table text-text-muted">
                    Laba bersih kas negatif ditampilkan dengan tanda minus, misalnya &minus;Rp 50.000.
                </p>
            ) : null}
        </AppLayout>
    );
}
