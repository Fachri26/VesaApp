import {
    HARI_PENDEK,
    addDays,
    dateKey,
    formatDateLong,
    formatDayNumber,
    formatWibTime,
    isTentativeStatus,
    jobTypeColorClass,
    jobTypeBarClass,
    parseDateKey,
    scheduleInterval,
    scheduleTimeLabel,
    startOfWeekMonday,
} from './schedule';
import type { Interval, ScheduleRow } from './schedule';

export type CalendarView = 'bulan' | 'minggu' | 'hari' | 'agenda';

interface CalendarViewsProps {
    view: CalendarView;
    date: string;
    schedules: ScheduleRow[];
    today: string;
    selectedId: number | null;
    onSelectDate: (date: string) => void;
    onOpenSchedule: (id: number) => void;
    onCreateSlot: (date: string, startTime?: string) => void;
}

export function JobIcon({ jobType }: { jobType: string }) {
    const common = 'h-3.5 w-3.5 shrink-0';

    if (jobType === 'laptop_komputer') {
        return (
            <svg aria-hidden="true" viewBox="0 0 16 16" className={common} fill="currentColor">
                <path d="M3 3.5A1.5 1.5 0 0 1 4.5 2h7A1.5 1.5 0 0 1 13 3.5V10H3V3.5Zm1.5 0V8.5h7V3.5h-7ZM1 11h14v1.2a.8.8 0 0 1-.8.8H1.8a.8.8 0 0 1-.8-.8V11Z" />
            </svg>
        );
    }

    if (jobType === 'cctv') {
        return (
            <svg aria-hidden="true" viewBox="0 0 16 16" className={common} fill="currentColor">
                <path d="M2 4.2 11.5 2l1 3.7-2.2.6V10a1 1 0 0 1-1 1H8v2H6v-2H4a1 1 0 0 1-1-1V7.1l-1.4.4L2 4.2Zm3 2.2V9h4.3V7.1L5 7.5v-.9Z" />
            </svg>
        );
    }

    if (jobType === 'listrik_jaringan') {
        return (
            <svg aria-hidden="true" viewBox="0 0 16 16" className={common} fill="currentColor">
                <path d="M9 1 3 9h4l-1 6 7-8.5H8.6L9 1Z" />
            </svg>
        );
    }

    return (
        <svg aria-hidden="true" viewBox="0 0 16 16" className={common} fill="currentColor">
            <path d="M10.7 2.1a4.2 4.2 0 0 0-4.4 5.7L2 12.1V14h2l4.3-4.3a4.2 4.2 0 0 0 5.7-4.4l-2.4 2.4-2-2 2.4-2.4a4.3 4.3 0 0 0-1.3-1.2Z" />
        </svg>
    );
}

function ConflictIcon({ label = 'Bentrok dengan jadwal lain' }: { label?: string }) {
    return (
        <span role="img" aria-label={label} title={label} className="inline-flex shrink-0 text-danger-fg">
            <svg aria-hidden="true" viewBox="0 0 16 16" className="h-3.5 w-3.5" fill="currentColor">
                <path d="M8 1.5 15 14H1L8 1.5Zm-.75 4v4h1.5v-4h-1.5Zm0 5v1.5h1.5V10.5h-1.5Z" />
            </svg>
        </span>
    );
}

function eventsByDate(schedules: ScheduleRow[]): Map<string, { schedule: ScheduleRow; interval: Interval }[]> {
    const map = new Map<string, { schedule: ScheduleRow; interval: Interval }[]>();

    for (const schedule of schedules) {
        if (schedule.status === 'belum_sepakat' || schedule.starts_at === null) {
            continue;
        }

        const interval = scheduleInterval(schedule);

        if (interval === null) {
            continue;
        }

        const list = map.get(interval.date) ?? [];
        list.push({ schedule, interval });
        map.set(interval.date, list);
    }

    for (const list of map.values()) {
        list.sort((a, b) => a.interval.startMin - b.interval.startMin || a.schedule.id - b.schedule.id);
    }

    return map;
}

function EventBadge({ schedule }: { schedule: ScheduleRow }) {
    const tentative = isTentativeStatus(schedule.status);

    return (
        <span className="inline-flex items-center gap-1">
            {schedule.conflict_ids.length > 0 ? <ConflictIcon /> : null}
            {tentative ? <span className="italic">belum pasti</span> : null}
            {schedule.is_cancelled ? <span className="font-semibold">dibatalkan</span> : null}
        </span>
    );
}

