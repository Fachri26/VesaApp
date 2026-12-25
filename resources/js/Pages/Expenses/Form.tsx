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
import type { PageProps } from '../../types/inertia';

interface ExpenseFormData {
    id: number;
    code: string;
    amount: number;
    category_id: number;
    spent_on: string | null;
    item_name: string | null;
    supplier: string | null;
    notes: string | null;
    status: string;
    paid_on: string | null;
    client_id: number | null;
    schedule_id: number | null;
    version: number;
    document_item_id: number | null;
    locked: boolean;
    document_status: string | null;
}

interface CategoryOption {
    id: number;
    name: string;
    is_active: boolean;
}

interface ClientOption {
    id: number;
    name: string;
}

interface ScheduleOption {
    id: number;
    client_id: number;
    code: string;
    starts_at: string | null;
    status: string;
}

interface Props extends PageProps {
    expense: ExpenseFormData | null;
    categories: CategoryOption[];
    clients: ClientOption[];
    schedules: ScheduleOption[];
    defaults: { spent_on: string; paid_on: string };
}

export default function ExpenseForm() {
    const { auth, nav, expense, categories, clients, schedules, defaults } = usePage<Props>().props;
    const editing = expense !== null;
    const locked = expense?.locked ?? false;
    const [confirmOpen, setConfirmOpen] = useState(false);
    const [deleteError, setDeleteError] = useState<string | null>(null);
    const [versionError, setVersionError] = useState<string | null>(null);

    const form = useForm({
        amount: expense ? String(expense.amount) : '',
        category_id: expense ? String(expense.category_id) : categories[0] ? String(categories[0].id) : '',
        spent_on: expense?.spent_on ?? defaults.spent_on,
        item_name: expense?.item_name ?? '',
        supplier: expense?.supplier ?? '',
        notes: expense?.notes ?? '',
        status: expense?.status ?? 'sudah_dibayar',
        paid_on: expense?.paid_on ?? defaults.paid_on,
        client_id: expense?.client_id ? String(expense.client_id) : '',
        schedule_id: expense?.schedule_id ? String(expense.schedule_id) : '',
        version: expense?.version ?? 0,
    });

    const selectedCategory = categories.find((category) => String(category.id) === form.data.category_id);
    const needsItemName = selectedCategory?.name.toLowerCase() === 'sparepart';
    const availableSchedules = schedules.filter((schedule) => String(schedule.client_id) === form.data.client_id);
    const errorList = form.errors as Record<string, string | undefined>;

    const submit = (event: React.FormEvent) => {
        event.preventDefault();
        setVersionError(null);

        if (editing) {
            form.put(`/pengeluaran/${expense.id}`, {
                preserveScroll: true,
                onError: (errors) => {
                    if (errors.version) {
                        setVersionError(errors.version);
                    }
                },
            });
        } else {
            form.post('/pengeluaran', { preserveScroll: true });
        }
    };

    const confirmDelete = (reason: string) => {
        if (!expense) {
            return;
        }

        router.delete(`/pengeluaran/${expense.id}`, {
            data: reason.trim() === '' ? {} : { reason: reason.trim() },
            preserveScroll: true,
            onSuccess: () => setConfirmOpen(false),
            onError: (errors) => {
                setDeleteError(errors.reason ?? 'Gagal menghapus pengeluaran.');
                setConfirmOpen(false);
            },
        });
    };

    return (
        <AppLayout reviewCount={nav.reviewCount} currentPath="/pengeluaran" user={auth.user}>
            <div className="mb-3">
                <Link href="/pengeluaran" className="text-sm text-primary hover:underline">
                    ← Kembali ke pengeluaran
                </Link>
            </div>

            <PageHeader
                title={editing ? `Ubah pengeluaran ${expense.code}` : 'Catat pengeluaran'}
                description="Isi data pengeluaran. Kolom bertanda * wajib diisi."
            />

            {versionError ? (
                <p role="alert" className="mb-4 rounded-card border border-danger-fg/30 bg-danger-bg px-4 py-3 text-sm text-danger-fg">
                    {versionError}
                </p>
            ) : null}

            {locked ? (
                <p className="mb-4 rounded-card border border-outline bg-surface-muted px-4 py-3 text-sm text-text">
                    Pengeluaran ini tertaut ke dokumen berstatus {expense?.document_status ?? 'final'}. Nominal tidak
                    dapat diubah dan tautan dokumen dipertahankan. Gunakan tombol Batalkan dengan alasan.
                </p>
            ) : null}

            {deleteError ? (
                <p role="alert" className="mb-4 rounded-card border border-danger-fg/30 bg-danger-bg px-4 py-3 text-sm text-danger-fg">
                    {deleteError}
                </p>
            ) : null}

            <div className="grid grid-cols-1 gap-4 lg:grid-cols-[minmax(0,1fr)_320px]">
                <form onSubmit={submit} className="rounded-card border border-outline bg-surface p-4 md:p-6">
                    <h2 className="mb-4 text-section-title text-text">Rincian pengeluaran</h2>

                    <div className="grid grid-cols-1 gap-4 sm:grid-cols-2">
                        <FormField label="Nominal" htmlFor="amount" required error={form.errors.amount}>
                            <MoneyInput
                                id="amount"
                                value={form.data.amount}
                                onChange={(digits) => form.setData('amount', digits)}
                                invalid={Boolean(form.errors.amount)}
                                disabled={locked}
                                describedBy={form.errors.amount ? 'amount-error' : undefined}
                            />
                            <p className="text-xs text-text-muted">Tulis angka tanpa titik. Awalan Rp ditambahkan otomatis.</p>
                        </FormField>

                        <FormField label="Tanggal" htmlFor="spent_on" required error={form.errors.spent_on}>
                            <TextInput
                                id="spent_on"
                                type="date"
                                value={form.data.spent_on}
                                onChange={(event) => form.setData('spent_on', event.target.value)}
                                invalid={Boolean(form.errors.spent_on)}
                            />
                        </FormField>

                        <FormField label="Kategori" htmlFor="category_id" required error={form.errors.category_id}>
                            <Select
                                id="category_id"
                                value={form.data.category_id}
                                onChange={(event) => form.setData('category_id', event.target.value)}
                                invalid={Boolean(form.errors.category_id)}
                            >
                                <option value="">Pilih kategori</option>
                                {categories.map((category) => (
                                    <option key={category.id} value={String(category.id)}>
                                        {category.name}
                                        {category.is_active ? '' : ' (nonaktif)'}
                                    </option>
                                ))}
                            </Select>
                        </FormField>

                        <FormField label="Status bayar" htmlFor="status" required error={form.errors.status}>
                            <Select
                                id="status"
                                value={form.data.status}
                                onChange={(event) => {
                                    const value = event.target.value;
                                    form.setData('status', value);

                                    if (value === 'belum_dibayar') {
                                        form.setData('paid_on', '');
                                    } else if (form.data.paid_on === '') {
                                        form.setData('paid_on', defaults.paid_on);
                                    }
                                }}
                                invalid={Boolean(form.errors.status)}
                            >
                                <option value="sudah_dibayar">Sudah dibayar</option>
                                <option value="belum_dibayar">Belum dibayar (utang pemasok)</option>
                            </Select>
                        </FormField>

                        <div className="sm:col-span-2">
                            <FormField
                                label="Nama barang atau jasa"
                                htmlFor="item_name"
                                required={needsItemName}
                                error={form.errors.item_name}
                                hint={needsItemName ? 'Wajib diisi untuk kategori sparepart.' : undefined}
                            >
                                <TextInput
                                    id="item_name"
                                    value={form.data.item_name}
                                    onChange={(event) => form.setData('item_name', event.target.value)}
                                    invalid={Boolean(form.errors.item_name)}
                                    maxLength={2000}
                                />
                            </FormField>
                        </div>

                        <FormField label="Pemasok" htmlFor="supplier" error={form.errors.supplier}>
                            <TextInput
                                id="supplier"
                                value={form.data.supplier}
                                onChange={(event) => form.setData('supplier', event.target.value)}
                                invalid={Boolean(form.errors.supplier)}
                                maxLength={2000}
                            />
                        </FormField>

                        {form.data.status === 'sudah_dibayar' ? (
                            <FormField
                                label="Tanggal bayar"
                                htmlFor="paid_on"
                                error={form.errors.paid_on}
                                hint="Kosongkan untuk memakai tanggal hari ini (WIB)."
                            >
                                <TextInput
                                    id="paid_on"
                                    type="date"
                                    value={form.data.paid_on}
                                    onChange={(event) => form.setData('paid_on', event.target.value)}
                                    invalid={Boolean(form.errors.paid_on)}
                                />
                            </FormField>
                        ) : null}

                        <FormField label="Klien (opsional)" htmlFor="client_id" error={form.errors.client_id}>
                            <Select
                                id="client_id"
                                value={form.data.client_id}
                                onChange={(event) => {
                                    form.setData('client_id', event.target.value);
                                    form.setData('schedule_id', '');
                                }}
                                invalid={Boolean(form.errors.client_id)}
                                disabled={locked}
                            >
                                <option value="">Tanpa klien</option>
                                {clients.map((client) => (
                                    <option key={client.id} value={String(client.id)}>
                                        {client.name}
                                    </option>
                                ))}
                            </Select>
                        </FormField>

                        <FormField label="Jadwal (opsional)" htmlFor="schedule_id" error={form.errors.schedule_id}>
                            <Select
                                id="schedule_id"
                                value={form.data.schedule_id}
                                onChange={(event) => form.setData('schedule_id', event.target.value)}
                                invalid={Boolean(form.errors.schedule_id)}
                                disabled={locked || form.data.client_id === ''}
                            >
                                <option value="">
                                    {form.data.client_id === '' ? 'Pilih klien terlebih dahulu' : 'Tanpa jadwal'}
                                </option>
                                {availableSchedules.map((schedule) => (
                                    <option key={schedule.id} value={String(schedule.id)}>
                                        {schedule.code}
                                    </option>
                                ))}
                            </Select>
                        </FormField>

                        <div className="sm:col-span-2">
                            <FormField label="Catatan" htmlFor="notes" error={form.errors.notes}>
                                <Textarea
                                    id="notes"
                                    value={form.data.notes}
                                    onChange={(event) => form.setData('notes', event.target.value)}
                                    invalid={Boolean(form.errors.notes)}
                                />
                            </FormField>
                        </div>
                    </div>

                    <div className="mt-6 flex flex-col-reverse gap-2 sm:flex-row sm:justify-end">
                        <Link
                            href="/pengeluaran"
                            className="inline-flex min-h-[44px] items-center justify-center rounded-control border border-outline-input bg-surface px-4 text-label text-text hover:bg-surface-muted"
                        >
                            Batal
                        </Link>
                        <Button type="submit" loading={form.processing} disabled={form.processing}>
                            Simpan pengeluaran
                        </Button>
                    </div>
                </form>

                <aside className="flex flex-col gap-4">
                    <section className="rounded-card border border-outline bg-surface p-4">
                        <h2 className="mb-2 text-label font-semibold text-text">Setelah disimpan</h2>
                        <p className="text-sm text-text-muted">
                            Pengeluaran mendapat kode P-n dan masuk ke daftar paling atas.
                        </p>
                        <p className="mt-2 text-sm text-text-muted">
                            Karena terhubung ke klien atau jadwal, biaya ini bisa ditagihkan lewat dokumen.
                        </p>
                    </section>

                    <section className="rounded-card border border-outline bg-surface p-4">
                        <h2 className="mb-2 text-label font-semibold text-text">Status bayar</h2>
                        <p className="text-sm text-text-muted">Lunas bila barang atau jasa sudah dibayar.</p>
                        <p className="mt-2 text-sm text-text-muted">
                            Utang pemasok bila belum dibayar. Pengeluaran ini muncul di Beranda sampai dilunasi.
                        </p>
                    </section>

                    {editing ? (
                        <section className="rounded-card border border-outline bg-surface p-4">
                            <h2 className="mb-2 text-label font-semibold text-text">Hapus atau batalkan</h2>
                            {locked ? (
                                <>
                                    <p className="mb-3 text-sm text-text-muted">
                                        Tertaut dokumen final: hanya dapat dibatalkan dengan alasan.
                                    </p>
                                    <Button variant="danger" onClick={() => setConfirmOpen(true)}>
                                        Batalkan pengeluaran
                                    </Button>
                                </>
                            ) : (
                                <>
                                    <p className="mb-3 text-sm text-text-muted">
                                        Pengeluaran dihapus lunak dan tidak dihitung lagi di total.
                                    </p>
                                    <Button variant="danger" onClick={() => setConfirmOpen(true)}>
                                        Hapus pengeluaran
                                    </Button>
                                </>
                            )}
                        </section>
                    ) : null}
                </aside>
            </div>

            {editing && expense ? (
                <ConfirmDialog
                    open={confirmOpen}
                    title={locked ? 'Batalkan pengeluaran?' : 'Hapus pengeluaran?'}
                    description={
                        locked
                            ? 'Tautan ke dokumen final dipertahankan dan pembatalan dicatat di audit.'
                            : 'Pengeluaran akan dihapus lunak dan dicatat di audit.'
                    }
                    confirmLabel={locked ? 'Batalkan pengeluaran' : 'Hapus'}
                    variant="danger"
                    requireReason={locked}
                    reasonLabel="Alasan pembatalan"
                    reasonRequiredMessage="Alasan wajib diisi untuk membatalkan pengeluaran yang tertaut dokumen final."
                    onConfirm={confirmDelete}
                    onCancel={() => setConfirmOpen(false)}
                />
            ) : null}

            {errorList.version ? (
                <p role="alert" className="mt-4 text-sm text-danger-fg">
                    {errorList.version}
                </p>
            ) : null}
        </AppLayout>
    );
}
