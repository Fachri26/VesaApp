import type { FormEvent } from 'react';
import { Link, useForm, usePage } from '@inertiajs/react';
import AppLayout from '../../Layouts/AppLayout';
import PageHeader from '../../Components/PageHeader';
import FormField from '../../Components/FormField';
import Select from '../../Components/Select';
import Button from '../../Components/Button';
import { formatJamWib, formatTanggalTabel } from '../../lib/format';
import type { PageProps } from '../../types/inertia';

interface ClientOption {
    id: number;
    name: string;
    address: string | null;
}

interface ScheduleOption {
    id: number;
    code: string;
    client_id: number;
    starts_at: string | null;
}

interface ChecklistDefault {
    bawaan: string[];
    kurang: string[];
    lebih: string[];
}

interface Props extends PageProps {
    clients: ClientOption[];
    schedules: ScheduleOption[];
    defaults: { client_id: number | null; schedule_id: number | null };
    checklistDefault: ChecklistDefault;
}

const ITEM_LABELS: Record<string, string> = {
    unit: 'Unit',
    charger: 'Charger',
};

export default function UnitCreate() {
    const { auth, nav, clients, schedules, defaults, checklistDefault } = usePage<Props>().props;

    const form = useForm({
        client_id: defaults.client_id !== null ? String(defaults.client_id) : '',
        schedule_id: defaults.schedule_id !== null ? String(defaults.schedule_id) : '',
    });

    const clientSchedules =
        form.data.client_id === ''
            ? []
            : schedules.filter((schedule) => schedule.client_id === Number(form.data.client_id));

    const submit = (event: FormEvent) => {
        event.preventDefault();
        form.post('/unit');
    };

    return (
        <AppLayout reviewCount={nav.reviewCount} currentPath="/unit" user={auth.user}>
            <div className="mb-2">
                <Link href="/unit" className="text-sm font-medium text-primary underline">
                    ← Kembali ke unit
                </Link>
            </div>
            <PageHeader
                title="Catat unit"
                description="Catat unit servis yang dibawa pulang klien. Kode unit dibuat otomatis oleh sistem."
            />

            <form onSubmit={submit} className="max-w-2xl rounded-card border border-outline bg-surface p-4 md:p-6">
                <div className="flex flex-col gap-4">
                    <FormField label="Klien" htmlFor="client_id" required error={form.errors.client_id}>
                        <Select
                            id="client_id"
                            value={form.data.client_id}
                            onChange={(event) =>
                                form.setData((current) => ({
                                    ...current,
                                    client_id: event.target.value,
                                    schedule_id: '',
                                }))
                            }
                            invalid={Boolean(form.errors.client_id)}
                        >
                            <option value="">Pilih klien</option>
                            {clients.map((client) => (
                                <option key={client.id} value={String(client.id)}>
                                    {client.name}
                                </option>
                            ))}
                        </Select>
                    </FormField>

                    <FormField
                        label="Jadwal terkait (opsional)"
                        htmlFor="schedule_id"
                        hint="Pilih jadwal milik klien yang sama bila unit berasal dari kunjungan."
                        error={form.errors.schedule_id}
                    >
                        <Select
                            id="schedule_id"
                            value={form.data.schedule_id}
                            onChange={(event) => form.setData('schedule_id', event.target.value)}
                            invalid={Boolean(form.errors.schedule_id)}
                            disabled={form.data.client_id === ''}
                        >
                            <option value="">
                                {form.data.client_id === '' ? 'Pilih klien lebih dulu' : 'Tanpa jadwal'}
                            </option>
                            {clientSchedules.map((schedule) => (
                                <option key={schedule.id} value={String(schedule.id)}>
                                    {schedule.code}
                                    {schedule.starts_at
                                        ? ` · ${formatTanggalTabel(schedule.starts_at)} ${formatJamWib(schedule.starts_at)}`
                                        : ''}
                                </option>
                            ))}
                        </Select>
                    </FormField>

                    <div>
                        <p className="text-label font-medium text-text">Checklist bawaan</p>
                        <p className="mt-1 text-xs text-text-muted">
                            Barang kurang atau lebih dapat ditambahkan setelah unit dicatat.
                        </p>
                        <div className="mt-2 flex flex-wrap gap-4">
                            {checklistDefault.bawaan.map((item) => (
                                <label
                                    key={item}
                                    className="inline-flex min-h-[44px] items-center gap-2 text-sm text-text"
                                >
                                    <input
                                        type="checkbox"
                                        checked
                                        readOnly
                                        disabled
                                        className="h-4 w-4 accent-success-fg"
                                    />
                                    <span>{ITEM_LABELS[item] ?? item}</span>
                                </label>
                            ))}
                        </div>
                    </div>

                    {form.errors.checklist ? (
                        <p role="alert" className="text-sm text-danger-fg">
                            {form.errors.checklist}
                        </p>
                    ) : null}
                </div>

                <div className="mt-6 flex flex-col-reverse gap-2 sm:flex-row sm:justify-end">
                    <Link
                        href="/unit"
                        className="inline-flex min-h-[44px] items-center justify-center rounded-pill border-[1.5px] border-primary bg-surface px-5 text-label text-primary hover:bg-accent-soft"
                    >
                        Batal
                    </Link>
                    <Button type="submit" loading={form.processing} disabled={form.processing}>
                        Simpan unit
                    </Button>
                </div>
            </form>
        </AppLayout>
    );
}