function MonthView({
    date,
    schedules,
    today,
    selectedId,
    onSelectDate,
    onOpenSchedule,
    onCreateSlot,
}: CalendarViewsProps) {
    const anchor = parseDateKey(date);
    const monthStart = dateKey(new Date(Date.UTC(anchor.getUTCFullYear(), anchor.getUTCMonth(), 1)));
    const gridStart = startOfWeekMonday(monthStart);
    const map = eventsByDate(schedules);
    const cells = Array.from({ length: 42 }, (_, index) => addDays(gridStart, index));
    const month = anchor.getUTCMonth();
    const weeks = cells.slice(0, 35).some((cell) => parseDateKey(cell).getUTCMonth() === month && cell >= cells[34])
        ? cells
        : cells.slice(0, 35);

    return (
        <div className="rounded-card border border-outline bg-surface p-2 sm:p-3">
            <div className="grid grid-cols-7 gap-1">
                {['Sen', 'Sel', 'Rab', 'Kam', 'Jum', 'Sab', 'Min'].map((label) => (
                    <div key={label} className="px-1 py-1.5 text-center text-xs font-semibold text-text-muted">
                        {label}
                    </div>
                ))}
                {weeks.map((cell) => {
                    const cellDate = parseDateKey(cell);
                    const inMonth = cellDate.getUTCMonth() === month;
                    const isToday = cell === today;
                    const selected = cell === date;
                    const events = map.get(cell) ?? [];
                    const visible = events.slice(0, 3);
                    const remaining = events.length - visible.length;

                    return (
                        <div
                            key={cell}
                            role="gridcell"
                            aria-label={formatDateLong(cell)}
                            className={`relative min-h-[96px] rounded-control border p-1.5 text-left sm:min-h-[112px] ${
                                selected ? 'border-2 border-primary' : 'border-outline'
                            } ${inMonth ? 'bg-surface' : 'bg-surface-muted/60'}`}
                        >
                            <button
                                type="button"
                                aria-label={`Tambah jadwal ${formatDateLong(cell)}`}
                                onClick={() => {
                                    onSelectDate(cell);
                                    onCreateSlot(cell);
                                }}
                                className="absolute inset-0 z-0 cursor-pointer rounded-control hover:bg-primary-soft/40"
                            />
                            <div className="pointer-events-none relative z-10 flex items-center justify-between">
                                <span
                                    className={`inline-flex h-6 w-6 items-center justify-center rounded-pill text-xs font-semibold ${
                                        isToday
                                            ? 'bg-primary text-on-primary'
                                            : inMonth
                                              ? 'text-text'
                                              : 'text-text-muted'
                                    }`}
                                >
                                    {formatDayNumber(cell)}
                                </span>
                            </div>
                            <div className="relative z-10 mt-1 flex flex-col gap-1">
                                {visible.map(({ schedule, interval }) => (
                                    <button
                                        key={schedule.id}
                                        type="button"
                                        onClick={(event) => {
                                            event.stopPropagation();
                                            onSelectDate(cell);
                                            onOpenSchedule(schedule.id);
                                        }}
                                        className={`flex w-full items-center gap-1 truncate rounded border-l-4 px-1.5 py-0.5 text-left text-[11px] leading-4 ${
                                            schedule.id === selectedId ? 'ring-2 ring-primary' : ''
                                        } ${jobTypeColorClass(schedule.job_type)} ${
                                            isTentativeStatus(schedule.status) ? 'border border-dashed border-outline-input' : ''
                                        } ${schedule.is_cancelled ? 'opacity-60 line-through' : ''}`}
                                        title={`${formatWibTime(schedule.starts_at)} ${schedule.client_name} · ${schedule.job_type_label}`}
                                    >
                                        <JobIcon jobType={schedule.job_type} />
                                        <span className="tabular-nums">{formatWibTime(schedule.starts_at)}</span>
                                        <span className="truncate">{schedule.client_name}</span>
                                        {schedule.conflict_ids.length > 0 ? <ConflictIcon /> : null}
                                        {isTentativeStatus(schedule.status) ? <span className="sr-only">belum pasti</span> : null}
                                    </button>
                                ))}
                                {remaining > 0 ? (
                                    <button
                                        type="button"
                                        onClick={(event) => {
                                            event.stopPropagation();
                                            onSelectDate(cell);
                                        }}
                                        className="text-left text-[11px] font-medium text-primary hover:underline"
                                    >
                                        +{remaining} lainnya
                                    </button>
                                ) : null}
                            </div>
                        </div>
                    );
                })}
            </div>
        </div>
    );
}

