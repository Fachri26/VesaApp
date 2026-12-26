import { useEffect, useState } from 'react';
import { Link, router, usePage } from '@inertiajs/react';
import AppLayout from '../../Layouts/AppLayout';
import PageHeader from '../../Components/PageHeader';
import FilterChips from '../../Components/FilterChips';
import Toast from '../../Components/Toast';
import CalendarViews from '../../Components/Calendar/CalendarViews';
import type { CalendarView } from '../../Components/Calendar/CalendarViews';
import {
    addDays,
    dateKey,
    formatDateLong,
    formatMonthLabel,
    formatWeekRange,
    parseDateKey,
    startOfWeekMonday,
} from '../../Components/Calendar/schedule';
import type { ScheduleRow } from '../../Components/Calendar/schedule';
import SchedulePanel from './SchedulePanel';
import type { PageProps } from '../../types/inertia';

interface Filters {
    view: CalendarView;
    date: string;
    show_cancelled: boolean;
    selected: number | null;
    view_explicit: boolean;
}

interface Props extends PageProps {
    filters: Filters;
    schedules: ScheduleRow[];
    today: string;
    conflictOption: string;
    visitHours: string[];
}

const VIEW_OPTIONS: { value: CalendarView; label: string }[] = [
    { value: 'bulan', label: 'Bulan' },
    { value: 'minggu', label: 'Minggu' },
    { value: 'hari', label: 'Hari' },
    { value: 'agenda', label: 'Agenda' },
];

function shiftDate(date: string, view: CalendarView, direction: 1 | -1): string {
    if (view === 'minggu') {
        return addDays(date, 7 * direction);
    }

    if (view === 'hari') {
        return addDays(date, direction);
    }

    if (view === 'bulan') {
        const parsed = parseDateKey(date);
        const target = new Date(Date.UTC(parsed.getUTCFullYear(), parsed.getUTCMonth() + direction, 1));

        return dateKey(target);
    }

    return addDays(date, 7 * direction);
}

