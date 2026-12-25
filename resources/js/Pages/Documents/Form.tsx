import { useState } from 'react';
import { Link, router, useForm, usePage } from '@inertiajs/react';
import AppLayout from '../../Layouts/AppLayout';
import PageHeader from '../../Components/PageHeader';
import FormField from '../../Components/FormField';
import TextInput from '../../Components/TextInput';
import Select from '../../Components/Select';
import Textarea from '../../Components/Textarea';
import Button from '../../Components/Button';
import MoneyInput from '../../Components/MoneyInput';
import ConfirmDialog from '../../Components/ConfirmDialog';
import ItemEditor from '../../Components/Documents/ItemEditor';
import type { ItemRow, ItemTypeOption } from '../../Components/Documents/ItemEditor';
import { nextItemRowKey, emptyItemRow } from '../../Components/Documents/ItemEditor';
import DocumentSummary from '../../Components/Documents/DocumentSummary';
import { formatTanggal } from '../../lib/format';
import type { PageProps } from '../../types/inertia';

interface DocumentItemData {
    id: number;
    type: string;
    description: string;
    qty: string;
    unit: string | null;
    unit_price: number;
    position: number;
    expense_ids?: number[];
}

interface PrefillItem {
    type: string;
    description: string;
    qty: string;
    unit: string;
    unit_price: string;
    expense_ids: number[];
}

interface PrefillData {
    client_id: number;
    schedule_id: number | null;
    items: PrefillItem[];
}

interface ServerTotals {
    subtotal: number;
    discount: number;
    tax: number;
    total: number;
    rounding_delta: number;
    lines: { amount: number }[];
}

interface DocumentFormData {
    id: number;
    type: string;
    number: string | null;
    display_number: string;
    status: string;
    client_id: number;
    contact_id: number | null;
    schedule_id: number | null;
    source_quote_id: number | null;
    subject: string | null;
    job_location: string | null;
    issued_on: string | null;
    due_on: string | null;
    work_completed_on: string | null;
    valid_until: string | null;
    estimated_days: string | null;
    payment_terms: string | null;
    warranty: string | null;
    notes: string | null;
    discount: number;
    total: number;
    version: number;
    locked: boolean;
    can_convert: boolean;
    items: DocumentItemData[];
    totals: ServerTotals;
}

interface ClientOption {
    id: number;
    name: string;
    address: string | null;
    default_due_days: number | null;
    is_active: boolean;
    contacts: { id: number; name: string }[];
}

interface ScheduleOption {
    id: number;
    client_id: number;
    code: string;
    starts_at: string | null;
    status: string;
    location: string | null;
    completed_on: string | null;
}

interface Defaults {
    issued_on: string;
    due_days: number;
    valid_days: number;
    notes: string | null;
    payment_terms: string | null;
    warranty: string | null;
}

interface Props extends PageProps {
    document: DocumentFormData | null;
    type: string;
    clients: ClientOption[];
    schedules: ScheduleOption[];
    defaults: Defaults;
    itemTypes: ItemTypeOption[];
    unitSuggestions: string[];
    itemSuggestions: string[];
    prefill?: PrefillData | null;
}

interface FormData {
    type: string;
    client_id: string;
    contact_id: string;
    schedule_id: string;
    subject: string;
    job_location: string;
    issued_on: string;
    due_on: string;
    work_completed_on: string;
    valid_until: string;
    valid_days: string;
    estimated_days: string;
    payment_terms: string;
    warranty: string;
    notes: string;
    discount: string;
    items: ItemRow[];
    version: number;
}

function addDays(date: string, days: number): string {
    if (!/^\d{4}-\d{2}-\d{2}$/.test(date)) {
        return '';
    }

    const [year, month, day] = date.split('-').map(Number);
    const base = new Date(Date.UTC(year, month - 1, day));
    base.setUTCDate(base.getUTCDate() + Math.trunc(days));

    return base.toISOString().slice(0, 10);
}

