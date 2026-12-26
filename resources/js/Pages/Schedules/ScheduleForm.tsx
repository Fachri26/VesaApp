import { useMemo, useRef, useState } from 'react';
import { Link, router, useForm, usePage } from '@inertiajs/react';
import AppLayout from '../../Layouts/AppLayout';
import PageHeader from '../../Components/PageHeader';
import FormField from '../../Components/FormField';
import TextInput from '../../Components/TextInput';
import Select from '../../Components/Select';
import Textarea from '../../Components/Textarea';
import Button from '../../Components/Button';
import ConfirmDialog from '../../Components/ConfirmDialog';
import {
    JOB_TYPE_OPTIONS,
    STATUS_OPTIONS,
    candidateInterval,
    clientMessage,
    findConflicts,
    formatDateLong,
    scheduleTimeLabel,
    suggestSlots,
} from '../../Components/Calendar/schedule';
import type { ClientOption, PreviewSchedule, WindowOption } from '../../Components/Calendar/schedule';
import type { PageProps } from '../../types/inertia';

interface ScheduleFormData {
    id: number;
    code: string;
    client_id: number;
    contact_id: number | null;
    job_type: string;
    date: string;
    start_time: string;
    duration_min: number;
    time_exact: boolean;
    window: string | null;
    location: string | null;
    problem: string | null;
    status: string;
    reminder_enabled: boolean;
    version: number;
}

interface Defaults {
    date: string;
    start_time: string;
    duration_min: number;
    status: string;
    time_exact: boolean;
    reminder_enabled: boolean;
}

interface Props extends PageProps {
    schedule: ScheduleFormData | null;
    clients: ClientOption[];
    windows: WindowOption[];
    defaults: Defaults;
    conflictOption: string;
    schedules: PreviewSchedule[];
}