interface LaidOutEvent {
    schedule: ScheduleRow;
    interval: Interval;
    lane: number;
    lanes: number;
}

function layoutDayEvents(items: { schedule: ScheduleRow; interval: Interval }[]): LaidOutEvent[] {
    const sorted = [...items].sort(
        (a, b) => a.interval.startMin - b.interval.startMin || a.schedule.id - b.schedule.id,
    );
    const result: LaidOutEvent[] = [];
    let cluster: LaidOutEvent[] = [];
    let clusterEnd = -1;

    const flush = () => {
        const laneCount = cluster.reduce((max, item) => Math.max(max, item.lane + 1), 1);

        for (const item of cluster) {
            item.lanes = laneCount;
            result.push(item);
        }

        cluster = [];
        clusterEnd = -1;
    };

    for (const item of sorted) {
        if (cluster.length > 0 && item.interval.startMin >= clusterEnd) {
            flush();
        }

        const usedLanes = new Map<number, number>();

        for (const existing of cluster) {
            const currentEnd = usedLanes.get(existing.lane) ?? -1;
            usedLanes.set(existing.lane, Math.max(currentEnd, existing.interval.endMin));
        }

        let lane = 0;

        while ((usedLanes.get(lane) ?? -1) > item.interval.startMin) {
            lane++;
        }

        const laid: LaidOutEvent = { ...item, lane, lanes: 1 };
        cluster.push(laid);
        clusterEnd = Math.max(clusterEnd, item.interval.endMin);
    }

    if (cluster.length > 0) {
        flush();
    }

    return result;
}