function diffDays(start: string, end: string): number {
    if (!/^\d{4}-\d{2}-\d{2}$/.test(start) || !/^\d{4}-\d{2}-\d{2}$/.test(end)) {
        return 0;
    }

    const [sy, sm, sd] = start.split('-').map(Number);
    const [ey, em, ed] = end.split('-').map(Number);
    const startMs = Date.UTC(sy, sm - 1, sd);
    const endMs = Date.UTC(ey, em - 1, ed);

    return Math.round((endMs - startMs) / 86_400_000);
}

function LockIcon() {
    return (
        <svg aria-hidden="true" viewBox="0 0 16 16" className="h-4 w-4 shrink-0" fill="currentColor">
            <path d="M5 7V5a3 3 0 0 1 6 0v2h1a1 1 0 0 1 1 1v5a1 1 0 0 1-1 1H4a1 1 0 0 1-1-1V8a1 1 0 0 1 1-1h1Zm1.5 0h3V5a1.5 1.5 0 0 0-3 0v2Z" />
        </svg>
    );
}

export default function DocumentForm() {
    const {
        auth,
        nav,
        document,
        type,
        clients,
        schedules,
        defaults,
        itemTypes,
        unitSuggestions,
        itemSuggestions,
        prefill,
    } = usePage<Props>().props;
    const editing = document !== null;
    const docType = document?.type ?? type;
    const isInvoice = docType === 'invoice';
    const locked = document?.locked ?? false;
    const canConvert = document?.can_convert ?? false;

    const initialIssuedOn = document?.issued_on ?? defaults.issued_on;
    const initialClient = document ? clients.find((client) => client.id === document.client_id) : undefined;
    const initialDueDays = initialClient?.default_due_days ?? defaults.due_days;
    const initialValidUntil =
        document?.valid_until ?? (isInvoice ? '' : addDays(initialIssuedOn, defaults.valid_days));
    const initialValidDays =
        document?.valid_until !== null && document?.valid_until !== undefined && document?.issued_on
            ? String(Math.max(0, diffDays(document.issued_on, document.valid_until)))
            : String(defaults.valid_days);

    const [dueTouched, setDueTouched] = useState(
        isInvoice && document !== null && document.due_on !== addDays(initialIssuedOn, initialDueDays),
    );
    const [validTouched, setValidTouched] = useState(
        !isInvoice &&
            document !== null &&
            document.valid_until !== addDays(initialIssuedOn, defaults.valid_days),
    );
    const [confirmOpen, setConfirmOpen] = useState(false);
    const [deleteError, setDeleteError] = useState<string | null>(null);
    const [converting, setConverting] = useState(false);
    const [convertError, setConvertError] = useState<string | null>(null);

    const initialItems: ItemRow[] = document
        ? document.items.map((item) => ({
              key: nextItemRowKey(),
              id: item.id,
              type: item.type,
              description: item.description,
              qty: item.qty,
              unit: item.unit ?? '',
              unit_price: String(item.unit_price),
              expense_ids: item.expense_ids ?? [],
          }))
        : prefill && prefill.items.length > 0
          ? prefill.items.map((item) => ({
                key: nextItemRowKey(),
                id: null,
                type: item.type,
                description: item.description,
                qty: item.qty,
                unit: item.unit,
                unit_price: item.unit_price,
                expense_ids: item.expense_ids,
            }))
          : [emptyItemRow(itemTypes[0]?.value ?? 'jasa')];

    const form = useForm<FormData>({
        type: docType,
        client_id: document ? String(document.client_id) : prefill ? String(prefill.client_id) : '',
        contact_id: document?.contact_id ? String(document.contact_id) : '',
        schedule_id: document?.schedule_id
            ? String(document.schedule_id)
            : prefill?.schedule_id
              ? String(prefill.schedule_id)
              : '',
        subject: document?.subject ?? '',
        job_location: document?.job_location ?? '',
        issued_on: initialIssuedOn,
        due_on: document?.due_on ?? (isInvoice ? addDays(initialIssuedOn, defaults.due_days) : ''),
        work_completed_on: document?.work_completed_on ?? '',
        valid_until: initialValidUntil,
        valid_days: initialValidDays,
        estimated_days: document?.estimated_days ?? '',
        payment_terms: document?.payment_terms ?? defaults.payment_terms ?? '',
        warranty: document?.warranty ?? defaults.warranty ?? '',
        notes: document?.notes ?? defaults.notes ?? '',
        discount: document ? String(document.discount) : '',
        items: initialItems,
        version: document?.version ?? 0,
    });

    const errorList = form.errors as Record<string, string | undefined>;
    const selectedClient = clients.find((client) => String(client.id) === form.data.client_id);
    const contacts = selectedClient?.contacts ?? [];
    const availableSchedules = schedules.filter((schedule) => String(schedule.client_id) === form.data.client_id);
    const dueDays = selectedClient?.default_due_days ?? defaults.due_days;
    const labels = isInvoice
        ? { title: 'Invoice', dataTitle: 'Data invoice', issued: 'Tanggal invoice' }
        : { title: 'Penawaran', dataTitle: 'Data penawaran', issued: 'Tanggal penawaran' };

    const setIssuedOn = (value: string) => {
        form.setData('issued_on', value);

        if (!value) {
            return;
        }

        if (isInvoice && !dueTouched) {
            form.setData('due_on', addDays(value, dueDays));
        }

        if (!isInvoice && !validTouched) {
            form.setData('valid_until', addDays(value, Number(form.data.valid_days) || 0));
        }
    };

    const setDueOn = (value: string) => {
        setDueTouched(true);
        form.setData('due_on', value);
    };

    const setClient = (value: string) => {
        const nextClient = clients.find((client) => String(client.id) === value);
        form.setData('client_id', value);
        form.setData('contact_id', '');
        form.setData('schedule_id', '');

        if (isInvoice && !dueTouched && form.data.issued_on) {
            form.setData('due_on', addDays(form.data.issued_on, nextClient?.default_due_days ?? defaults.due_days));
        }
    };

    const setSchedule = (value: string) => {
        const previous = schedules.find((schedule) => String(schedule.id) === form.data.schedule_id);
        const next = schedules.find((schedule) => String(schedule.id) === value);

        form.setData('schedule_id', value);

        if (next) {
            if (next.location && (form.data.job_location === '' || form.data.job_location === (previous?.location ?? ''))) {
                form.setData('job_location', next.location);
            }

            if (
                isInvoice &&
                next.completed_on &&
                (form.data.work_completed_on === '' ||
                    form.data.work_completed_on === (previous?.completed_on ?? ''))
            ) {
                form.setData('work_completed_on', next.completed_on);
            }

            return;
        }

        if (previous?.location && form.data.job_location === previous.location) {
            form.setData('job_location', '');
        }

        if (previous?.completed_on && form.data.work_completed_on === previous.completed_on) {
            form.setData('work_completed_on', '');
        }
    };

    const setValidDays = (value: string) => {
        form.setData('valid_days', value);
        setValidTouched(true);

        const days = Number(value);

        if (form.data.issued_on && value !== '' && Number.isFinite(days) && days >= 0) {
            form.setData('valid_until', addDays(form.data.issued_on, Math.trunc(days)));
        }
    };

    const setValidUntil = (value: string) => {
        form.setData('valid_until', value);
        setValidTouched(true);

        if (form.data.issued_on && value) {
            const days = diffDays(form.data.issued_on, value);

            if (days >= 0) {
                form.setData('valid_days', String(days));
            }
        }
    };

    const submit = (event: React.FormEvent) => {
        event.preventDefault();

        if (locked) {
            return;
        }

        form.transform((data) => ({
            type: docType,
            client_id: data.client_id,
            contact_id: data.contact_id,
            schedule_id: data.schedule_id === '' ? null : data.schedule_id,
            subject: data.subject,
            job_location: data.job_location,
            issued_on: data.issued_on,
            due_on: isInvoice ? data.due_on : null,
            work_completed_on: isInvoice ? data.work_completed_on : null,
            valid_until: isInvoice ? null : data.valid_until,
            estimated_days: isInvoice ? null : data.estimated_days,
            payment_terms: data.payment_terms,
            warranty: data.warranty,
            notes: data.notes,
            discount: data.discount === '' ? '0' : data.discount,
            items: data.items.map((item, index) => ({
                id: item.id,
                type: item.type,
                description: item.description,
                qty: item.qty.trim(),
                unit: item.unit.trim() === '' ? null : item.unit.trim(),
                unit_price: item.unit_price,
                position: index,
                expense_ids: item.expense_ids ?? [],
            })),
            version: data.version,
        }));

        if (editing && document) {
            form.put(`/dokumen/${document.id}`, { preserveScroll: true });
        } else {
            form.post('/dokumen', { preserveScroll: true });
        }
    };

    const confirmDelete = () => {
        if (!document) {
            return;
        }

        router.delete(`/dokumen/${document.id}`, {
            preserveScroll: true,
            onSuccess: () => setConfirmOpen(false),
            onError: (errors) => {
                setDeleteError(errors.document ?? 'Gagal menghapus draft.');
                setConfirmOpen(false);
            },
        });
    };

    const convertQuote = () => {
        if (!document) {
            return;
        }

        setConvertError(null);
        setConverting(true);

        router.post(
            `/dokumen/${document.id}/jadikan-invoice`,
            {},
            {
                onError: (errors) => {
                    setConvertError(errors.document ?? 'Gagal menjadikan penawaran sebagai invoice.');
                },
                onFinish: () => setConverting(false),
            },
        );
    };

    const tabForType = docType === 'quote' ? 'penawaran' : docType === 'receipt' ? 'kwitansi' : 'invoice';
    const heading = editing ? `${labels.title} ${document?.display_number ?? ''}` : `${labels.title} baru`;

    return (
        <AppLayout reviewCount={nav.reviewCount} currentPath="/dokumen" user={auth.user}>
            <div className="mb-3">
                <Link href={`/dokumen?tab=${tabForType}`} className="text-sm text-primary hover:underline">
                    &larr; Kembali ke dokumen
                </Link>
            </div>

            <PageHeader
                title={heading}
                description={
                    editing
                        ? locked
                            ? 'Dokumen bukan Draft terkunci. Isi tidak dapat disunting lewat form ini.'
                            : `Draft belum bernomor resmi. Versi ${document?.version ?? 1}.`
                        : 'Draft baru belum bernomor resmi. Nomor diberikan saat dokumen difinalkan.'
                }
                actions={
                    !locked ? (
                        <Button type="submit" form="document-form" loading={form.processing} disabled={form.processing}>
                            Simpan draft
                        </Button>
                    ) : undefined
                }
            />

            {errorList.document ? (
                <p role="alert" className="mb-4 rounded-card border border-danger-fg/30 bg-danger-bg px-4 py-3 text-sm text-danger-fg">
                    {errorList.document}
                </p>
            ) : null}

            {errorList.version ? (
                <div role="alert" className="mb-4 flex flex-col gap-2 rounded-card border border-danger-fg/30 bg-danger-bg px-4 py-3 text-sm text-danger-fg sm:flex-row sm:items-center sm:justify-between">
                    <span>{errorList.version}</span>
                    <Button variant="secondary" onClick={() => router.reload()}>
                        Muat ulang
                    </Button>
                </div>
            ) : null}

            {deleteError ? (
                <p role="alert" className="mb-4 rounded-card border border-danger-fg/30 bg-danger-bg px-4 py-3 text-sm text-danger-fg">
                    {deleteError}
                </p>
            ) : null}

            {convertError ? (
                <p role="alert" className="mb-4 rounded-card border border-danger-fg/30 bg-danger-bg px-4 py-3 text-sm text-danger-fg">
                    {convertError}
                </p>
            ) : null}

            {locked ? (
                <div className="mb-4 flex flex-col gap-3 rounded-card border border-outline bg-surface-muted px-4 py-3 text-sm text-text sm:flex-row sm:items-center sm:justify-between">
                    <p className="flex items-start gap-2">
                        <span className="mt-0.5 text-text-muted">
                            <LockIcon />
                        </span>
                        <span>
                            Status <strong>{document?.status}</strong>. Dokumen terkunci dan tidak dapat disunting lewat form
                            ini. Buka kunci dilakukan melalui alur khusus dengan izin.
                        </span>
                    </p>
                    <Button variant="secondary" disabled title="Alur buka kunci tersedia pada tahap berikutnya (T-048).">
                        Buka kunci
                    </Button>
                </div>
            ) : null}

            <div className="grid grid-cols-1 gap-4 lg:grid-cols-[minmax(0,1fr)_320px]">
                <div className="flex flex-col gap-4">
                    <form
                        id="document-form"
                        onSubmit={submit}
                        className="rounded-card border border-outline bg-surface p-4 md:p-6"
                    >
                        <h2 className="mb-4 text-section-title text-text">{labels.dataTitle}</h2>

                        <div className="grid grid-cols-1 gap-4 sm:grid-cols-2">
                            <FormField label="Klien" htmlFor="client_id" required error={form.errors.client_id}>
                                <Select
                                    id="client_id"
                                    value={form.data.client_id}
                                    disabled={locked}
                                    invalid={Boolean(form.errors.client_id)}
                                    onChange={(event) => setClient(event.target.value)}
                                >
                                    <option value="">Pilih klien</option>
                                    {clients.map((client) => (
                                        <option key={client.id} value={String(client.id)}>
                                            {client.name}
                                            {client.is_active ? '' : ' (nonaktif)'}
                                        </option>
                                    ))}
                                </Select>
                            </FormField>

                            <FormField label="Kontak Up." htmlFor="contact_id" required error={form.errors.contact_id}>
                                <Select
                                    id="contact_id"
                                    value={form.data.contact_id}
                                    disabled={locked || form.data.client_id === '' || contacts.length === 0}
                                    invalid={Boolean(form.errors.contact_id)}
                                    onChange={(event) => form.setData('contact_id', event.target.value)}
                                >
                                    <option value="">
                                        {form.data.client_id === ''
                                            ? 'Pilih klien terlebih dahulu'
                                            : contacts.length === 0
                                              ? 'Belum ada kontak'
                                              : 'Pilih kontak'}
                                    </option>
                                    {contacts.map((contact) => (
                                        <option key={contact.id} value={String(contact.id)}>
                                            {contact.name}
                                        </option>
                                    ))}
                                </Select>
                                {form.data.client_id !== '' && contacts.length === 0 && !locked ? (
                                    <p className="text-xs text-text-muted">
                                        Klien ini belum memiliki kontak.{' '}
                                        <Link
                                            href={`/kontak/baru?client_id=${form.data.client_id}`}
                                            className="text-primary underline"
                                        >
                                            Tambah kontak lebih dulu
                                        </Link>
                                    </p>
                                ) : null}
                            </FormField>

                            <FormField label="Jadwal terkait (opsional)" htmlFor="schedule_id" error={form.errors.schedule_id}>
                                <Select
                                    id="schedule_id"
                                    value={form.data.schedule_id}
                                    disabled={locked || form.data.client_id === ''}
                                    invalid={Boolean(form.errors.schedule_id)}
                                    onChange={(event) => setSchedule(event.target.value)}
                                >
                                    <option value="">
                                        {form.data.client_id === '' ? 'Pilih klien terlebih dahulu' : 'Tanpa jadwal'}
                                    </option>
                                    {availableSchedules.map((schedule) => (
                                        <option key={schedule.id} value={String(schedule.id)}>
                                            {schedule.code} &middot; {schedule.status}
                                            {schedule.location ? ` · ${schedule.location}` : ''}
                                        </option>
                                    ))}
                                </Select>
                            </FormField>

                            <FormField label="Perihal" htmlFor="subject" error={form.errors.subject}>
                                <TextInput
                                    id="subject"
                                    value={form.data.subject}
                                    disabled={locked}
                                    invalid={Boolean(form.errors.subject)}
                                    maxLength={2000}
                                    onChange={(event) => form.setData('subject', event.target.value)}
                                />
                            </FormField>

                            <div className="sm:col-span-2">
                                <FormField label="Lokasi pekerjaan" htmlFor="job_location" error={form.errors.job_location}>
                                    <TextInput
                                        id="job_location"
                                        value={form.data.job_location}
                                        disabled={locked}
                                        invalid={Boolean(form.errors.job_location)}
                                        maxLength={2000}
                                        onChange={(event) => form.setData('job_location', event.target.value)}
                                    />
                                </FormField>
                            </div>

                            <FormField label={labels.issued} htmlFor="issued_on" required error={form.errors.issued_on}>
                                <TextInput
                                    id="issued_on"
                                    type="date"
                                    value={form.data.issued_on}
                                    disabled={locked}
                                    invalid={Boolean(form.errors.issued_on)}
                                    onChange={(event) => setIssuedOn(event.target.value)}
                                />
                            </FormField>

                            {isInvoice ? (
                                <FormField
                                    label="Jatuh tempo"
                                    htmlFor="due_on"
                                    required
                                    error={form.errors.due_on}
                                    hint={`Default mengikuti klien atau pengaturan: ${dueDays} hari setelah tanggal invoice.`}
                                >
                                    <TextInput
                                        id="due_on"
                                        type="date"
                                        value={form.data.due_on}
                                        disabled={locked}
                                        invalid={Boolean(form.errors.due_on)}
                                        onChange={(event) => setDueOn(event.target.value)}
                                    />
                                </FormField>
                            ) : (
                                <FormField
                                    label="Berlaku sampai"
                                    htmlFor="valid_until"
                                    required
                                    error={form.errors.valid_until}
                                    hint={`Default ${defaults.valid_days} hari setelah tanggal penawaran.`}
                                >
                                    <TextInput
                                        id="valid_until"
                                        type="date"
                                        value={form.data.valid_until}
                                        disabled={locked}
                                        invalid={Boolean(form.errors.valid_until)}
                                        onChange={(event) => setValidUntil(event.target.value)}
                                    />
                                </FormField>
                            )}

                            {isInvoice ? (
                                <FormField
                                    label="Tanggal pekerjaan selesai"
                                    htmlFor="work_completed_on"
                                    required
                                    error={form.errors.work_completed_on}
                                    hint="Default mengikuti tanggal selesai jadwal bila jadwal dipilih."
                                >
                                    <TextInput
                                        id="work_completed_on"
                                        type="date"
                                        value={form.data.work_completed_on}
                                        disabled={locked}
                                        invalid={Boolean(form.errors.work_completed_on)}
                                        onChange={(event) => form.setData('work_completed_on', event.target.value)}
                                    />
                                </FormField>
                            ) : (
                                <FormField label="Masa berlaku (hari)" htmlFor="valid_days" error={errorList.valid_days}>
                                    <TextInput
                                        id="valid_days"
                                        type="number"
                                        min={0}
                                        max={3650}
                                        inputMode="numeric"
                                        value={form.data.valid_days}
                                        disabled={locked}
                                        onChange={(event) => setValidDays(event.target.value)}
                                    />
                                </FormField>
                            )}

                            {!isInvoice ? (
                                <FormField label="Estimasi waktu" htmlFor="estimated_days" error={form.errors.estimated_days}>
                                    <TextInput
                                        id="estimated_days"
                                        value={form.data.estimated_days}
                                        disabled={locked}
                                        invalid={Boolean(form.errors.estimated_days)}
                                        maxLength={2000}
                                        onChange={(event) => form.setData('estimated_days', event.target.value)}
                                    />
                                </FormField>
                            ) : null}

                            {!isInvoice ? (
                                <div className="sm:col-span-2">
                                    <FormField label="Syarat pembayaran" htmlFor="payment_terms" error={form.errors.payment_terms}>
                                        <Textarea
                                            id="payment_terms"
                                            value={form.data.payment_terms}
                                            disabled={locked}
                                            invalid={Boolean(form.errors.payment_terms)}
                                            onChange={(event) => form.setData('payment_terms', event.target.value)}
                                        />
                                    </FormField>
                                </div>
                            ) : null}

                            {!isInvoice ? (
                                <div className="sm:col-span-2">
                                    <FormField label="Garansi" htmlFor="warranty" error={form.errors.warranty}>
                                        <Textarea
                                            id="warranty"
                                            value={form.data.warranty}
                                            disabled={locked}
                                            invalid={Boolean(form.errors.warranty)}
                                            onChange={(event) => form.setData('warranty', event.target.value)}
                                        />
                                    </FormField>
                                </div>
                            ) : null}

                            <div className="sm:col-span-2">
                                <FormField label="Catatan atau syarat" htmlFor="notes" error={form.errors.notes}>
                                    <Textarea
                                        id="notes"
                                        value={form.data.notes}
                                        disabled={locked}
                                        invalid={Boolean(form.errors.notes)}
                                        onChange={(event) => form.setData('notes', event.target.value)}
                                    />
                                </FormField>
                            </div>

                            <FormField label="Diskon (Rp)" htmlFor="discount" error={form.errors.discount}>
                                <MoneyInput
                                    id="discount"
                                    value={form.data.discount}
                                    disabled={locked}
                                    invalid={Boolean(form.errors.discount)}
                                    onChange={(digits) => form.setData('discount', digits)}
                                />
                                <p className="text-xs text-text-muted">Opsional. Tidak boleh melebihi subtotal.</p>
                            </FormField>
                        </div>

                        {!locked ? (
                            <div className="mt-6 flex flex-col-reverse gap-2 sm:flex-row sm:justify-end">
                                <Link
                                    href={`/dokumen?tab=${tabForType}`}
                                    className="inline-flex min-h-[44px] items-center justify-center rounded-control border border-outline-input bg-surface px-4 text-label text-text hover:bg-surface-muted"
                                >
                                    Batal
                                </Link>
                                <Button type="submit" loading={form.processing} disabled={form.processing}>
                                    Simpan draft
                                </Button>
                            </div>
                        ) : null}
                    </form>

                    <ItemEditor
                        items={form.data.items}
                        onChange={(items) => form.setData('items', items)}
                        itemTypes={itemTypes}
                        unitSuggestions={unitSuggestions}
                        itemSuggestions={itemSuggestions}
                        errors={errorList}
                        disabled={locked}
                    />
                </div>

                <aside className="flex flex-col gap-4">
                    <DocumentSummary
                        items={form.data.items.map((item) => ({ qty: item.qty, unit_price: item.unit_price }))}
                        discount={form.data.discount}
                        serverSummary={document?.totals ?? null}
                        actions={
                            <>
                                {!locked && editing && document ? (
                                    <Button variant="danger" onClick={() => setConfirmOpen(true)}>
                                        Hapus draft
                                    </Button>
                                ) : null}

                                {!locked && editing && document && canConvert ? (
                                    <Button onClick={convertQuote} loading={converting} disabled={converting}>
                                        Jadikan invoice
                                    </Button>
                                ) : null}

                                {locked && canConvert && document ? (
                                    <Button onClick={convertQuote} loading={converting} disabled={converting}>
                                        Jadikan invoice
                                    </Button>
                                ) : null}

                                {locked ? (
                                    <Button
                                        variant="secondary"
                                        disabled
                                        title="Alur buka kunci tersedia pada tahap berikutnya (T-048)."
                                    >
                                        Buka kunci
                                    </Button>
                                ) : null}
                            </>
                        }
                    />

                    <section className="rounded-card border border-outline bg-surface p-4">
                        <h2 className="mb-2 text-label font-semibold text-text">Setelah disimpan</h2>
                        <p className="text-sm text-text-muted">
                            {editing
                                ? locked
                                    ? 'Dokumen berstatus final tersimpan dengan nomor resmi dan terkunci.'
                                    : `Draft diperbarui. Terakhir disimpan untuk status ${document?.status}.`
                                : 'Draft tersimpan tanpa nomor resmi. Nomor dokumen diberikan saat Finalkan.'}
                        </p>
                        {document?.issued_on ? (
                            <p className="mt-2 text-xs text-text-muted">Tanggal dokumen: {formatTanggal(document.issued_on)}</p>
                        ) : null}
                    </section>
                </aside>
            </div>

            {editing && document && !locked ? (
                <ConfirmDialog
                    open={confirmOpen}
                    title="Hapus draft?"
                    description="Draft beserta seluruh itemnya akan dihapus permanen dan dicatat di audit."
                    confirmLabel="Hapus draft"
                    variant="danger"
                    onConfirm={confirmDelete}
                    onCancel={() => setConfirmOpen(false)}
                />
            ) : null}
        </AppLayout>
    );
}