export default function ScheduleForm() {
    const page = usePage<Props>();
    const { auth, nav, schedule, clients, windows, defaults, conflictOption, schedules } = page.props;
    const editing = schedule !== null;
    const startTimeRef = useRef<HTMLInputElement>(null);
    const [confirmOpen, setConfirmOpen] = useState(false);
    const [serverConflict, setServerConflict] = useState<string | null>(null);
    const [versionError, setVersionError] = useState<string | null>(null);
    const [copied, setCopied] = useState(false);

    const form = useForm({
        client_id: schedule ? String(schedule.client_id) : '',
        contact_id: schedule?.contact_id ? String(schedule.contact_id) : '',
        job_type: schedule?.job_type ?? 'laptop_komputer',
        date: schedule?.date ?? defaults.date,
        start_time: schedule?.start_time ?? defaults.start_time,
        duration_min: String(schedule?.duration_min ?? defaults.duration_min ?? 60),
        time_exact: schedule?.time_exact ?? defaults.time_exact ?? true,
        window: schedule?.window ?? 'pagi',
        location: schedule?.location ?? '',
        problem: schedule?.problem ?? '',
        status: schedule?.status ?? defaults.status ?? 'terjadwal',
        reminder_enabled: schedule?.reminder_enabled ?? defaults.reminder_enabled ?? true,
        version: schedule?.version ?? 0,
    });

    const errors = form.errors as Record<string, string | undefined>;
    const selectedClient = clients.find((client) => String(client.id) === form.data.client_id) ?? null;
    const contacts = selectedClient?.contacts ?? [];
    const isNotAgreed = form.data.status === 'belum_sepakat';
    const isTentative = form.data.status === 'tentatif';
    const timeExact = form.data.time_exact && !isTentative && !isNotAgreed;

    const candidate = useMemo(
        () =>
            candidateInterval({
                date: form.data.date,
                start_time: form.data.start_time,
                duration_min: form.data.duration_min,
                time_exact: form.data.time_exact,
                window: form.data.window,
                status: form.data.status,
                windows,
            }),
        [form.data.date, form.data.start_time, form.data.duration_min, form.data.time_exact, form.data.window, form.data.status, windows],
    );

    const conflicts = useMemo(
        () => findConflicts(candidate, schedules, schedule?.id ?? null),
        [candidate, schedules, schedule?.id],
    );

    const suggestions = useMemo(
        () =>
            suggestSlots(
                {
                    date: form.data.date,
                    start_time: form.data.start_time,
                    duration_min: form.data.duration_min,
                    windows,
                },
                schedules,
                schedule?.id ?? null,
            ),
        [form.data.date, form.data.start_time, form.data.duration_min, schedules, schedule?.id, windows],
    );

    const message = clientMessage({
        code: schedule?.code ?? 'J-…',
        clientName: selectedClient?.name ?? '',
        date: form.data.date,
        start_time: form.data.start_time,
        duration_min: form.data.duration_min,
        time_exact: form.data.time_exact,
        window: form.data.window,
        windows,
        job_type: form.data.job_type,
        location: form.data.location,
        clientAddress: selectedClient?.address,
        status: form.data.status,
    });

    const submit = (confirmOverlap: boolean) => {
        setServerConflict(null);
        setVersionError(null);

        form.transform((data) => ({ ...data, confirm_overlap: confirmOverlap }));

        if (editing && schedule) {
            form.put(`/jadwal/${schedule.id}`, {
                preserveScroll: true,
                onError: (nextErrors) => {
                    if (nextErrors.version) {
                        setVersionError(nextErrors.version);
                    }

                    if (nextErrors.conflict) {
                        setServerConflict(nextErrors.conflict);
                    }
                },
            });

            return;
        }

        form.post('/jadwal', {
            preserveScroll: true,
            onError: (nextErrors) => {
                if (nextErrors.conflict) {
                    setServerConflict(nextErrors.conflict);
                }
            },
        });
    };

    const handleSubmit = (event: React.FormEvent) => {
        event.preventDefault();

        if (conflicts.length > 0 && conflictOption === 'C') {
            setServerConflict(
                'Jadwal bentrok dengan jadwal lain. Pilih waktu lain atau tekan "Tetap simpan" untuk menyimpan.',
            );
            return;
        }

        if (conflicts.length > 0 && conflictOption === 'B') {
            setConfirmOpen(true);
            return;
        }

        submit(false);
    };

    const copyMessage = async () => {
        try {
            if (typeof navigator !== 'undefined' && navigator.clipboard?.writeText) {
                await navigator.clipboard.writeText(message);
                setCopied(true);
            }
        } catch {
            setCopied(false);
        }
    };

    return (
        <AppLayout reviewCount={nav.reviewCount} currentPath="/jadwal" user={auth.user}>
            <div className="mb-3">
                <Link href="/jadwal" className="text-sm text-primary hover:underline">
                    ← Kembali ke jadwal
                </Link>
            </div>

            <PageHeader
                title={editing && schedule ? `Ubah jadwal ${schedule.code}` : 'Tambah jadwal'}
                description="Isi detail jadwal. Peringatan bentrok muncul otomatis bila waktunya bertabrakan."
            />

            {versionError ? (
                <div
                    role="alert"
                    className="mb-4 flex flex-col gap-2 rounded-card border border-danger-fg/30 bg-danger-bg px-4 py-3 text-sm text-danger-fg sm:flex-row sm:items-center sm:justify-between"
                >
                    <span>{versionError}</span>
                    <Button variant="secondary" onClick={() => router.reload()}>
                        Muat ulang data terbaru
                    </Button>
                </div>
            ) : null}

            <div className="grid grid-cols-1 gap-4 lg:grid-cols-[minmax(0,1fr)_320px]">
                <form onSubmit={handleSubmit} className="rounded-card border border-outline bg-surface p-4 md:p-6">
                    <h2 className="mb-4 text-section-title text-text">Rincian jadwal</h2>

                    <div className="grid grid-cols-1 gap-4 sm:grid-cols-2">
                        <FormField label="Klien" htmlFor="client_id" required error={errors.client_id}>
                            <Select
                                id="client_id"
                                value={form.data.client_id}
                                onChange={(event) => {
                                    form.setData((data) => ({
                                        ...data,
                                        client_id: event.target.value,
                                        contact_id: '',
                                    }));
                                }}
                                invalid={Boolean(errors.client_id)}
                            >
                                <option value="">Pilih klien</option>
                                {clients.map((client) => (
                                    <option key={client.id} value={String(client.id)}>
                                        {client.name}
                                    </option>
                                ))}
                            </Select>
                        </FormField>

                        <FormField label="Jenis pekerjaan" htmlFor="job_type" required error={errors.job_type}>
                            <Select
                                id="job_type"
                                value={form.data.job_type}
                                onChange={(event) => form.setData('job_type', event.target.value)}
                                invalid={Boolean(errors.job_type)}
                            >
                                {JOB_TYPE_OPTIONS.map((option) => (
                                    <option key={option.value} value={option.value}>
                                        {option.label}
                                    </option>
                                ))}
                            </Select>
                        </FormField>

                        <FormField
                            label="Kontak"
                            htmlFor="contact_id"
                            error={errors.contact_id}
                            hint="Opsional. Pilih kontak milik klien."
                        >
                            <Select
                                id="contact_id"
                                value={form.data.contact_id}
                                onChange={(event) => form.setData('contact_id', event.target.value)}
                                disabled={contacts.length === 0}
                                invalid={Boolean(errors.contact_id)}
                            >
                                <option value="">
                                    {contacts.length === 0 ? 'Tidak ada kontak' : 'Tanpa kontak'}
                                </option>
                                {contacts.map((contact) => (
                                    <option key={contact.id} value={String(contact.id)}>
                                        {contact.name}
                                        {contact.phone ? ` · ${contact.phone}` : ''}
                                    </option>
                                ))}
                            </Select>
                        </FormField>

                        <FormField
                            label="Alamat"
                            htmlFor="location"
                            error={errors.location}
                            hint={
                                selectedClient?.address
                                    ? `Kosongkan untuk memakai alamat klien: ${selectedClient.address}`
                                    : 'Kosongkan untuk memakai alamat klien.'
                            }
                        >
                            <TextInput
                                id="location"
                                value={form.data.location}
                                onChange={(event) => form.setData('location', event.target.value)}
                                invalid={Boolean(errors.location)}
                                placeholder={selectedClient?.address ?? ''}
                            />
                        </FormField>

                        <FormField label="Tanggal" htmlFor="date" required error={errors.date}>
                            <TextInput
                                id="date"
                                type="date"
                                value={form.data.date}
                                onChange={(event) => form.setData('date', event.target.value)}
                                invalid={Boolean(errors.date)}
                                disabled={isNotAgreed}
                            />
                        </FormField>

                        <FormField label="Jam mulai" htmlFor="start_time" required error={errors.start_time}>
                            <TextInput
                                ref={startTimeRef}
                                id="start_time"
                                type="time"
                                value={form.data.start_time}
                                onChange={(event) => form.setData('start_time', event.target.value)}
                                invalid={Boolean(errors.start_time)}
                                disabled={isNotAgreed || !timeExact}
                            />
                        </FormField>

                        <FormField label="Durasi (menit)" htmlFor="duration_min" required error={errors.duration_min}>
                            <TextInput
                                id="duration_min"
                                type="number"
                                min={1}
                                max={1440}
                                value={form.data.duration_min}
                                onChange={(event) => form.setData('duration_min', event.target.value)}
                                invalid={Boolean(errors.duration_min)}
                                disabled={isNotAgreed}
                            />
                        </FormField>

                        <FormField label="Status jadwal" htmlFor="status" required error={errors.status}>
                            <Select
                                id="status"
                                value={form.data.status}
                                onChange={(event) => {
                                    const value = event.target.value;
                                    form.setData((data) => ({
                                        ...data,
                                        status: value,
                                        time_exact: value === 'tentatif' || value === 'belum_sepakat' ? false : data.time_exact,
                                    }));
                                }}
                                invalid={Boolean(errors.status)}
                            >
                                {STATUS_OPTIONS.map((option) => (
                                    <option key={option.value} value={option.value}>
                                        {option.label}
                                    </option>
                                ))}
                            </Select>
                            <p className="text-xs text-text-muted">Pilih Tentatif bila waktunya belum pasti.</p>
                        </FormField>

                        <div className="sm:col-span-2">
                            <fieldset>
                                <legend className="mb-1.5 text-label font-medium text-text">Waktu pasti?</legend>
                                <div className="flex flex-wrap gap-2" role="radiogroup" aria-label="Waktu pasti?">
                                    <label className="inline-flex min-h-[44px] cursor-pointer items-center gap-2 rounded-control border border-outline-input px-3 text-sm text-text">
                                        <input
                                            type="radio"
                                            name="time_exact"
                                            checked={timeExact}
                                            disabled={isNotAgreed}
                                            onChange={() => form.setData('time_exact', true)}
                                        />
                                        Ya, jam pasti
                                    </label>
                                    <label className="inline-flex min-h-[44px] cursor-pointer items-center gap-2 rounded-control border border-outline-input px-3 text-sm text-text">
                                        <input
                                            type="radio"
                                            name="time_exact"
                                            checked={!timeExact}
                                            disabled={isNotAgreed}
                                            onChange={() => form.setData('time_exact', false)}
                                        />
                                        Tidak, pilih jendela waktu
                                    </label>
                                </div>
                            </fieldset>
                        </div>

                        {!timeExact && !isNotAgreed ? (
                            <FormField label="Jendela waktu" htmlFor="window" required error={errors.window}>
                                <Select
                                    id="window"
                                    value={form.data.window}
                                    onChange={(event) => form.setData('window', event.target.value)}
                                    invalid={Boolean(errors.window)}
                                >
                                    {windows.map((option) => (
                                        <option key={option.value} value={option.value}>
                                            {option.label} · {option.range}
                                        </option>
                                    ))}
                                </Select>
                            </FormField>
                        ) : null}

                        <div className="sm:col-span-2">
                            <label className="flex min-h-[44px] cursor-pointer items-center gap-3 text-sm text-text">
                                <input
                                    type="checkbox"
                                    checked={form.data.reminder_enabled}
                                    onChange={(event) => form.setData('reminder_enabled', event.target.checked)}
                                    className="h-4 w-4"
                                />
                                <span>
                                    <span className="block font-medium">Pengingat</span>
                                    <span className="block text-xs text-text-muted">
                                        Kirim pengingat 30 menit sebelum jadwal
                                    </span>
                                </span>
                            </label>
                        </div>

                        <div className="sm:col-span-2">
                            <FormField label="Catatan" htmlFor="problem" error={errors.problem}>
                                <Textarea
                                    id="problem"
                                    value={form.data.problem}
                                    onChange={(event) => form.setData('problem', event.target.value)}
                                    invalid={Boolean(errors.problem)}
                                />
                            </FormField>
                        </div>
                    </div>

                    <div className="mt-6 flex flex-col-reverse gap-2 sm:flex-row sm:justify-end">
                        <Link
                            href="/jadwal"
                            className="inline-flex min-h-[44px] items-center justify-center rounded-control border border-outline-input bg-surface px-4 text-label text-text hover:bg-surface-muted"
                        >
                            Batal
                        </Link>
                        <Button type="submit" loading={form.processing} disabled={form.processing}>
                            Simpan jadwal
                        </Button>
                    </div>
                </form>

                <aside className="flex flex-col gap-4">
                    {conflicts.length > 0 || serverConflict ? (
                        <section
                            aria-label="Peringatan bentrok"
                            className="rounded-card border border-danger-fg/30 bg-danger-bg p-4 text-danger-fg"
                        >
                            <h2 className="text-label font-semibold">
                                Bentrok dengan {conflicts.length || 1} jadwal
                            </h2>
                            {conflicts.length > 0 ? (
                                <ul className="mt-2 flex flex-col gap-2 text-sm">
                                    {conflicts.map((item) => (
                                        <li key={item.id} className="rounded-control bg-surface/70 p-2 text-text">
                                            <span className="block font-semibold">
                                                {item.code} · {item.client_name}
                                            </span>
                                            <span className="block text-xs text-text-muted">
                                                {formatDateLong(
                                                    item.starts_at
                                                        ? new Date(
                                                              new Date(item.starts_at).getTime() + 7 * 60 * 60 * 1000,
                                                          )
                                                              .toISOString()
                                                              .slice(0, 10)
                                                        : form.data.date,
                                                )}{' '}
                                                · {scheduleTimeLabel(item)} · {item.job_type_label}
                                            </span>
                                        </li>
                                    ))}
                                </ul>
                            ) : null}
                            {serverConflict ? <p className="mt-2 text-sm">{serverConflict}</p> : null}
                            <p className="mt-2 text-xs">
                                {conflictOption === 'A'
                                    ? 'Jadwal tetap dapat disimpan; peringatan akan dicatat.'
                                    : 'Pilih waktu lain, atau tetap simpan jadwal ini.'}
                            </p>
                            <div className="mt-3 flex flex-col gap-2">
                                <button
                                    type="button"
                                    onClick={() => startTimeRef.current?.focus()}
                                    className="inline-flex min-h-[44px] items-center justify-center rounded-control border border-outline-input bg-surface px-3 text-label text-text hover:bg-surface-muted"
                                >
                                    Pilih waktu lain
                                </button>
                                <button
                                    type="button"
                                    onClick={() => {
                                        if (conflictOption === 'B') {
                                            setConfirmOpen(true);
                                            return;
                                        }

                                        submit(true);
                                    }}
                                    disabled={form.processing}
                                    className="inline-flex min-h-[44px] items-center justify-center rounded-control bg-primary px-3 text-label text-on-primary hover:bg-primary-hover disabled:opacity-60"
                                >
                                    Tetap simpan
                                </button>
                            </div>
                        </section>
                    ) : null}

                    {suggestions.length > 0 ? (
                        <section aria-label="Saran waktu terdekat" className="rounded-card border border-outline bg-surface p-4">
                            <h2 className="mb-2 text-label font-semibold text-text">Saran waktu terdekat</h2>
                            <ul className="flex flex-col gap-2">
                                {suggestions.map((suggestion) => (
                                    <li key={`${suggestion.date}-${suggestion.start_time}`}>
                                        <button
                                            type="button"
                                            onClick={() => {
                                                form.setData((data) => ({
                                                    ...data,
                                                    date: suggestion.date,
                                                    start_time: suggestion.start_time,
                                                }));
                                            }}
                                            className="flex w-full min-h-[44px] items-center justify-between rounded-control border border-outline-input px-3 text-left text-sm text-text hover:bg-surface-muted"
                                        >
                                            <span>{suggestion.label}</span>
                                            <span className="text-xs text-primary">Pilih</span>
                                        </button>
                                    </li>
                                ))}
                            </ul>
                        </section>
                    ) : null}

                    <section aria-label="Pesan ke klien" className="rounded-card border border-outline bg-surface p-4">
                        <h2 className="mb-2 text-label font-semibold text-text">Pesan ke klien</h2>
                        <Textarea
                            readOnly
                            aria-label="Pratinjau pesan ke klien"
                            value={message}
                            rows={8}
                            className="text-xs"
                        />
                        <p className="mt-2 text-xs text-text-muted">
                            Pratinjau pesan untuk disalin dan dikirim manual ke klien.
                        </p>
                        <Button variant="secondary" className="mt-2 w-full" onClick={copyMessage}>
                            {copied ? 'Pesan disalin' : 'Salin pesan'}
                        </Button>
                    </section>
                </aside>
            </div>

            <ConfirmDialog
                open={confirmOpen}
                title="Jadwal bentrok dengan jadwal lain"
                description={`Waktu yang dipilih bertabrakan dengan ${conflicts
                    .map((item) => `${item.code} (${item.client_name})`)
                    .join(', ')}. Pilih waktu lain atau tetap simpan.`}
                confirmLabel="Tetap simpan"
                cancelLabel="Pilih waktu lain"
                processing={form.processing}
                onConfirm={() => {
                    setConfirmOpen(false);
                    submit(true);
                }}
                onCancel={() => {
                    setConfirmOpen(false);
                    startTimeRef.current?.focus();
                }}
            />
        </AppLayout>
    );
}
