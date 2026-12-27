import { useEffect, useId, useMemo, useRef, useState } from 'react';
import { router } from '@inertiajs/react';
import { motion } from 'motion/react';
import Button from './Button';
import FormField from './FormField';
import MoneyInput from './MoneyInput';
import Select from './Select';
import Textarea from './Textarea';
import TextInput from './TextInput';
import { EASE_OUT } from './MotionProvider';

export interface ReviewClientOption {
    id: number;
    name: string;
    contacts: { id: number; name: string; phone: string | null }[];
}

export interface ReviewCategoryOption {
    id: number;
    name: string;
    is_active: boolean;
}

export interface ReviewScheduleOption {
    id: number;
    client_id: number;
    code: string;
    starts_at: string | null;
    status: string;
}

export interface ReviewWindowOption {
    value: string;
    label: string;
    start: string;
    end: string;
    range: string;
}

export interface ScheduleEditData {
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

export interface ExpenseEditData {
    id: number;
    code: string;
    category_id: number;
    amount: number;
    spent_on: string | null;
    item_name: string | null;
    supplier: string | null;
    notes: string | null;
    status: string;
    paid_on: string | null;
    client_id: number | null;
    schedule_id: number | null;
    version: number;
}

interface EntryEditDialogProps {
    open: boolean;
    type: 'schedule' | 'expense';
    schedule?: ScheduleEditData | null;
    expense?: ExpenseEditData | null;
    clients: ReviewClientOption[];
    categories: ReviewCategoryOption[];
    schedules: ReviewScheduleOption[];
    windows: ReviewWindowOption[];
    onClose: () => void;
    onError?: (message: string) => void;
}

const JOB_TYPE_OPTIONS = [
    { value: 'laptop_komputer', label: 'Laptop / komputer' },
    { value: 'cctv', label: 'CCTV' },
    { value: 'listrik_jaringan', label: 'Listrik / jaringan' },
    { value: 'lainnya', label: 'Lainnya' },
];

export default function EntryEditDialog({
    open,
    type,
    schedule,
    expense,
    clients,
    categories,
    schedules,
    windows,
    onClose,
    onError,
}: EntryEditDialogProps) {
    const titleId = useId();
    const dialogRef = useRef<HTMLDivElement>(null);
    const [processing, setProcessing] = useState(false);
    const [errors, setErrors] = useState<Record<string, string>>({});

    const [scheduleForm, setScheduleForm] = useState({
        client_id: schedule ? String(schedule.client_id) : '',
        contact_id: schedule?.contact_id ? String(schedule.contact_id) : '',
        job_type: schedule?.job_type ?? 'laptop_komputer',
        date: schedule?.date ?? '',
        start_time: schedule?.start_time ?? '',
        duration_min: String(schedule?.duration_min ?? 60),
        time_exact: schedule?.time_exact ?? true,
        window: schedule?.window ?? 'pagi',
        location: schedule?.location ?? '',
        problem: schedule?.problem ?? '',
        status: schedule?.status === 'belum_sepakat' ? 'terjadwal' : (schedule?.status ?? 'terjadwal'),
        reminder_enabled: schedule?.reminder_enabled ?? true,
        version: schedule?.version ?? 0,
    });

    const [expenseForm, setExpenseForm] = useState({
        amount: expense ? String(expense.amount) : '',
        category_id: expense ? String(expense.category_id) : categories[0] ? String(categories[0].id) : '',
        spent_on: expense?.spent_on ?? '',
        item_name: expense?.item_name ?? '',
        supplier: expense?.supplier ?? '',
        notes: expense?.notes ?? '',
        status: expense?.status ?? 'menunggu_konfirmasi',
        paid_on: expense?.paid_on ?? '',
        client_id: expense?.client_id ? String(expense.client_id) : '',
        schedule_id: expense?.schedule_id ? String(expense.schedule_id) : '',
        version: expense?.version ?? 0,
    });

    useEffect(() => {
        if (!open) {
            setProcessing(false);
            setErrors({});
            return;
        }

        const first = dialogRef.current?.querySelector<HTMLElement>(
            'input:not([disabled]), select:not([disabled]), textarea:not([disabled]), button:not([disabled])',
        );
        first?.focus();
    }, [open]);

    useEffect(() => {
        if (!open) {
            return;
        }

        const onKeyDown = (event: KeyboardEvent) => {
            if (event.key === 'Escape' && !processing) {
                event.preventDefault();
                onClose();
                return;
            }

            if (event.key !== 'Tab' || dialogRef.current === null) {
                return;
            }

            const focusable = Array.from(
                dialogRef.current.querySelectorAll<HTMLElement>(
                    'a[href], button:not([disabled]), input:not([disabled]), select:not([disabled]), textarea:not([disabled])',
                ),
            ).filter((element) => element.tabIndex !== -1);

            if (focusable.length === 0) {
                return;
            }

            const first = focusable[0];
            const last = focusable[focusable.length - 1];

            if (event.shiftKey && document.activeElement === first) {
                event.preventDefault();
                last.focus();
            } else if (!event.shiftKey && document.activeElement === last) {
                event.preventDefault();
                first.focus();
            }
        };

        window.addEventListener('keydown', onKeyDown);

        return () => window.removeEventListener('keydown', onKeyDown);
    }, [open, processing, onClose]);

    const selectedClient = useMemo(
        () => clients.find((client) => String(client.id) === scheduleForm.client_id) ?? null,
        [clients, scheduleForm.client_id],
    );

    const availableSchedules = useMemo(
        () => schedules.filter((item) => String(item.client_id) === expenseForm.client_id),
        [schedules, expenseForm.client_id],
    );

    if (!open) {
        return null;
    }

    const originalScheduleStatus = schedule?.status ?? 'terjadwal';
    const scheduleTimeExact =
        scheduleForm.status === 'tentatif' ? false : scheduleForm.time_exact;
    const effectiveScheduleStatus =
        originalScheduleStatus === 'belum_sepakat'
            ? scheduleTimeExact
                ? 'terjadwal'
                : 'tentatif'
            : scheduleForm.status;
    const needsWindow = effectiveScheduleStatus !== 'belum_sepakat' && (!scheduleTimeExact || effectiveScheduleStatus === 'tentatif');
    const isExpensePaid = expenseForm.status === 'sudah_dibayar';
    const selectedCategory = categories.find((category) => String(category.id) === expenseForm.category_id);
    const needsItemName = selectedCategory?.name.toLowerCase() === 'sparepart';

    const finish = (nextErrors?: Record<string, string>) => {
        setProcessing(false);

        if (nextErrors && Object.keys(nextErrors).length > 0) {
            setErrors(nextErrors);
            const message = nextErrors.version ?? Object.values(nextErrors)[0];
            if (message) {
                onError?.(message);
            }
            return;
        }

        onClose();
    };

    const submitSchedule = (event: React.FormEvent) => {
        event.preventDefault();
        if (!schedule) {
            return;
        }

        setProcessing(true);
        setErrors({});

        router.put(
            `/perlu-ditinjau/schedule/${schedule.id}`,
            {
                version: scheduleForm.version,
                client_id: scheduleForm.client_id,
                contact_id: scheduleForm.contact_id === '' ? null : scheduleForm.contact_id,
                job_type: scheduleForm.job_type,
                date: scheduleForm.date,
                start_time: scheduleForm.start_time,
                duration_min: scheduleForm.duration_min,
                time_exact: scheduleTimeExact,
                window: needsWindow ? scheduleForm.window : null,
                location: scheduleForm.location,
                problem: scheduleForm.problem,
                status: effectiveScheduleStatus,
                reminder_enabled: scheduleForm.reminder_enabled,
            },
            {
                preserveScroll: true,
                onSuccess: () => finish(),
                onError: (nextErrors) => finish(nextErrors as Record<string, string>),
                onFinish: () => setProcessing(false),
            },
        );
    };

    const submitExpense = (event: React.FormEvent) => {
        event.preventDefault();
        if (!expense) {
            return;
        }

        setProcessing(true);
        setErrors({});

        router.put(
            `/perlu-ditinjau/expense/${expense.id}`,
            {
                version: expenseForm.version,
                amount: expenseForm.amount,
                category_id: expenseForm.category_id,
                spent_on: expenseForm.spent_on,
                item_name: expenseForm.item_name,
                supplier: expenseForm.supplier,
                notes: expenseForm.notes,
                status: expenseForm.status,
                paid_on: isExpensePaid ? expenseForm.paid_on : null,
                client_id: expenseForm.client_id === '' ? null : expenseForm.client_id,
                schedule_id: expenseForm.schedule_id === '' ? null : expenseForm.schedule_id,
            },
            {
                preserveScroll: true,
                onSuccess: () => finish(),
                onError: (nextErrors) => finish(nextErrors as Record<string, string>),
                onFinish: () => setProcessing(false),
            },
        );
    };

    return (
        <motion.div
            className="fixed inset-0 z-50 flex items-center justify-center bg-black/40 p-4"
            initial={{ opacity: 0 }}
            animate={{ opacity: 1 }}
            transition={{ duration: 0.15 }}
        >
            <motion.div
                ref={dialogRef}
                role="dialog"
                aria-modal="true"
                aria-labelledby={titleId}
                initial={{ opacity: 0, scale: 0.96, y: 8 }}
                animate={{ opacity: 1, scale: 1, y: 0 }}
                transition={{ type: 'spring', bounce: 0, duration: 0.28, ease: EASE_OUT }}
                className="max-h-[90vh] w-full max-w-2xl overflow-y-auto rounded-card border border-outline bg-surface p-6 shadow-sm"
                data-testid="entry-edit-dialog"
            >
                <h2 id={titleId} className="text-section-title text-text">
                    {type === 'schedule' ? `Ubah jadwal ${schedule?.code ?? ''}` : `Ubah pengeluaran ${expense?.code ?? ''}`}
                </h2>
                <p className="mt-1 text-sm text-text-muted">
                    {type === 'schedule'
                        ? 'Perubahan disimpan sebagai versi baru dengan sumber admin.'
                        : 'Periksa nominal dan tanggal sebelum menyimpan perubahan.'}
                </p>

                {Object.keys(errors).length > 0 ? (
                    <p
                        role="alert"
                        className="mt-4 rounded-card border border-danger-fg/30 bg-danger-bg px-3 py-2 text-sm text-danger-fg"
                    >
                        {errors.version ?? Object.values(errors)[0]}
                    </p>
                ) : null}

                {type === 'schedule' && schedule ? (
                    <form onSubmit={submitSchedule} className="mt-4 flex flex-col gap-4">
                        <div className="grid grid-cols-1 gap-4 sm:grid-cols-2">
                            <FormField label="Klien" htmlFor="review-client" required error={errors.client_id}>
                                <Select
                                    id="review-client"
                                    value={scheduleForm.client_id}
                                    invalid={Boolean(errors.client_id)}
                                    onChange={(event) =>
                                        setScheduleForm((current) => ({
                                            ...current,
                                            client_id: event.target.value,
                                            contact_id: '',
                                        }))
                                    }
                                >
                                    <option value="">Pilih klien</option>
                                    {clients.map((client) => (
                                        <option key={client.id} value={client.id}>
                                            {client.name}
                                        </option>
                                    ))}
                                </Select>
                            </FormField>

                            <FormField label="Kontak" htmlFor="review-contact" error={errors.contact_id}>
                                <Select
                                    id="review-contact"
                                    value={scheduleForm.contact_id}
                                    invalid={Boolean(errors.contact_id)}
                                    onChange={(event) =>
                                        setScheduleForm((current) => ({ ...current, contact_id: event.target.value }))
                                    }
                                >
                                    <option value="">Tanpa kontak</option>
                                    {(selectedClient?.contacts ?? []).map((contact) => (
                                        <option key={contact.id} value={contact.id}>
                                            {contact.name}
                                        </option>
                                    ))}
                                </Select>
                            </FormField>

                            <FormField label="Jenis pekerjaan" htmlFor="review-job-type" required error={errors.job_type}>
                                <Select
                                    id="review-job-type"
                                    value={scheduleForm.job_type}
                                    invalid={Boolean(errors.job_type)}
                                    onChange={(event) =>
                                        setScheduleForm((current) => ({ ...current, job_type: event.target.value }))
                                    }
                                >
                                    {JOB_TYPE_OPTIONS.map((option) => (
                                        <option key={option.value} value={option.value}>
                                            {option.label}
                                        </option>
                                    ))}
                                </Select>
                            </FormField>

                            {originalScheduleStatus !== 'belum_sepakat' ? (
                                <FormField label="Status" htmlFor="review-status" error={errors.status}>
                                    <Select
                                        id="review-status"
                                        value={scheduleForm.status}
                                        invalid={Boolean(errors.status)}
                                        onChange={(event) =>
                                            setScheduleForm((current) => ({ ...current, status: event.target.value }))
                                        }
                                    >
                                        <option value="menunggu_konfirmasi">Menunggu konfirmasi</option>
                                        <option value="terjadwal">Terjadwal</option>
                                        <option value="tentatif">Tentatif</option>
                                    </Select>
                                </FormField>
                            ) : null}

                            <FormField label="Tanggal" htmlFor="review-date" required error={errors.date}>
                                <TextInput
                                    id="review-date"
                                    type="date"
                                    value={scheduleForm.date}
                                    invalid={Boolean(errors.date)}
                                    onChange={(event) =>
                                        setScheduleForm((current) => ({ ...current, date: event.target.value }))
                                    }
                                />
                            </FormField>

                            <FormField label="Jam mulai" htmlFor="review-start-time" required error={errors.start_time}>
                                <TextInput
                                    id="review-start-time"
                                    type="time"
                                    value={scheduleForm.start_time}
                                    invalid={Boolean(errors.start_time)}
                                    onChange={(event) =>
                                        setScheduleForm((current) => ({ ...current, start_time: event.target.value }))
                                    }
                                />
                            </FormField>

                            <FormField label="Durasi (menit)" htmlFor="review-duration" required error={errors.duration_min}>
                                <TextInput
                                    id="review-duration"
                                    type="number"
                                    min={1}
                                    max={1440}
                                    value={scheduleForm.duration_min}
                                    invalid={Boolean(errors.duration_min)}
                                    onChange={(event) =>
                                        setScheduleForm((current) => ({ ...current, duration_min: event.target.value }))
                                    }
                                />
                            </FormField>

                            <div className="flex flex-col gap-1.5">
                                <label htmlFor="review-time-exact" className="flex min-h-[44px] items-center gap-2 text-label font-medium text-text">
                                    <input
                                        id="review-time-exact"
                                        type="checkbox"
                                        checked={scheduleTimeExact}
                                        disabled={scheduleForm.status === 'tentatif'}
                                        onChange={(event) =>
                                            setScheduleForm((current) => ({
                                                ...current,
                                                time_exact: event.target.checked,
                                            }))
                                        }
                                    />
                                    Jam pasti
                                </label>
                                {originalScheduleStatus === 'belum_sepakat' ? (
                                    <p className="text-xs text-text-muted">
                                        Status menjadi Terjadwal bila jam pasti, atau Tentatif bila memakai jendela waktu.
                                    </p>
                                ) : null}
                            </div>

                            {needsWindow ? (
                                <FormField label="Jendela waktu" htmlFor="review-window" required error={errors.window}>
                                    <Select
                                        id="review-window"
                                        value={scheduleForm.window}
                                        invalid={Boolean(errors.window)}
                                        onChange={(event) =>
                                            setScheduleForm((current) => ({ ...current, window: event.target.value }))
                                        }
                                    >
                                        {windows.map((window) => (
                                            <option key={window.value} value={window.value}>
                                                {window.label} ({window.range})
                                            </option>
                                        ))}
                                    </Select>
                                </FormField>
                            ) : null}
                        </div>

                        <FormField label="Lokasi" htmlFor="review-location" error={errors.location}>
                            <Textarea
                                id="review-location"
                                value={scheduleForm.location}
                                onChange={(event) =>
                                    setScheduleForm((current) => ({ ...current, location: event.target.value }))
                                }
                            />
                        </FormField>

                        <FormField label="Masalah / catatan" htmlFor="review-problem" error={errors.problem}>
                            <Textarea
                                id="review-problem"
                                value={scheduleForm.problem}
                                onChange={(event) =>
                                    setScheduleForm((current) => ({ ...current, problem: event.target.value }))
                                }
                            />
                        </FormField>

                        <div className="flex flex-col-reverse gap-2 sm:flex-row sm:justify-end">
                            <Button variant="secondary" onClick={onClose} disabled={processing}>
                                Batal
                            </Button>
                            <Button type="submit" loading={processing}>
                                Simpan perubahan
                            </Button>
                        </div>
                    </form>
                ) : null}

                {type === 'expense' && expense ? (
                    <form onSubmit={submitExpense} className="mt-4 flex flex-col gap-4">
                        <div className="grid grid-cols-1 gap-4 sm:grid-cols-2">
                            <FormField label="Nominal" htmlFor="review-amount" required error={errors.amount}>
                                <MoneyInput
                                    id="review-amount"
                                    value={expenseForm.amount}
                                    onChange={(digits) => setExpenseForm((current) => ({ ...current, amount: digits }))}
                                    invalid={Boolean(errors.amount)}
                                />
                            </FormField>

                            <FormField label="Kategori" htmlFor="review-category" required error={errors.category_id}>
                                <Select
                                    id="review-category"
                                    value={expenseForm.category_id}
                                    invalid={Boolean(errors.category_id)}
                                    onChange={(event) =>
                                        setExpenseForm((current) => ({ ...current, category_id: event.target.value }))
                                    }
                                >
                                    <option value="">Pilih kategori</option>
                                    {categories.map((category) => (
                                        <option key={category.id} value={category.id}>
                                            {category.name}
                                        </option>
                                    ))}
                                </Select>
                            </FormField>

                            <FormField label="Tanggal pengeluaran" htmlFor="review-spent-on" required error={errors.spent_on}>
                                <TextInput
                                    id="review-spent-on"
                                    type="date"
                                    value={expenseForm.spent_on}
                                    invalid={Boolean(errors.spent_on)}
                                    onChange={(event) =>
                                        setExpenseForm((current) => ({ ...current, spent_on: event.target.value }))
                                    }
                                />
                            </FormField>

                            <FormField label="Status" htmlFor="review-expense-status" required error={errors.status}>
                                <Select
                                    id="review-expense-status"
                                    value={expenseForm.status}
                                    invalid={Boolean(errors.status)}
                                    onChange={(event) =>
                                        setExpenseForm((current) => ({ ...current, status: event.target.value }))
                                    }
                                >
                                    <option value="menunggu_konfirmasi">Menunggu konfirmasi</option>
                                    <option value="sudah_dibayar">Sudah dibayar</option>
                                    <option value="belum_dibayar">Belum dibayar</option>
                                </Select>
                            </FormField>

                            {isExpensePaid ? (
                                <FormField label="Tanggal bayar" htmlFor="review-paid-on" error={errors.paid_on}>
                                    <TextInput
                                        id="review-paid-on"
                                        type="date"
                                        value={expenseForm.paid_on}
                                        invalid={Boolean(errors.paid_on)}
                                        onChange={(event) =>
                                            setExpenseForm((current) => ({ ...current, paid_on: event.target.value }))
                                        }
                                    />
                                </FormField>
                            ) : null}

                            <FormField
                                label="Nama barang"
                                htmlFor="review-item-name"
                                required={needsItemName}
                                error={errors.item_name}
                            >
                                <TextInput
                                    id="review-item-name"
                                    value={expenseForm.item_name}
                                    invalid={Boolean(errors.item_name)}
                                    onChange={(event) =>
                                        setExpenseForm((current) => ({ ...current, item_name: event.target.value }))
                                    }
                                />
                            </FormField>

                            <FormField label="Pemasok" htmlFor="review-supplier" error={errors.supplier}>
                                <TextInput
                                    id="review-supplier"
                                    value={expenseForm.supplier}
                                    invalid={Boolean(errors.supplier)}
                                    onChange={(event) =>
                                        setExpenseForm((current) => ({ ...current, supplier: event.target.value }))
                                    }
                                />
                            </FormField>

                            <FormField label="Klien" htmlFor="review-expense-client" error={errors.client_id}>
                                <Select
                                    id="review-expense-client"
                                    value={expenseForm.client_id}
                                    invalid={Boolean(errors.client_id)}
                                    onChange={(event) =>
                                        setExpenseForm((current) => ({
                                            ...current,
                                            client_id: event.target.value,
                                            schedule_id: '',
                                        }))
                                    }
                                >
                                    <option value="">Tanpa klien</option>
                                    {clients.map((client) => (
                                        <option key={client.id} value={client.id}>
                                            {client.name}
                                        </option>
                                    ))}
                                </Select>
                            </FormField>

                            <FormField label="Jadwal terkait" htmlFor="review-expense-schedule" error={errors.schedule_id}>
                                <Select
                                    id="review-expense-schedule"
                                    value={expenseForm.schedule_id}
                                    disabled={expenseForm.client_id === ''}
                                    invalid={Boolean(errors.schedule_id)}
                                    onChange={(event) =>
                                        setExpenseForm((current) => ({ ...current, schedule_id: event.target.value }))
                                    }
                                >
                                    <option value="">Tanpa jadwal</option>
                                    {availableSchedules.map((item) => (
                                        <option key={item.id} value={item.id}>
                                            {item.code}
                                        </option>
                                    ))}
                                </Select>
                            </FormField>
                        </div>

                        <FormField label="Catatan" htmlFor="review-expense-notes" error={errors.notes}>
                            <Textarea
                                id="review-expense-notes"
                                value={expenseForm.notes}
                                onChange={(event) =>
                                    setExpenseForm((current) => ({ ...current, notes: event.target.value }))
                                }
                            />
                        </FormField>

                        <div className="flex flex-col-reverse gap-2 sm:flex-row sm:justify-end">
                            <Button variant="secondary" onClick={onClose} disabled={processing}>
                                Batal
                            </Button>
                            <Button type="submit" loading={processing}>
                                Simpan perubahan
                            </Button>
                        </div>
                    </form>
                ) : null}
            </motion.div>
        </motion.div>
    );
}