export default function SchedulesIndex() {
    const page = usePage<Props>();
    const { auth, nav, filters, schedules, today } = page.props;
    const flash = (page as unknown as { flash?: Record<string, unknown> }).flash;
    const flashStatus = typeof flash?.status === 'string' ? flash.status : null;
    const flashWarning = typeof flash?.warning === 'string' ? flash.warning : null;

    const [selectedId, setSelectedId] = useState<number | null>(filters.selected);
    const [toast, setToast] = useState<{ message: string; tone: 'success' | 'danger' | 'info' } | null>(null);

    useEffect(() => {
        setSelectedId(filters.selected);
    }, [filters.selected]);

    useEffect(() => {
        if (filters.view_explicit || typeof window === 'undefined') {
            return;
        }

        if (window.innerWidth < 768 && filters.view !== 'agenda') {
            router.get(
                '/jadwal',
                { view: 'agenda', date: filters.date },
                { replace: true, preserveState: true, preserveScroll: true },
            );
        }
    }, [filters.view, filters.view_explicit, filters.date]);

    const navigate = (
        next: Partial<{ view: CalendarView; date: string; show_cancelled: boolean; selected: number | null }>,
    ) => {
        const view = next.view ?? filters.view;
        const date = next.date ?? filters.date;
        const showCancelled = next.show_cancelled ?? filters.show_cancelled;
        const selected = next.selected !== undefined ? next.selected : null;
        const query: Record<string, string | number> = { view, date };

        if (showCancelled) {
            query.show_cancelled = 1;
        }

        if (selected !== null) {
            query.selected = selected;
        }

        router.get('/jadwal', query, { preserveState: true, preserveScroll: true, replace: true });
    };

    const openSchedule = (id: number) => {
        setSelectedId(id);
        navigate({ selected: id });
    };

    const closePanel = () => {
        setSelectedId(null);
        navigate({ selected: null });
    };

    const createSlot = (date: string, startTime?: string) => {
        const query: Record<string, string> = { date };

        if (startTime) {
            query.start_time = startTime;
        }

        router.get('/jadwal/baru', query);
    };

    const selected = selectedId !== null ? schedules.find((schedule) => schedule.id === selectedId) ?? null : null;
    const count = schedules.length;

    let description: string;

    if (filters.view === 'bulan') {
        description = `${formatMonthLabel(filters.date)} · ${count} jadwal`;
    } else if (filters.view === 'hari') {
        description = `${formatDateLong(filters.date)} · ${count} jadwal`;
    } else if (filters.view === 'agenda') {
        description = `Agenda · ${count} jadwal`;
    } else {
        description = `Minggu, ${formatWeekRange(startOfWeekMonday(filters.date))} · ${count} jadwal`;
    }

    return (
        <AppLayout reviewCount={nav.reviewCount} currentPath="/jadwal" user={auth.user}>
            <PageHeader
                title="Jadwal"
                description={description}
                actions={
                    <Link
                        href={`/jadwal/baru?date=${filters.date}`}
                        className="inline-flex min-h-[44px] items-center justify-center rounded-control bg-primary px-4 text-label text-on-primary transition-colors duration-150 hover:bg-primary-hover"
                    >
                        Tambah jadwal
                    </Link>
                }
            />

            <div className="mb-4 flex flex-col gap-3 lg:flex-row lg:items-center lg:justify-between">
                <FilterChips
                    label="Tampilan kalender"
                    options={VIEW_OPTIONS}
                    value={filters.view}
                    onChange={(value) => navigate({ view: value as CalendarView })}
                />

                <div className="flex flex-wrap items-center gap-2">
                    <button
                        type="button"
                        aria-label="Sebelumnya"
                        onClick={() => navigate({ date: shiftDate(filters.date, filters.view, -1) })}
                        className="inline-flex h-11 w-11 min-h-[44px] min-w-[44px] items-center justify-center rounded-control border border-outline-input bg-surface text-text hover:bg-surface-muted"
                    >
                        &lt;
                    </button>
                    <button
                        type="button"
                        onClick={() => navigate({ date: today })}
                        className="inline-flex min-h-[44px] items-center justify-center rounded-control border border-outline-input bg-surface px-3 text-label text-text hover:bg-surface-muted"
                    >
                        Hari ini
                    </button>
                    <button
                        type="button"
                        aria-label="Berikutnya"
                        onClick={() => navigate({ date: shiftDate(filters.date, filters.view, 1) })}
                        className="inline-flex h-11 w-11 min-h-[44px] min-w-[44px] items-center justify-center rounded-control border border-outline-input bg-surface text-text hover:bg-surface-muted"
                    >
                        &gt;
                    </button>
                    <input
                        type="date"
                        aria-label="Pilih tanggal"
                        value={filters.date}
                        onChange={(event) => {
                            if (event.target.value !== '') {
                                navigate({ date: event.target.value });
                            }
                        }}
                        className="min-h-[44px] rounded-control border border-outline-input bg-surface px-3 text-sm text-text"
                    />
                    <label className="inline-flex min-h-[44px] cursor-pointer items-center gap-2 text-sm text-text">
                        <input
                            type="checkbox"
                            checked={filters.show_cancelled}
                            onChange={(event) => navigate({ show_cancelled: event.target.checked })}
                            className="h-4 w-4"
                        />
                        Tampilkan dibatalkan
                    </label>
                </div>
            </div>

            <div className={selected ? 'md:pr-[400px]' : ''}>
                <CalendarViews
                    view={filters.view}
                    date={filters.date}
                    schedules={schedules}
                    today={today}
                    selectedId={selectedId}
                    onSelectDate={(date) => navigate({ date })}
                    onOpenSchedule={openSchedule}
                    onCreateSlot={createSlot}
                />
            </div>

            {selected ? (
                <SchedulePanel
                    key={`${selected.id}-${selected.version}`}
                    schedule={selected}
                    onClose={closePanel}
                    onToast={(message) => setToast({ message, tone: 'success' })}
                />
            ) : null}

            <Toast
                message={toast?.message ?? flashWarning ?? flashStatus}
                tone={toast?.tone ?? (flashWarning ? 'info' : 'success')}
                onClose={() => setToast(null)}
            />
        </AppLayout>
    );
}
