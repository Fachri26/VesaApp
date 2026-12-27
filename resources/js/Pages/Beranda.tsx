import { Link, usePage } from '@inertiajs/react';
import { motion } from 'motion/react';
import AppLayout from '../Layouts/AppLayout';
import PageHeader from '../Components/PageHeader';
import EmptyState from '../Components/EmptyState';
import EntryCode from '../Components/EntryCode';
import { EASE_OUT } from '../Components/MotionProvider';
import { formatJamWib, formatRupiah, formatTanggalTabel } from '../lib/format';
import type { PageProps } from '../types/inertia';

const SUMMARY_CONTAINER = {
    hidden: {},
    show: { transition: { staggerChildren: 0.05, delayChildren: 0.04 } },
};

const SUMMARY_ITEM = {
    hidden: { opacity: 0, y: 8 },
    show: { opacity: 1, y: 0, transition: { duration: 0.28, ease: EASE_OUT } },
};

interface ScheduleRow {
    id: number;
    code: string;
    starts_at: string | null;
    job_type: string;
    job_type_label: string;
    status: string;
    status_label: string;
    client_name: string | null;
    location: string | null;
    problem: string | null;
}

interface OverdueRow {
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

interface DebtItem {
    id: number;
    supplier: string | null;
    item_name: string | null;
    spent_on: string | null;
    amount: string;
}

interface Props extends PageProps {
    today: string;
    schedules: ScheduleRow[];
    pending: {
        expense_waiting: number;
        conflict_cases: number;
        failed_messages: number;
        total: number;
    };
    overdue: OverdueRow[];
    overdue_summary: {
        total: string;
        count: number;
        max_days_overdue: number;
    };
    supplier_debt: {
        total: string;
        count: number;
        items: DebtItem[];
    };
}

function todayLabel(): string {
    const formatted = new Intl.DateTimeFormat('id-ID', {
        weekday: 'long',
        day: 'numeric',
        month: 'long',
        year: 'numeric',
        timeZone: 'Asia/Jakarta',
    }).format(new Date());

    return formatted.charAt(0).toUpperCase() + formatted.slice(1);
}

export default function Beranda() {
    const { auth, nav, schedules, pending, overdue, overdue_summary, supplier_debt } =
        usePage<Props>().props;

    return (
        <AppLayout reviewCount={nav.reviewCount} currentPath="/beranda" user={auth.user}>
            <PageHeader title="Beranda" description={todayLabel()} />

            <motion.section
                aria-label="Ringkasan hari ini"
                className="mb-6 grid gap-4 md:grid-cols-3"
                variants={SUMMARY_CONTAINER}
                initial="hidden"
                animate="show"
            >
                <motion.div
                    variants={SUMMARY_ITEM}
                    className="flex flex-col rounded-card border border-outline bg-accent-soft p-4"
                >
                    <p className="text-table font-medium text-accent-strong">Perlu ditinjau</p>
                    <p className="mt-1 text-page-title tabular-nums text-text">{pending.total} entri</p>
                    <div className="mt-2 flex items-center justify-between gap-2 text-table">
                        <p className="text-text-muted">Menunggu tindakan admin</p>
                        <Link href="/perlu-ditinjau" className="font-semibold text-accent-strong underline-offset-2 hover:underline">
                            Tinjau
                        </Link>
                    </div>
                </motion.div>

                <motion.div
                    variants={SUMMARY_ITEM}
                    className="flex flex-col rounded-card border border-outline bg-surface p-4"
                >
                    <p className="text-table font-medium text-text-muted">Tagihan lewat jatuh tempo</p>
                    <p className="mt-1 break-words text-page-title tabular-nums text-text">
                        {formatRupiah(overdue_summary.total)}
                    </p>
                    <div className="mt-2 flex items-center justify-between gap-2 text-table">
                        <p className="text-text-muted">
                            {overdue_summary.count} invoice
                            {overdue_summary.max_days_overdue > 0
                                ? ` · lewat ${overdue_summary.max_days_overdue} hari`
                                : ''}
                        </p>
                        <Link href="/piutang" className="font-semibold text-primary underline-offset-2 hover:underline">
                            Lihat piutang
                        </Link>
                    </div>
                </motion.div>

                <motion.div
                    variants={SUMMARY_ITEM}
                    className="flex flex-col rounded-card border border-outline bg-surface p-4"
                >
                    <p className="text-table font-medium text-text-muted">Utang pemasok</p>
                    <p className="mt-1 break-words text-page-title tabular-nums text-text">
                        {formatRupiah(supplier_debt.total)}
                    </p>
                    <div className="mt-2 flex items-center justify-between gap-2 text-table">
                        <p className="text-text-muted">{supplier_debt.count} pengeluaran belum dibayar</p>
                        <Link
                            href="/pengeluaran?tab=utang"
                            className="font-semibold text-primary underline-offset-2 hover:underline"
                        >
                            Lihat
                        </Link>
                    </div>
                </motion.div>
            </motion.section>

            <div className="grid gap-4 lg:grid-cols-[2fr_1fr]">
                <section aria-labelledby="today-schedules-title" className="rounded-card border border-outline bg-surface p-4">
                    <div className="mb-3 flex flex-wrap items-start justify-between gap-2">
                        <div>
                            <h2 id="today-schedules-title" className="text-section-title text-text">
                                Jadwal hari ini
                            </h2>
                            <p className="text-table text-text-muted">{schedules.length} jadwal · urut jam</p>
                        </div>
                        <Link href="/jadwal" className="text-label font-semibold text-primary underline-offset-2 hover:underline">
                            Buka jadwal
                        </Link>
                    </div>

                    {schedules.length === 0 ? (
                        <EmptyState title="Tidak ada jadwal hari ini" description="Jadwal yang jatuh hari ini akan tampil di sini." />
                    ) : (
                        <ul className="flex flex-col">
                            {schedules.map((schedule) => (
                                <li
                                    key={schedule.id}
                                    className="flex flex-col gap-1 border-t border-outline py-3 first:border-t-0 first:pt-0 sm:flex-row sm:gap-4"
                                >
                                    <span className="w-24 shrink-0 text-label font-semibold tabular-nums text-text">
                                        {formatJamWib(schedule.starts_at)}
                                    </span>
                                    <div className="min-w-0">
                                        <p className="text-body font-semibold text-text">
                                            {schedule.client_name ?? '-'}
                                        </p>
                                        <p className="text-table text-text-muted">
                                            {schedule.job_type_label}
                                            {schedule.location ? ` · ${schedule.location}` : ''}
                                        </p>
                                        {schedule.problem ? (
                                            <p className="text-table text-text-muted">{schedule.problem}</p>
                                        ) : null}
                                    </div>
                                </li>
                            ))}
                        </ul>
                    )}
                </section>

                <div className="flex flex-col gap-4">
                    <section aria-labelledby="overdue-title" className="rounded-card border border-outline bg-surface p-4">
                        <div className="mb-3 flex items-center justify-between gap-2">
                            <h2 id="overdue-title" className="text-section-title text-text">
                                Tagihan lewat jatuh tempo
                            </h2>
                            <Link href="/piutang" className="text-label font-semibold text-primary underline-offset-2 hover:underline">
                                Lihat piutang
                            </Link>
                        </div>

                        {overdue.length === 0 ? (
                            <p className="text-table text-text-muted">Tidak ada tagihan yang lewat jatuh tempo.</p>
                        ) : (
                            <ul className="flex flex-col">
                                {overdue.slice(0, 5).map((row) => (
                                    <li key={row.document_id} className="border-t border-outline py-3 first:border-t-0 first:pt-0">
                                        <div className="flex items-center justify-between gap-2">
                                            <EntryCode code={row.number ?? '-'} />
                                            <span className="text-table font-semibold tabular-nums text-text">
                                                {formatRupiah(row.remaining)}
                                            </span>
                                        </div>
                                        <p className="mt-1 text-body font-semibold text-text">
                                            {row.client_name ?? '-'}
                                        </p>
                                        <p className="text-table text-text-muted">
                                            Jatuh tempo {formatTanggalTabel(row.due_on)}
                                        </p>
                                        <p className="text-table font-medium text-danger-fg">
                                            Lewat {row.days_overdue} hari
                                        </p>
                                    </li>
                                ))}
                            </ul>
                        )}
                    </section>

                    <section aria-labelledby="supplier-debt-title" className="rounded-card border border-outline bg-surface p-4">
                        <div className="mb-3 flex items-center justify-between gap-2">
                            <h2 id="supplier-debt-title" className="text-section-title text-text">
                                Utang pemasok
                            </h2>
                            <Link
                                href="/pengeluaran?tab=utang"
                                className="text-label font-semibold text-primary underline-offset-2 hover:underline"
                            >
                                Lihat pengeluaran
                            </Link>
                        </div>

                        {supplier_debt.items.length === 0 ? (
                            <p className="text-table text-text-muted">Tidak ada utang pemasok.</p>
                        ) : (
                            <ul className="flex flex-col">
                                {supplier_debt.items.map((item) => (
                                    <li key={item.id} className="border-t border-outline py-3 first:border-t-0 first:pt-0">
                                        <div className="flex items-center justify-between gap-2">
                                            <p className="text-body font-semibold text-text">
                                                {item.supplier ?? '-'}
                                            </p>
                                            <span className="text-table font-semibold tabular-nums text-text">
                                                {formatRupiah(item.amount)}
                                            </span>
                                        </div>
                                        <p className="text-table text-text-muted">
                                            {item.item_name ?? '-'} · {formatTanggalTabel(item.spent_on)}
                                        </p>
                                    </li>
                                ))}
                            </ul>
                        )}
                    </section>
                </div>
            </div>
        </AppLayout>
    );
}