function TimeGrid({
    days,
    schedules,
    today,
    selectedId,
    onSelectDate,
    onOpenSchedule,
    onCreateSlot,
}: {
    days: string[];
    schedules: ScheduleRow[];
    today: string;
    selectedId: number | null;
    onSelectDate: (date: string) => void;
    onOpenSchedule: (id: number) => void;
    onCreateSlot: (date: string, startTime?: string) => void;
}) {
    const map = eventsByDate(schedules);
    const daySet = new Set(days);
    const allIntervals = Array.from(map.entries())
        .filter(([day]) => daySet.has(day))
        .flatMap(([, items]) => items.map((item) => item.interval));

    let startHour = 7;
    let endHour = 21;

    for (const interval of allIntervals) {
        startHour = Math.min(startHour, Math.floor(interval.startMin / 60));
        endHour = Math.max(endHour, Math.ceil(interval.endMin / 60));
    }

    startHour = Math.max(0, startHour);
    endHour = Math.min(24, Math.max(endHour, startHour + 1));

    const hours = Array.from({ length: endHour - startHour }, (_, index) => startHour + index);
    const hourHeight = 56;
    const totalHeight = hours.length * hourHeight;

    return (
        <div className="overflow-x-auto rounded-card border border-outline bg-surface">
            <div className={days.length === 1 ? 'min-w-0' : 'min-w-[760px]'}>
                <div
                    className="grid border-b border-outline"
                    style={{ gridTemplateColumns: `56px repeat(${days.length}, minmax(0, 1fr))` }}
                >
                    <div className="border-r border-outline" />
                    {days.map((day) => (
                        <button
                            key={day}
                            type="button"
                            onClick={() => onSelectDate(day)}
                            className={`flex min-h-[52px] flex-col items-center justify-center border-r border-outline px-1 py-1.5 text-center last:border-r-0 ${
                                day === today ? 'bg-primary-soft' : ''
                            }`}
                        >
                            <span className="text-xs text-text-muted">{HARI_PENDEK[parseDateKey(day).getUTCDay()]}</span>
                            <span
                                className={`mt-0.5 inline-flex h-6 min-w-6 items-center justify-center rounded-pill px-1 text-sm font-semibold ${
                                    day === today ? 'bg-primary text-on-primary' : 'text-text'
                                }`}
                            >
                                {formatDayNumber(day)}
                            </span>
                        </button>
                    ))}
                </div>

                <div
                    className="grid"
                    style={{ gridTemplateColumns: `56px repeat(${days.length}, minmax(0, 1fr))` }}
                >
                    <div className="border-r border-outline">
                        {hours.map((hour) => (
                            <div
                                key={hour}
                                className="border-b border-outline px-1.5 pt-1 text-right text-[11px] tabular-nums text-text-muted last:border-b-0"
                                style={{ height: hourHeight }}
                            >
                                {String(hour).padStart(2, '0')}.00
                            </div>
                        ))}
                    </div>

                    {days.map((day) => {
                        const laidOut = layoutDayEvents(map.get(day) ?? []);

                        return (
                            <div
                                key={day}
                                className="relative border-r border-outline last:border-r-0"
                                style={{ height: totalHeight }}
                            >
                                {hours.map((hour) => (
                                    <button
                                        key={hour}
                                        type="button"
                                        aria-label={`Tambah jadwal ${formatDateLong(day)} pukul ${String(hour).padStart(2, '0')}.00`}
                                        onClick={() => {
                                            onSelectDate(day);
                                            onCreateSlot(day, `${String(hour).padStart(2, '0')}:00`);
                                        }}
                                        className="block w-full cursor-pointer border-b border-outline hover:bg-primary-soft/50"
                                        style={{ height: hourHeight }}
                                    />
                                ))}

                                {laidOut.map(({ schedule, interval, lane, lanes }) => {
                                    const top = ((interval.startMin - startHour * 60) / 60) * hourHeight;
                                    const height = Math.max(
                                        24,
                                        ((interval.endMin - interval.startMin) / 60) * hourHeight,
                                    );
                                    const tentative = isTentativeStatus(schedule.status);

                                    return (
                                        <button
                                            key={schedule.id}
                                            type="button"
                                            onClick={() => {
                                                onSelectDate(day);
                                                onOpenSchedule(schedule.id);
                                            }}
                                            className={`absolute z-10 overflow-hidden rounded-control border-l-4 px-1.5 py-1 text-left text-[11px] leading-tight shadow-sm ${
                                                schedule.id === selectedId ? 'ring-2 ring-primary' : ''
                                            } ${jobTypeColorClass(schedule.job_type)} ${
                                                tentative ? 'border border-dashed border-outline-input' : 'border border-outline'
                                            } ${schedule.is_cancelled ? 'opacity-60 line-through' : ''}`}
                                            style={{
                                                top,
                                                height,
                                                left: `calc(${(lane / lanes) * 100}% + 2px)`,
                                                width: `calc(${100 / lanes}% - 4px)`,
                                            }}
                                            title={`${scheduleTimeLabel(schedule)} · ${schedule.client_name} · ${schedule.job_type_label}`}
                                        >
                                            <span className="flex items-center gap-1 font-semibold tabular-nums">
                                                {schedule.conflict_ids.length > 0 ? <ConflictIcon /> : null}
                                                <span className="truncate">{formatWibTime(schedule.starts_at)}</span>
                                            </span>
                                            <span className="flex items-center gap-1 truncate">
                                                <JobIcon jobType={schedule.job_type} />
                                                <span className="truncate">{schedule.client_name}</span>
                                            </span>
                                            {height >= 48 ? (
                                                <span className="block truncate text-[10px] text-text-muted">
                                                    {schedule.job_type_label}
                                                </span>
                                            ) : null}
                                            {tentative ? (
                                                <span className="block truncate text-[10px] italic">belum pasti</span>
                                            ) : null}
                                        </button>
                                    );
                                })}
                            </div>
                        );
                    })}
                </div>
            </div>
        </div>
    );
}

