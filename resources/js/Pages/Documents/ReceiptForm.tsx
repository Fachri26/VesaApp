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
import Toast from '../../Components/Toast';
import ItemEditor from '../../Components/Documents/ItemEditor';
import type { ItemRow, ItemTypeOption } from '../../Components/Documents/ItemEditor';
import { nextItemRowKey } from '../../Components/Documents/ItemEditor';
import DocumentSummary from '../../Components/Documents/DocumentSummary';
import { formatRupiah, formatTanggalTabel } from '../../lib/format';
import type { PageProps } from '../../types/inertia';

interface ReceiptItemData {
    id: number;
    type: string;
    description: string;
    qty: string;
    unit: string | null;
    unit_price: number;
    position: number;
}

interface LinkedPayment {
    id: number;
    paid_on: string;
    amount: number;
    method: string;
    notes: string | null;
    label: string;
    invoice_id: number | null;
    invoice_number: string | null;
}

interface ReceiptDocumentData {
    id: number;
    type: string;
    number: string | null;
    display_number: string;
    status: string;
    version: number;
    locked: boolean;
    is_draft: boolean;
    is_unlocked: boolean;
    can_finalize: boolean;
    can_edit: boolean;
    can_delete: boolean;
    source: 'from_invoice' | 'direct_saved' | 'direct' | 'legacy';
    subject: string | null;
    issued_on: string | null;
    notes: string | null;
    discount: number;
    total: number;
    client_id: number | null;
    contact_id: number | null;
    schedule_id: number | null;
    client: { id: number; name: string } | null;
    receipt_details: { payer_name: string | null; category: string | null; method: string | null } | null;
    linked_payments: LinkedPayment[];
    has_linked_payments: boolean;
    items: ReceiptItemData[];
    totals: { subtotal: number; discount: number; tax: number; total: number };
}

interface ClientOption {
    id: number;
    name: string;
    is_active: boolean;
}

interface Props extends PageProps {
    document: ReceiptDocumentData | null;
    type: string;
    clients: ClientOption[];
    defaults: { issued_on: string; notes: string | null; discount: string };
    categories: { value: string; label: string }[];
    itemTypes: ItemTypeOption[];
    unitSuggestions: string[];
    itemSuggestions: string[];
    today: string;
}

interface FormData {
    version: number;
    issued_on: string;
    payer_name: string;
    client_id: string;
    contact_id: string;
    schedule_id: string;
    category: string;
    subject: string;
    notes: string;
    amount: string;
    discount: string;
    items: ItemRow[];
}

const METHOD_LABEL: Record<string, string> = {
    tunai: 'Tunai',
    transfer: 'Transfer bank',
    lainnya: 'Lainnya',
};

function methodLabel(method: string | null | undefined): string {
    if (!method) {
        return '-';
    }

    return METHOD_LABEL[method] ?? method;
}

export default function ReceiptForm() {
    const { auth, nav, document, clients, defaults, categories, itemTypes, unitSuggestions, itemSuggestions } =
        usePage<Props>().props;
    const editing = document !== null;
    const source = document?.source ?? 'direct';
    const isFromInvoice = source === 'from_invoice';
    const isDirectSaved = source === 'direct_saved';
    const isLegacy = source === 'legacy';
    const isDirectEditable = !editing || source === 'direct';
    const locked = document !== null && !document.can_edit;

    const initialMethod = document?.receipt_details?.method ?? 'transfer';
    const standardMethods = ['tunai', 'transfer', 'lainnya'];
    const [methodChoice, setMethodChoice] = useState(
        standardMethods.includes(initialMethod) ? initialMethod : 'lainnya',
    );
    const [customMethod, setCustomMethod] = useState(
        standardMethods.includes(initialMethod) ? '' : initialMethod,
    );

    const [finalizeOpen, setFinalizeOpen] = useState(false);
    const [finalizing, setFinalizing] = useState(false);
    const [similarMessage, setSimilarMessage] = useState<string | null>(null);
    const [deleteOpen, setDeleteOpen] = useState(false);
    const [deleting, setDeleting] = useState(false);
    const [actionError, setActionError] = useState<string | null>(null);
    const [toast, setToast] = useState<{ message: string; tone: 'success' | 'danger' | 'info' } | null>(null);

    const initialItems: ItemRow[] = (document?.items ?? []).map((item) => ({
        key: nextItemRowKey(),
        id: item.id,
        type: item.type,
        description: item.description,
        qty: item.qty,
        unit: item.unit ?? '',
        unit_price: String(item.unit_price),
    }));

    const form = useForm<FormData>({
        version: document?.version ?? 0,
        issued_on: document?.issued_on ?? defaults.issued_on,
        payer_name: document?.receipt_details?.payer_name ?? '',
        client_id: document?.client_id ? String(document.client_id) : '',
        contact_id: document?.contact_id ? String(document.contact_id) : '',
        schedule_id: document?.schedule_id ? String(document.schedule_id) : '',
        category: document?.receipt_details?.category ?? categories[0]?.value ?? 'penjualan_langsung',
        subject: document?.subject ?? '',
        notes: document?.notes ?? defaults.notes ?? '',
        amount:
            document && source === 'direct' && document.items.length === 0 ? String(document.total) : '',
        discount: document ? String(document.discount) : defaults.discount ?? '0',
        items: initialItems,
    });

    const errorList = form.errors as Record<string, string | undefined>;
    const flash = (usePage<Props>() as unknown as { flash?: Record<string, unknown> }).flash;
    const flashStatus = typeof flash?.status === 'string' ? flash.status : null;

    const resolvedMethod = methodChoice === 'lainnya' ? customMethod.trim() : methodChoice;
    const items = form.data.items;
    const hasItems = items.length > 0;

    const mapItems = () =>
        items.map((item, index) => ({
            id: item.id,
            type: item.type,
            description: item.description,
            qty: item.qty.trim(),
            unit: item.unit.trim() === '' ? null : item.unit.trim(),
            unit_price: item.unit_price,
            position: index,
        }));

    const submit = (event: React.FormEvent) => {
        event.preventDefault();

        if (locked) {
            return;
        }

        setActionError(null);

        form.transform((data) => {
            if (isFromInvoice) {
                return {
                    version: data.version,
                    issued_on: data.issued_on,
                    subject: data.subject,
                    notes: data.notes,
                };
            }

            if (isLegacy) {
                return {
                    version: data.version,
                    client_id: data.client_id,
                    contact_id: data.contact_id === '' ? null : data.contact_id,
                    schedule_id: data.schedule_id === '' ? null : data.schedule_id,
                    subject: data.subject,
                    issued_on: data.issued_on,
                    notes: data.notes,
                    discount: data.discount === '' ? '0' : data.discount,
                    items: mapItems(),
                };
            }

            if (isDirectSaved) {
                const existingItems = mapItems();
                const payload: Record<string, unknown> = {
                    version: data.version,
                    issued_on: data.issued_on,
                    payer_name: data.payer_name,
                    client_id: data.client_id === '' ? null : data.client_id,
                    category: document?.receipt_details?.category ?? data.category,
                    method: document?.receipt_details?.method ?? resolvedMethod,
                    subject: data.subject,
                    notes: data.notes,
                    items: existingItems,
                };

                if (existingItems.length === 0) {
                    payload.amount = String(document?.total ?? 0);
                } else {
                    payload.discount = data.discount === '' ? '0' : data.discount;
                }

                return payload;
            }

            const payload: Record<string, unknown> = {
                version: data.version,
                issued_on: data.issued_on,
                payer_name: data.payer_name,
                client_id: data.client_id === '' ? null : data.client_id,
                category: data.category,
                method: resolvedMethod,
                subject: data.subject,
                notes: data.notes,
                items: mapItems(),
            };

            if (hasItems) {
                payload.discount = data.discount === '' ? '0' : data.discount;
            } else {
                payload.amount = data.amount;
                payload.discount = '0';
            }

            return payload;
        });

        if (editing && document) {
            form.put(`/dokumen/kwitansi/${document.id}`, { preserveScroll: true });
        } else {
            form.post('/dokumen/kwitansi', { preserveScroll: true });
        }
    };

    const submitFinalize = (confirmSimilar = false) => {
        if (!document) {
            return;
        }

        setFinalizing(true);
        setActionError(null);

        router.post(
            `/dokumen/kwitansi/${document.id}/finalkan`,
            confirmSimilar ? { confirm_similar: true } : {},
            {
                preserveScroll: true,
                onSuccess: () => {
                    setFinalizeOpen(false);
                    setSimilarMessage(null);
                },
                onError: (serverErrors) => {
                    const failure = serverErrors as Record<string, string>;

                    if (failure.similar) {
                        setFinalizeOpen(false);
                        setSimilarMessage(failure.similar);
                        return;
                    }

                    setFinalizeOpen(false);
                    setActionError(
                        failure.document ??
                            failure.payment ??
                            failure.reason ??
                            'Kwitansi gagal difinalkan. Silakan coba lagi.',
                    );
                },
                onFinish: () => {
                    setFinalizing(false);
                },
            },
        );
    };

    const confirmDelete = () => {
        if (!document) {
            return;
        }

        setDeleting(true);
        setActionError(null);

        router.delete(`/dokumen/kwitansi/${document.id}`, {
            preserveScroll: true,
            onSuccess: () => {
                setDeleteOpen(false);
            },
            onError: (serverErrors) => {
                setDeleteOpen(false);
                setActionError(serverErrors.document ?? 'Gagal menghapus draft kwitansi.');
            },
            onFinish: () => {
                setDeleting(false);
            },
        });
    };

    const heading = editing
        ? `Kwitansi ${document?.display_number ?? ''}`
        : 'Kwitansi baru';
    const selectedCategory = categories.find((category) => category.value === form.data.category);
    const categoryLabel = selectedCategory?.label ?? form.data.category;
    const detailMethod = document?.receipt_details?.method ?? resolvedMethod;

    return (
        <AppLayout reviewCount={nav.reviewCount} currentPath="/dokumen" user={auth.user}>
            <div className="mb-3">
                <Link href="/dokumen?tab=kwitansi" className="text-sm text-primary hover:underline">
                    &larr; Kembali ke dokumen
                </Link>
            </div>

            <PageHeader
                title={heading}
                description={
                    editing
                        ? locked
                            ? 'Kwitansi terkunci. Buka kunci lewat halaman detail untuk menyunting.'
                            : `Versi ${document?.version ?? 1}. Draft dapat disunting sebelum difinalkan.`
                        : 'Kwitansi langsung untuk penjualan atau servis tanpa invoice. Pembayaran dicatat saat Finalkan.'
                }
                actions={
                    <>
                        {editing && document ? (
                            <Link
                                href={`/dokumen/${document.id}`}
                                className="inline-flex min-h-[44px] items-center justify-center rounded-control border border-outline-input bg-surface px-4 text-label text-text transition-colors duration-150 hover:bg-surface-muted"
                            >
                                Lihat detail
                            </Link>
                        ) : null}
                        {!locked ? (
                            <Button
                                type="submit"
                                form="receipt-form"
                                loading={form.processing}
                                disabled={form.processing}
                            >
                                Simpan draft
                            </Button>
                        ) : null}
                    </>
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

            {errorList.payment ? (
                <p role="alert" className="mb-4 rounded-card border border-danger-fg/30 bg-danger-bg px-4 py-3 text-sm text-danger-fg">
                    {errorList.payment}
                </p>
            ) : null}

            {actionError ? (
                <p role="alert" className="mb-4 rounded-card border border-danger-fg/30 bg-danger-bg px-4 py-3 text-sm text-danger-fg">
                    {actionError}
                </p>
            ) : null}

            {editing && document ? (
                <div className="mb-4 flex flex-wrap gap-2">
                    {document.can_finalize ? (
                        <Button onClick={() => setFinalizeOpen(true)} disabled={finalizing || form.processing}>
                            {document.is_unlocked ? 'Finalkan ulang' : 'Finalkan'}
                        </Button>
                    ) : null}
                    {document.can_delete ? (
                        <Button variant="danger" onClick={() => setDeleteOpen(true)} disabled={deleting}>
                            Hapus draft
                        </Button>
                    ) : null}
                </div>
            ) : null}

            <div className="grid grid-cols-1 gap-4 lg:grid-cols-[minmax(0,1fr)_320px]">
                <div className="flex flex-col gap-4">
                    <form
                        id="receipt-form"
                        onSubmit={submit}
                        className="rounded-card border border-outline bg-surface p-4 md:p-6"
                    >
                        <h2 className="mb-4 text-section-title text-text">Data kwitansi</h2>

                        {isFromInvoice ? (
                            <p className="mb-4 rounded-control bg-surface-muted p-3 text-sm text-text-muted">
                                Kwitansi ini dibuat dari pembayaran invoice. Nominal mengikuti jumlah pembayaran yang
                                dirujuk dan tidak dapat diubah di form ini.
                            </p>
                        ) : null}

                        <div className="grid grid-cols-1 gap-4 sm:grid-cols-2">
                            <FormField label="Tanggal kwitansi" htmlFor="issued_on" required error={form.errors.issued_on}>
                                <TextInput
                                    id="issued_on"
                                    type="date"
                                    value={form.data.issued_on}
                                    disabled={locked}
                                    invalid={Boolean(form.errors.issued_on)}
                                    onChange={(event) => form.setData('issued_on', event.target.value)}
                                />
                            </FormField>

                            {!isFromInvoice && !isLegacy ? (
                                <FormField label="Terima dari" htmlFor="payer_name" required error={form.errors.payer_name}>
                                    <TextInput
                                        id="payer_name"
                                        value={form.data.payer_name}
                                        disabled={locked}
                                        invalid={Boolean(form.errors.payer_name)}
                                        maxLength={2000}
                                        onChange={(event) => form.setData('payer_name', event.target.value)}
                                    />
                                </FormField>
                            ) : null}

                            {isLegacy ? (
                                <FormField label="Klien" htmlFor="client_id" required error={form.errors.client_id}>
                                    <Select
                                        id="client_id"
                                        value={form.data.client_id}
                                        disabled={locked}
                                        invalid={Boolean(form.errors.client_id)}
                                        onChange={(event) => form.setData('client_id', event.target.value)}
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
                            ) : (
                                <FormField label="Klien (opsional)" htmlFor="client_id" error={form.errors.client_id}>
                                    <Select
                                        id="client_id"
                                        value={form.data.client_id}
                                        disabled={locked}
                                        invalid={Boolean(form.errors.client_id)}
                                        onChange={(event) => form.setData('client_id', event.target.value)}
                                    >
                                        <option value="">Tanpa klien</option>
                                        {clients.map((client) => (
                                            <option key={client.id} value={String(client.id)}>
                                                {client.name}
                                                {client.is_active ? '' : ' (nonaktif)'}
                                            </option>
                                        ))}
                                    </Select>
                                </FormField>
                            )}

                            {isDirectEditable ? (
                                <>
                                    <FormField label="Kategori" htmlFor="category" required error={form.errors.category}>
                                        <Select
                                            id="category"
                                            value={form.data.category}
                                            disabled={locked}
                                            invalid={Boolean(form.errors.category)}
                                            onChange={(event) => form.setData('category', event.target.value)}
                                        >
                                            {categories.map((category) => (
                                                <option key={category.value} value={category.value}>
                                                    {category.label}
                                                </option>
                                            ))}
                                        </Select>
                                    </FormField>

                                    <FormField label="Metode pembayaran" htmlFor="method" required error={form.errors.method}>
                                        <Select
                                            id="method"
                                            value={methodChoice}
                                            disabled={locked}
                                            invalid={Boolean(form.errors.method)}
                                            onChange={(event) => setMethodChoice(event.target.value)}
                                        >
                                            <option value="tunai">Tunai</option>
                                            <option value="transfer">Transfer bank</option>
                                            <option value="lainnya">Lainnya</option>
                                        </Select>
                                    </FormField>

                                    {methodChoice === 'lainnya' ? (
                                        <FormField label="Metode lainnya" htmlFor="custom_method" required error={form.errors.method}>
                                            <TextInput
                                                id="custom_method"
                                                value={customMethod}
                                                disabled={locked}
                                                invalid={Boolean(form.errors.method)}
                                                maxLength={50}
                                                placeholder="Contoh: QRIS"
                                                onChange={(event) => setCustomMethod(event.target.value)}
                                            />
                                        </FormField>
                                    ) : null}
                                </>
                            ) : (
                                <>
                                    <div className="flex flex-col gap-1.5">
                                        <span className="text-label font-medium text-text">Kategori</span>
                                        <span className="text-sm text-text">{categoryLabel}</span>
                                    </div>
                                    <div className="flex flex-col gap-1.5">
                                        <span className="text-label font-medium text-text">Metode pembayaran</span>
                                        <span className="text-sm text-text">{methodLabel(detailMethod)}</span>
                                    </div>
                                </>
                            )}

                            <FormField
                                label="Untuk pembayaran"
                                htmlFor="subject"
                                required={!isLegacy}
                                error={form.errors.subject}
                            >
                                <TextInput
                                    id="subject"
                                    value={form.data.subject}
                                    disabled={locked}
                                    invalid={Boolean(form.errors.subject)}
                                    maxLength={2000}
                                    placeholder="Contoh: Pelunasan servis laptop"
                                    onChange={(event) => form.setData('subject', event.target.value)}
                                />
                            </FormField>
                        </div>

                        <div className="mt-4">
                            <FormField label="Catatan (opsional)" htmlFor="notes" error={form.errors.notes}>
                                <Textarea
                                    id="notes"
                                    value={form.data.notes}
                                    disabled={locked}
                                    invalid={Boolean(form.errors.notes)}
                                    maxLength={5000}
                                    onChange={(event) => form.setData('notes', event.target.value)}
                                />
                            </FormField>
                        </div>
                    </form>

                    {isDirectEditable ? (
                        <>
                            <ItemEditor
                                items={items}
                                onChange={(next) => form.setData('items', next)}
                                itemTypes={itemTypes}
                                unitSuggestions={unitSuggestions}
                                itemSuggestions={itemSuggestions}
                                errors={form.errors as Record<string, string | undefined>}
                                disabled={locked}
                            />

                            {hasItems ? (
                                <div className="rounded-card border border-outline bg-surface p-4 md:p-6">
                                    <FormField label="Diskon (opsional)" htmlFor="discount" error={form.errors.discount}>
                                        <MoneyInput
                                            id="discount"
                                            value={form.data.discount}
                                            onChange={(digits) => form.setData('discount', digits)}
                                            disabled={locked}
                                            invalid={Boolean(form.errors.discount)}
                                        />
                                    </FormField>
                                    <div className="mt-4">
                                        <DocumentSummary
                                            items={items.map((item) => ({ qty: item.qty, unit_price: item.unit_price }))}
                                            discount={form.data.discount}
                                            serverSummary={
                                                editing && document && !document.is_unlocked
                                                    ? {
                                                          subtotal: document.totals.subtotal,
                                                          discount: document.totals.discount,
                                                          total: document.totals.total,
                                                      }
                                                    : null
                                            }
                                        />
                                    </div>
                                </div>
                            ) : (
                                <div className="rounded-card border border-outline bg-surface p-4 md:p-6">
                                    <FormField
                                        label="Nominal kwitansi"
                                        htmlFor="amount"
                                        required
                                        error={form.errors.amount}
                                        hint="Wajib diisi bila baris item kosong. Nominal dibulatkan sebagai rupiah bulat."
                                    >
                                        <MoneyInput
                                            id="amount"
                                            value={form.data.amount}
                                            onChange={(digits) => form.setData('amount', digits)}
                                            disabled={locked}
                                            invalid={Boolean(form.errors.amount)}
                                        />
                                    </FormField>
                                </div>
                            )}
                        </>
                    ) : null}

                    {isLegacy ? (
                        <>
                            <ItemEditor
                                items={items}
                                onChange={(next) => form.setData('items', next)}
                                itemTypes={itemTypes}
                                unitSuggestions={unitSuggestions}
                                itemSuggestions={itemSuggestions}
                                errors={form.errors as Record<string, string | undefined>}
                                disabled={locked}
                            />
                            <div className="rounded-card border border-outline bg-surface p-4 md:p-6">
                                <FormField label="Diskon (opsional)" htmlFor="discount" error={form.errors.discount}>
                                    <MoneyInput
                                        id="discount"
                                        value={form.data.discount}
                                        onChange={(digits) => form.setData('discount', digits)}
                                        disabled={locked}
                                        invalid={Boolean(form.errors.discount)}
                                    />
                                </FormField>
                                <div className="mt-4">
                                    <DocumentSummary
                                        items={items.map((item) => ({ qty: item.qty, unit_price: item.unit_price }))}
                                        discount={form.data.discount}
                                        serverSummary={
                                            editing && document
                                                ? {
                                                      subtotal: document.totals.subtotal,
                                                      discount: document.totals.discount,
                                                      total: document.totals.total,
                                                  }
                                                : null
                                        }
                                    />
                                </div>
                            </div>
                        </>
                    ) : null}

                    {isDirectSaved && document ? (
                        <section className="rounded-card border border-outline bg-surface p-4 md:p-6">
                            <h2 className="mb-3 text-section-title text-text">Ringkasan</h2>
                            <dl className="space-y-2 text-sm">
                                <div className="flex items-center justify-between gap-4">
                                    <dt className="text-text-muted">Total kwitansi</dt>
                                    <dd className="font-semibold text-text">{formatRupiah(document.total)}</dd>
                                </div>
                                {document.items.length > 0 ? (
                                    <div className="flex items-center justify-between gap-4">
                                        <dt className="text-text-muted">Jumlah item</dt>
                                        <dd className="text-text">{document.items.length} baris</dd>
                                    </div>
                                ) : null}
                            </dl>
                            <p className="mt-3 text-xs text-text-muted">
                                Metode, kategori, dan nominal kwitansi langsung tidak diubah lewat form ini. Buka kunci
                                dan gunakan alur koreksi bila diperlukan.
                            </p>
                        </section>
                    ) : null}
                </div>

                <aside className="flex flex-col gap-4">
                    {document ? (
                        <section className="rounded-card border border-outline bg-surface p-5">
                            <h2 className="mb-3 text-section-title text-text">Status kwitansi</h2>
                            <dl className="space-y-2 text-sm">
                                <div className="flex items-center justify-between gap-3">
                                    <dt className="text-text-muted">Nomor</dt>
                                    <dd className="text-right font-medium text-text">{document.number ?? 'Belum ada'}</dd>
                                </div>
                                <div className="flex items-center justify-between gap-3">
                                    <dt className="text-text-muted">Status</dt>
                                    <dd className="text-right font-medium text-text">{document.status}</dd>
                                </div>
                                <div className="flex items-center justify-between gap-3">
                                    <dt className="text-text-muted">Total</dt>
                                    <dd className="text-right font-semibold text-text">{formatRupiah(document.total)}</dd>
                                </div>
                            </dl>
                        </section>
                    ) : null}

                    {document && document.linked_payments.length > 0 ? (
                        <section className="rounded-card border border-outline bg-surface p-5">
                            <h2 className="mb-3 text-section-title text-text">Pembayaran dirujuk</h2>
                            <ul className="space-y-3">
                                {document.linked_payments.map((payment) => (
                                    <li key={payment.id} className="border-b border-outline/60 pb-2 text-sm last:border-b-0 last:pb-0">
                                        <div className="flex items-center justify-between gap-3">
                                            <span className="font-medium text-text">{formatRupiah(payment.amount)}</span>
                                            <span className="text-xs text-text-muted">{payment.label}</span>
                                        </div>
                                        <p className="mt-0.5 text-xs text-text-muted">
                                            {formatTanggalTabel(payment.paid_on)} &middot; {methodLabel(payment.method)}
                                            {payment.invoice_number ? ` \u00b7 Invoice ${payment.invoice_number}` : ''}
                                        </p>
                                    </li>
                                ))}
                            </ul>
                        </section>
                    ) : null}

                    {!editing ? (
                        <section className="rounded-card border border-outline bg-surface p-5 text-sm text-text-muted">
                            <h2 className="mb-2 text-section-title text-text">Kwitansi langsung</h2>
                            <p>
                                Saat draft difinalkan, satu pembayaran penjualan/servis langsung dibuat otomatis dengan
                                nominal total kwitansi dan tanggal yang sama. Menghapus draft tidak membuat pembayaran.
                            </p>
                        </section>
                    ) : null}
                </aside>
            </div>

            {editing && document ? (
                <>
                    <ConfirmDialog
                        open={finalizeOpen}
                        title="Finalkan kwitansi ini?"
                        description={
                            document.is_unlocked
                                ? 'Kwitansi akan difinalkan ulang dengan nomor yang sama, dikunci kembali, dan PDF versi baru dibuat.'
                                : document.source === 'direct'
                                  ? 'Kwitansi akan diberi nomor resmi, dikunci, dan pembayaran langsung dicatat otomatis dengan nominal total kwitansi.'
                                  : 'Kwitansi akan diberi nomor resmi, dikunci, dan PDF-nya dibuat.'
                        }
                        confirmLabel={document.is_unlocked ? 'Ya, finalkan ulang kwitansi' : 'Ya, finalkan kwitansi'}
                        processing={finalizing}
                        onConfirm={() => submitFinalize(false)}
                        onCancel={() => {
                            if (!finalizing) {
                                setFinalizeOpen(false);
                            }
                        }}
                    >
                        <div className="mt-4 rounded-control bg-surface-muted p-4 text-sm">
                            <dl className="space-y-2">
                                <div className="flex items-center justify-between gap-4">
                                    <dt className="text-text-muted">Total</dt>
                                    <dd className="font-semibold text-text">{formatRupiah(document.total)}</dd>
                                </div>
                                <div className="flex items-center justify-between gap-4">
                                    <dt className="text-text-muted">Tanggal</dt>
                                    <dd className="font-medium text-text">{formatTanggalTabel(form.data.issued_on)}</dd>
                                </div>
                            </dl>
                        </div>
                    </ConfirmDialog>

                    <ConfirmDialog
                        open={similarMessage !== null}
                        title="Pembayaran mirip terdeteksi"
                        description={similarMessage ?? ''}
                        confirmLabel="Tetap simpan"
                        cancelLabel="Batal"
                        processing={finalizing}
                        onConfirm={() => submitFinalize(true)}
                        onCancel={() => {
                            if (!finalizing) {
                                setSimilarMessage(null);
                            }
                        }}
                    />

                    <ConfirmDialog
                        open={deleteOpen}
                        title="Hapus draft kwitansi ini?"
                        description="Draft kwitansi dan rujukan pembayarannya akan dihapus. Pembayaran invoice tidak ikut terhapus."
                        confirmLabel="Ya, hapus draft"
                        variant="danger"
                        processing={deleting}
                        onConfirm={confirmDelete}
                        onCancel={() => {
                            if (!deleting) {
                                setDeleteOpen(false);
                            }
                        }}
                    />
                </>
            ) : null}

            <Toast
                message={toast?.message ?? flashStatus}
                tone={toast?.tone ?? 'success'}
                onClose={() => setToast(null)}
            />
        </AppLayout>
    );
}