function AgendaRow({
    schedule,
    selected,
    onOpen,
}: {
    schedule: ScheduleRow;
    selected: boolean;
    onOpen: () => void;
}) {
    return (
        <button
            type="button"
            onClick={onOpen}
            className={`flex w-full items-stretch gap-3 rounded-card border bg-surface p-3 text-left transition-colors hover:bg-surface-muted ${
                selected ? 'border-primary ring-2 ring-primary' : 'border-outline'
            }`}
        >
            <span className={`w-1 shrink-0 rounded-pill ${jobTypeBarClass(schedule.job_type)}`} aria-hidden="true" />
            <span className="w-24 shrink-0 text-sm tabular-nums text-text">
                <span className="block font-semibold">
                    {schedule.starts_at ? formatWibTime(schedule.starts_at) : '—'}
                </span>
                <span className="block text-xs text-text-muted">
                    {schedule.starts_at && scheduleInterval(schedule)
                        ? `s.d. ${String(
                              Math.floor((scheduleInterval(schedule) as Interval).endMin / 60) % 24,
                          ).padStart(2, '0')}.${String(
                              (scheduleInterval(schedule) as Interval).endMin % 60,
                          ).padStart(2, '0')}`
                        : 'belum sepakat'}
                </span>
            </span>
            <span className="min-w-0 flex-1">
                <span className="flex flex-wrap items-center gap-1.5">
                    <span className="break-words text-sm font-semibold text-text">{schedule.client_name}</span>
                    <EventBadge schedule={schedule} />
                </span>
                <span className="mt-1 flex items-center gap-1.5 text-xs text-text-muted">
                    <JobIcon jobType={schedule.job_type} />
                    <span>{schedule.job_type_label}</span>
                    <span aria-hidden="true">·</span>
                    <span className="font-mono">{schedule.code}</span>
                </span>
                {schedule.location ? (
                    <span className="mt-1 block truncate text-xs text-text-muted">{schedule.location}</span>
                ) : null}
            </span>
        </button>
    );
}

function AgendaView({
    schedules,
    selectedId,
    onOpenSchedule,
}: CalendarViewsProps) {
    const scheduled = schedules
        .filter((schedule) => schedule.status !== 'belum_sepakat' && schedule.starts_at !== null)
        .sort((a, b) => (a.starts_at ?? '').localeCompare(b.starts_at ?? ''));
    const notAgreed = schedules.filter((schedule) => schedule.status === 'belum_sepakat');
    const grouped = new Map<string, ScheduleRow[]>();

    for (const schedule of scheduled) {
        const interval = scheduleInterval(schedule);

        if (interval === null) {
            continue;
        }

        const list = grouped.get(interval.date) ?? [];
        list.push(schedule);
        grouped.set(interval.date, list);
    }

    const dates = Array.from(grouped.keys()).sort();

    if (dates.length === 0 && notAgreed.length === 0) {
        return (
            <div className="rounded-card border border-dashed border-outline bg-surface px-6 py-10 text-center">
                <p className="text-section-title text-text">Belum ada jadwal</p>
                <p className="mt-1 text-sm text-text-muted">Klik slot kosong atau tombol Tambah jadwal untuk memulai.</p>
            </div>
        );
    }

    return (
        <div className="flex flex-col gap-5">
            {dates.map((day) => (
                <section key={day} aria-label={formatDateLong(day)}>
                    <h2 className="mb-2 text-label font-semibold text-text">{formatDateLong(day)}</h2>
                    <div className="flex flex-col gap-2">
                        {(grouped.get(day) ?? []).map((schedule) => (
                            <AgendaRow
                                key={schedule.id}
                                schedule={schedule}
                                selected={schedule.id === selectedId}
                                onOpen={() => onOpenSchedule(schedule.id)}
                            />
                        ))}
                    </div>
                </section>
            ))}

            {notAgreed.length > 0 ? (
                <section aria-label="Belum sepakat">
                    <h2 className="mb-2 text-label font-semibold text-text">Belum sepakat</h2>
                    <div className="flex flex-col gap-2">
                        {notAgreed.map((schedule) => (
                            <AgendaRow
                                key={schedule.id}
                                schedule={schedule}
                                selected={schedule.id === selectedId}
                                onOpen={() => onOpenSchedule(schedule.id)}
                            />
                        ))}
                    </div>
                </section>
            ) : null}
        </div>
    );
}

export default function CalendarViews(props: CalendarViewsProps) {
    if (props.view === 'bulan') {
        return <MonthView {...props} />;
    }

    if (props.view === 'agenda') {
        return <AgendaView {...props} />;
    }

    if (props.view === 'hari') {
        return <TimeGrid days={[props.date]} {...props} />;
    }

    const weekStart = startOfWeekMonday(props.date);
    const days = Array.from({ length: 7 }, (_, index) => addDays(weekStart, index));

    return <TimeGrid days={days} {...props} />;
}
