import { useState } from 'react';
import { Link, router, usePage } from '@inertiajs/react';
import AppLayout from '../../Layouts/AppLayout';
import Button from '../../Components/Button';
import ConfirmDialog from '../../Components/ConfirmDialog';
import OverpaymentDialog from '../../Components/Payments/OverpaymentDialog';
import PaymentForm from '../../Components/Payments/PaymentForm';
import type { PaymentFormPayload } from '../../Components/Payments/PaymentForm';
import PaymentTimeline from '../../Components/Payments/PaymentTimeline';
import ReceiptFromPaymentsDialog from '../../Components/Payments/ReceiptFromPaymentsDialog';
import type { ReceiptablePayment } from '../../Components/Payments/ReceiptFromPaymentsDialog';
import StatusBadge from '../../Components/StatusBadge';
import Toast from '../../Components/Toast';
import MarginPanel from '../../Components/Documents/MarginPanel';
import type { MarginData } from '../../Components/Documents/MarginPanel';
import { formatJamWib, formatRupiah, formatTanggal, formatTanggalTabel } from '../../lib/format';
import type { PageProps } from '../../types/inertia';

interface DocumentData {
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
    can_unlock?: boolean;
    can_replace?: boolean;
    can_record_payment?: boolean;
    can_mark_waiting?: boolean;
    can_cancel?: boolean;
    can_delete: boolean;
    can_convert: boolean;
    receipt_details?: { payer_name: string | null; category: string | null; method: string | null } | null;
    has_linked_payments?: boolean;
    has_reversed_payment?: boolean;
    payment_warning?: string | null;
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
    finalized_at: string | null;
    finalized_by: string | null;
    unlocked_at: string | null;
    unlocked_by: string | null;
    client: { id: number; name: string; address: string | null } | null;
    contact: { id: number; name: string; phone: string | null } | null;
    schedule: {
        id: number;
        code: string;
        status: string;
        location: string | null;
        starts_at: string | null;
        completed_on: string | null;
    } | null;
}

interface ItemRow {
    type: string;
    description: string;
    qty: string;
    unit: string | null;
    unit_price: number;
    amount: number;
    position: number;
}

interface PaymentRow {
    id: number;
    paid_on: string;
    amount: number;
    method: string;
    notes: string | null;
    is_overpayment: boolean;
    is_reversal: boolean;
    reversed: boolean;
    reversal_of_id: number | null;
    label: string;
    created_at: string | null;
    reversal: { id: number; paid_on: string; notes: string | null; created_at: string | null } | null;
}

interface ReceiptPaymentRow {
    id: number;
    paid_on: string;
    amount: number;
    method: string;
    category: string | null;
    notes: string | null;
    is_overpayment: boolean;
    is_reversal: boolean;
    reversed: boolean;
    label: string;
    invoice_id: number | null;
    invoice_number: string | null;
    created_at: string | null;
    reversal: { id: number; paid_on: string; notes: string | null; created_at: string | null } | null;
}

interface VersionRow {
    version: number;
    label: string;
    actor: string | null;
    created_at: string | null;
    download_url?: string | null;
}

interface Props extends PageProps {
    document: DocumentData;
    items: ItemRow[];
    totals: { subtotal: number; discount: number; tax: number; total: number };
    payments: PaymentRow[];
    receipt_payments?: ReceiptPaymentRow[];
    receiptable_payments?: ReceiptablePayment[];
    payment_summary: {
        net: number;
        remaining: number;
        overpaid: number;
        sisa?: string;
        kredit?: string;
    };
    versions: VersionRow[];
    next_number: string | null;
    download_url: string;
    today?: string;
    margin?: MarginData | null;
}

const TYPE_LABEL: Record<string, string> = {
    invoice: 'invoice',
    quote: 'penawaran',
    receipt: 'kwitansi',
};

const RECEIPT_CATEGORY_LABEL: Record<string, string> = {
    penjualan_langsung: 'Penjualan langsung',
    servis_langsung: 'Servis langsung',
};

const METHOD_LABEL: Record<string, string> = {
    tunai: 'Tunai',
    transfer: 'Transfer bank',
    lainnya: 'Lainnya',
};

function paymentMethodLabel(method: string | null | undefined): string {
    if (!method) {
        return '-';
    }

    return METHOD_LABEL[method] ?? method;
}

function LockIcon() {
    return (
        <svg aria-hidden="true" viewBox="0 0 16 16" className="h-4 w-4 shrink-0 text-text-muted" fill="currentColor">
            <path d="M5 7V5a3 3 0 0 1 6 0v2h1a1 1 0 0 1 1 1v5a1 1 0 0 1-1 1H4a1 1 0 0 1-1-1V8a1 1 0 0 1 1-1h1Zm1.5 0h3V5a1.5 1.5 0 0 0-3 0v2Z" />
        </svg>
    );
}

function formatQty(qty: string): string {
    const trimmed = qty.trim();

    if (trimmed === '') {
        return '1';
    }

    if (trimmed.includes('.')) {
        return trimmed.replace(/0+$/, '').replace(/\.$/, '').replace('.', ',');
    }

    return trimmed;
}

function formatTimestamp(value: string | null): string {
    if (!value) {
        return '-';
    }

    return `${formatTanggalTabel(value)} · ${formatJamWib(value)}`;
}

export default function DocumentShow() {
    const page = usePage<Props>();
    const {
        auth,
        nav,
        document,
        items,
        totals,
        payments,
        receipt_payments = [],
        receiptable_payments = [],
        payment_summary,
        versions,
        next_number,
        download_url,
        margin = null,
    } = page.props;
    const flash = (page as unknown as { flash?: Record<string, unknown> }).flash;
    const errors = page.props.errors as Record<string, string> | undefined;
    const flashStatus = typeof flash?.status === 'string' ? flash.status : null;
    const flashWarning = typeof flash?.warning === 'string' ? flash.warning : null;

    const [confirmOpen, setConfirmOpen] = useState(false);
    const [unlockOpen, setUnlockOpen] = useState(false);
    const [replaceOpen, setReplaceOpen] = useState(false);
    const [processing, setProcessing] = useState(false);
    const [unlocking, setUnlocking] = useState(false);
    const [replacing, setReplacing] = useState(false);
    const [toast, setToast] = useState<{ message: string; tone: 'success' | 'danger' } | null>(null);
    const [paymentOpen, setPaymentOpen] = useState(false);
    const [paymentProcessing, setPaymentProcessing] = useState(false);
    const [paymentServerErrors, setPaymentServerErrors] = useState<Record<string, string>>({});
    const [lastPaymentPayload, setLastPaymentPayload] = useState<PaymentFormPayload | null>(null);
    const [overpaymentMessage, setOverpaymentMessage] = useState<string | null>(null);
    const [similarMessage, setSimilarMessage] = useState<string | null>(null);
    const [reverseTarget, setReverseTarget] = useState<PaymentRow | null>(null);
    const [reversing, setReversing] = useState(false);
    const [cancelOpen, setCancelOpen] = useState(false);
    const [cancelling, setCancelling] = useState(false);
    const [markingWaiting, setMarkingWaiting] = useState(false);
    const [finalizeSimilarMessage, setFinalizeSimilarMessage] = useState<string | null>(null);
    const [receiptDialogOpen, setReceiptDialogOpen] = useState(false);
    const [receiptProcessing, setReceiptProcessing] = useState(false);
    const [receiptServerErrors, setReceiptServerErrors] = useState<Record<string, string>>({});

    const typeLabel = TYPE_LABEL[document.type] ?? 'dokumen';
    const typeTitle = typeLabel.charAt(0).toUpperCase() + typeLabel.slice(1);
    const isInvoice = document.type === 'invoice';
    const isReceipt = document.type === 'receipt';
    const isRefinalize = document.is_unlocked;
    const actionLabel = isRefinalize ? 'Finalkan ulang' : 'Finalkan';
    const canUnlock = !document.is_draft && !document.is_unlocked && (document.can_unlock ?? true);
    const canReplace = !document.is_draft && !document.is_unlocked && (document.can_replace ?? false);
    const replaceBlockedTitle = isInvoice
        ? 'Invoice yang masih memiliki pembayaran bersih tidak dapat diganti dengan dokumen baru.'
        : 'Dokumen ini belum dapat diganti dengan dokumen baru.';

    const payableStatuses = ['Draft', 'Terkirim', 'Menunggu Cair', 'Dibayar sebagian'];
    const canRecordPayment = isInvoice && (document.can_record_payment ?? payableStatuses.includes(document.status));
    const canMarkWaiting =
        isInvoice && (document.can_mark_waiting ?? (document.status === 'Terkirim' && !document.is_unlocked));
    const canCancelInvoice =
        isInvoice &&
        !document.is_draft &&
        (document.can_cancel ??
            (!document.is_unlocked &&
                (document.status === 'Terkirim' || document.status === 'Menunggu Cair') &&
                payment_summary.net === 0));
    const canCancelReceipt =
        isReceipt && !document.is_draft && (document.can_cancel ?? (!document.is_unlocked && document.status === 'Terbit'));
    const canCancelDocument = isInvoice ? canCancelInvoice : canCancelReceipt;
    const canCreateReceipt = isInvoice && document.status !== 'Dibatalkan' && receiptable_payments.length > 0;
    const canReversePayments = isInvoice && document.status !== 'Dibatalkan';
    const sisaDisplay = payment_summary.sisa ?? String(payment_summary.remaining ?? 0);
    const kreditDisplay = payment_summary.kredit ?? String(payment_summary.overpaid ?? 0);
    const hasCredit = payment_summary.overpaid > 0 || (kreditDisplay !== '' && kreditDisplay !== '0');
    const today =
        page.props.today ?? new Intl.DateTimeFormat('en-CA', { timeZone: 'Asia/Jakarta' }).format(new Date());

    const submitPayment = (
        payload: PaymentFormPayload,
        flags: { asOverpayment?: boolean; confirmSimilar?: boolean } = {},
    ) => {
        setPaymentProcessing(true);
        setPaymentServerErrors({});
        setLastPaymentPayload(payload);

        router.post(
            `/dokumen/${document.id}/pembayaran`,
            {
                paid_on: payload.paid_on,
                amount: payload.amount,
                method: payload.method,
                notes: payload.notes ?? '',
                as_overpayment: Boolean(flags.asOverpayment),
                confirm_similar: Boolean(flags.confirmSimilar),
            },
            {
                preserveScroll: true,
                onSuccess: () => {
                    setPaymentOpen(false);
                    setOverpaymentMessage(null);
                    setSimilarMessage(null);
                    setLastPaymentPayload(null);
                },
                onError: (serverErrors) => {
                    const failure = serverErrors as Record<string, string>;

                    if (failure.overpayment) {
                        setPaymentOpen(false);
                        setOverpaymentMessage(failure.overpayment);
                        return;
                    }

                    if (failure.similar) {
                        setPaymentOpen(false);
                        setSimilarMessage(failure.similar);
                        return;
                    }

                    setPaymentServerErrors(failure);
                    setPaymentOpen(true);
                },
                onFinish: () => {
                    setPaymentProcessing(false);
                },
            },
        );
    };

    const submitReverse = (reason: string) => {
        if (!reverseTarget) {
            return;
        }

        setReversing(true);
        setToast(null);

        router.post(
            `/pembayaran/${reverseTarget.id}/balik`,
            { reason },
            {
                preserveScroll: true,
                onSuccess: () => {
                    setReverseTarget(null);
                },
                onError: (serverErrors) => {
                    setReverseTarget(null);
                    setToast({
                        message:
                            serverErrors.payment ??
                            serverErrors.reason ??
                            'Pembayaran gagal dibalik. Silakan coba lagi.',
                        tone: 'danger',
                    });
                },
                onFinish: () => {
                    setReversing(false);
                },
            },
        );
    };

    const submitCancel = (reason: string) => {
        setCancelling(true);
        setToast(null);

        router.post(
            `/dokumen/${document.id}/batalkan`,
            { reason },
            {
                preserveScroll: true,
                onSuccess: () => {
                    setCancelOpen(false);
                },
                onError: (serverErrors) => {
                    setCancelOpen(false);
                    setToast({
                        message:
                            serverErrors.reason ??
                            serverErrors.document ??
                            (isReceipt
                                ? 'Kwitansi gagal dibatalkan. Silakan coba lagi.'
                                : 'Invoice gagal dibatalkan. Silakan coba lagi.'),
                        tone: 'danger',
                    });
                },
                onFinish: () => {
                    setCancelling(false);
                },
            },
        );
    };

    const submitReceiptFromPayments = (payload: {
        payment_ids: number[];
        issued_on: string;
        subject: string;
        notes: string;
    }) => {
        setReceiptProcessing(true);
        setReceiptServerErrors({});

        router.post(`/dokumen/${document.id}/kwitansi-dari-pembayaran`, payload, {
            preserveScroll: true,
            onSuccess: () => {
                setReceiptDialogOpen(false);
            },
            onError: (serverErrors) => {
                setReceiptServerErrors(serverErrors as Record<string, string>);
            },
            onFinish: () => {
                setReceiptProcessing(false);
            },
        });
    };

    const submitMarkWaiting = () => {
        setMarkingWaiting(true);
        setToast(null);

        router.post(
            `/dokumen/${document.id}/menunggu-cair`,
            {},
            {
                preserveScroll: true,
                onError: (serverErrors) => {
                    setToast({
                        message: serverErrors.document ?? 'Status invoice gagal diubah. Silakan coba lagi.',
                        tone: 'danger',
                    });
                },
                onFinish: () => {
                    setMarkingWaiting(false);
                },
            },
        );
    };

    const submitUnlock = (reason: string) => {
        setUnlocking(true);
        setToast(null);

        router.post(
            `/dokumen/${document.id}/buka-kunci`,
            { reason },
            {
                preserveScroll: true,
                onSuccess: () => {
                    setUnlockOpen(false);
                },
                onError: (serverErrors) => {
                    setUnlockOpen(false);
                    setToast({
                        message:
                            serverErrors.reason ??
                            serverErrors.document ??
                            'Dokumen gagal dibuka kuncinya. Silakan coba lagi.',
                        tone: 'danger',
                    });
                },
                onFinish: () => {
                    setUnlocking(false);
                },
            },
        );
    };

    const submitReplace = (reason: string) => {
        setReplacing(true);
        setToast(null);

        router.post(
            `/dokumen/${document.id}/ganti-baru`,
            { reason },
            {
                preserveScroll: true,
                onSuccess: () => {
                    setReplaceOpen(false);
                },
                onError: (serverErrors) => {
                    setReplaceOpen(false);
                    setToast({
                        message:
                            serverErrors.reason ??
                            serverErrors.document ??
                            'Dokumen gagal diganti. Silakan coba lagi.',
                        tone: 'danger',
                    });
                },
                onFinish: () => {
                    setReplacing(false);
                },
            },
        );
    };

    const submitFinalize = (confirmSimilar = false) => {
        setProcessing(true);
        setToast(null);

        const endpoint = isReceipt ? `/dokumen/kwitansi/${document.id}/finalkan` : `/dokumen/${document.id}/finalkan`;

        router.post(
            endpoint,
            confirmSimilar ? { confirm_similar: true } : {},
            {
                preserveScroll: true,
                onSuccess: () => {
                    setConfirmOpen(false);
                    setFinalizeSimilarMessage(null);
                },
                onError: (serverErrors) => {
                    const failure = serverErrors as Record<string, string>;

                    if (failure.similar) {
                        setConfirmOpen(false);
                        setFinalizeSimilarMessage(failure.similar);
                        return;
                    }

                    setConfirmOpen(false);
                    setToast({
                        message:
                            failure.document ??
                            failure.payment ??
                            'Dokumen gagal difinalkan. Silakan coba lagi.',
                        tone: 'danger',
                    });
                },
                onFinish: () => {
                    setProcessing(false);
                },
            },
        );
    };

    const subtitleParts: string[] = [];

    if (document.client?.name) {
        subtitleParts.push(document.client.name);
    }

    if (document.subject) {
        subtitleParts.push(document.subject);
    }

    if (document.issued_on) {
        subtitleParts.push(`${document.type === 'receipt' ? 'Tanggal' : 'Terbit'} ${formatTanggal(document.issued_on)}`);
    }

    if (document.due_on) {
        subtitleParts.push(`Jatuh tempo ${formatTanggal(document.due_on)}`);
    }

    if (document.valid_until) {
        subtitleParts.push(`Berlaku sampai ${formatTanggal(document.valid_until)}`);
    }

    const dialogTitle = isRefinalize
        ? `Finalkan ulang ${typeLabel} ini?`
        : `Finalkan ${typeLabel} ini?`;
    const dialogDescription = isRefinalize
        ? `Dokumen akan difinalkan ulang dengan nomor yang sama, dikunci kembali, dan PDF versi baru dibuat. Setelah difinalkan, isi ${typeLabel} tidak bisa diubah tanpa membuka kunci.`
        : `Dokumen akan diberi nomor resmi, dikunci, dan PDF-nya dibuat. Setelah difinalkan, isi ${typeLabel} tidak bisa diubah tanpa membuka kunci.`;
    const dialogConfirmLabel = isRefinalize
        ? `Ya, finalkan ulang ${typeLabel}`
        : `Ya, finalkan ${typeLabel}`;

    return (
        <AppLayout reviewCount={nav.reviewCount} currentPath="/dokumen" user={auth.user}>
            <div className="mb-4">
                <Link href="/dokumen" className="text-sm font-medium text-primary hover:underline">
                    ← Kembali ke dokumen
                </Link>
            </div>

            <header className="mb-6 flex flex-col gap-4 lg:flex-row lg:items-start lg:justify-between">
                <div className="min-w-0">
                    <div className="flex flex-wrap items-center gap-2">
                        <h1 className="text-page-title text-text">{document.display_number}</h1>
                        {document.locked ? <LockIcon /> : null}
                        <StatusBadge status={document.status} />
                    </div>
                    {subtitleParts.length > 0 ? (
                        <p className="mt-1 text-sm text-text-muted">{subtitleParts.join(' · ')}</p>
                    ) : null}
                </div>

                <div className="flex flex-wrap items-center gap-2">
                    {document.can_edit ? (
                        <Link
                            href={
                                document.type === 'receipt'
                                    ? `/dokumen/kwitansi/${document.id}/ubah`
                                    : `/dokumen/${document.id}/ubah`
                            }
                            className="inline-flex min-h-[44px] items-center justify-center rounded-control border border-outline-input bg-surface px-4 text-label text-text transition-colors duration-150 hover:bg-surface-muted"
                        >
                            {document.is_unlocked ? 'Ubah dokumen' : 'Ubah draft'}
                        </Link>
                    ) : null}

                    {document.can_finalize ? (
                        <Button onClick={() => setConfirmOpen(true)} disabled={processing}>
                            {actionLabel}
                        </Button>
                    ) : null}

                    {canRecordPayment ? (
                        <Button onClick={() => setPaymentOpen(true)} disabled={paymentProcessing}>
                            Catat pembayaran
                        </Button>
                    ) : null}

                    {canCreateReceipt ? (
                        <Button variant="secondary" onClick={() => setReceiptDialogOpen(true)} disabled={receiptProcessing}>
                            Buat kwitansi
                        </Button>
                    ) : null}

                    {canMarkWaiting ? (
                        <Button variant="secondary" onClick={submitMarkWaiting} loading={markingWaiting}>
                            Tandai menunggu cair
                        </Button>
                    ) : null}

                    <a
                        href={download_url}
                        target="_blank"
                        rel="noreferrer"
                        className="inline-flex min-h-[44px] items-center justify-center rounded-control border border-outline-input bg-surface px-4 text-label text-text transition-colors duration-150 hover:bg-surface-muted"
                    >
                        Unduh PDF
                    </a>

                    {canUnlock ? (
                        <Button variant="secondary" onClick={() => setUnlockOpen(true)}>
                            Buka kunci
                        </Button>
                    ) : null}

                    {!document.is_draft && !document.is_unlocked ? (
                        <Button
                            variant="secondary"
                            disabled={!canReplace}
                            title={canReplace ? undefined : replaceBlockedTitle}
                            onClick={() => {
                                if (canReplace) {
                                    setReplaceOpen(true);
                                }
                            }}
                        >
                            Ganti dengan dokumen baru
                        </Button>
                    ) : null}

                    {!document.is_draft && (isInvoice || isReceipt) ? (
                        <Button
                            variant="danger"
                            disabled={!canCancelDocument}
                            title={
                                canCancelDocument
                                    ? undefined
                                    : isReceipt
                                      ? 'Kwitansi hanya dapat dibatalkan bila berstatus Terbit dan tidak sedang dibuka kuncinya.'
                                      : 'Invoice hanya dapat dibatalkan bila berstatus Terkirim atau Menunggu Cair dan belum ada pembayaran bersih.'
                            }
                            onClick={() => {
                                if (canCancelDocument) {
                                    setCancelOpen(true);
                                }
                            }}
                        >
                            {isReceipt ? 'Batalkan kwitansi' : 'Batalkan invoice'}
                        </Button>
                    ) : null}
                </div>
            </header>

            {isReceipt && document.payment_warning ? (
                <div
                    role="alert"
                    className="mb-6 rounded-card border border-danger-fg/30 bg-danger-bg p-4 text-sm text-danger-fg"
                >
                    {document.payment_warning}
                </div>
            ) : null}

            {document.is_unlocked ? (
                <div
                    role="status"
                    className="mb-6 rounded-card border border-outline bg-surface-muted p-4 text-sm text-text"
                >
                    <p className="font-medium">
                        Kunci terbuka
                        {document.unlocked_at ? ` sejak ${formatTimestamp(document.unlocked_at)}` : ''}
                        {document.unlocked_by ? ` oleh ${document.unlocked_by}` : ''}.
                    </p>
                    <p className="mt-1 text-text-muted">
                        Sunting isi dokumen lalu klik Finalkan ulang untuk mengunci kembali sebagai versi baru. Nomor
                        dan PDF versi lama tetap tersimpan.
                    </p>
                </div>
            ) : null}

            <div className="grid grid-cols-1 gap-6 lg:grid-cols-3">
                <div className="flex flex-col gap-6 lg:col-span-2">
                    <section className="rounded-card border border-outline bg-surface p-5">
                        <h2 className="mb-4 text-section-title text-text">Rincian {typeLabel}</h2>

                        {isReceipt ? (
                            <dl className="mb-4 grid grid-cols-1 gap-3 rounded-control bg-surface-muted p-4 text-sm sm:grid-cols-3">
                                <div>
                                    <dt className="text-xs text-text-muted">Terima dari</dt>
                                    <dd className="font-medium text-text">
                                        {document.receipt_details?.payer_name ?? document.client?.name ?? '-'}
                                    </dd>
                                </div>
                                <div>
                                    <dt className="text-xs text-text-muted">Kategori</dt>
                                    <dd className="font-medium text-text">
                                        {document.receipt_details?.category
                                            ? (RECEIPT_CATEGORY_LABEL[document.receipt_details.category] ??
                                              document.receipt_details.category)
                                            : '-'}
                                    </dd>
                                </div>
                                <div>
                                    <dt className="text-xs text-text-muted">Metode pembayaran</dt>
                                    <dd className="font-medium text-text">
                                        {paymentMethodLabel(document.receipt_details?.method)}
                                    </dd>
                                </div>
                            </dl>
                        ) : null}

                        {!isReceipt || items.length > 0 ? (
                        <div className="overflow-x-auto">
                            <table className="w-full text-sm">
                                <thead>
                                    <tr className="border-b border-outline text-left text-xs text-text-muted">
                                        <th className="py-2 pr-3 font-medium">Uraian</th>
                                        <th className="py-2 pr-3 text-right font-medium">Jumlah</th>
                                        <th className="py-2 pr-3 text-right font-medium">Harga</th>
                                        <th className="py-2 text-right font-medium">Subtotal</th>
                                    </tr>
                                </thead>
                                <tbody>
                                    {items.map((item, index) => (
                                        <tr key={`${item.position}-${index}`} className="border-b border-outline/60">
                                            <td className="py-2 pr-3 text-text">{item.description}</td>
                                            <td className="whitespace-nowrap py-2 pr-3 text-right text-text">
                                                {formatQty(item.qty)}
                                                {item.unit ? ` ${item.unit}` : ''}
                                            </td>
                                            <td className="whitespace-nowrap py-2 pr-3 text-right text-text">
                                                {formatRupiah(item.unit_price)}
                                            </td>
                                            <td className="whitespace-nowrap py-2 text-right text-text">
                                                {formatRupiah(item.amount)}
                                            </td>
                                        </tr>
                                    ))}
                                </tbody>
                            </table>
                        </div>
                        ) : null}

                        <dl className="mt-4 space-y-2 text-sm">
                            <div className="flex items-center justify-between gap-4">
                                <dt className="text-text-muted">Total</dt>
                                <dd className="font-medium text-text">{formatRupiah(totals.total)}</dd>
                            </div>
                            {isInvoice ? (
                                <>
                                    <div className="flex items-center justify-between gap-4">
                                        <dt className="text-text-muted">Sudah dibayar (bersih)</dt>
                                        <dd className="text-text">{formatRupiah(payment_summary.net)}</dd>
                                    </div>
                                    <div className="flex items-center justify-between gap-4 border-t border-outline pt-2">
                                        <dt className="font-medium text-text">Sisa tagihan</dt>
                                        <dd className="text-lg font-semibold text-text">
                                            {formatRupiah(sisaDisplay)}
                                        </dd>
                                    </div>
                                    {hasCredit ? (
                                        <div className="flex items-center justify-between gap-4">
                                            <dt className="text-text-muted">Kredit klien</dt>
                                            <dd className="font-medium text-text">{formatRupiah(kreditDisplay)}</dd>
                                        </div>
                                    ) : null}
                                </>
                            ) : null}
                        </dl>
                    </section>

                    {isReceipt ? (
                        <section className="rounded-card border border-outline bg-surface p-5">
                            <div className="mb-4 flex flex-wrap items-center justify-between gap-2">
                                <h2 className="text-section-title text-text">Pembayaran dirujuk</h2>
                                <p className="text-xs text-text-muted">
                                    {receipt_payments.length} pembayaran tercatat
                                </p>
                            </div>

                            {document.payment_warning ? (
                                <p role="alert" className="mb-4 rounded-control border border-danger-fg/30 bg-danger-bg p-3 text-sm text-danger-fg">
                                    {document.payment_warning}
                                </p>
                            ) : null}

                            {receipt_payments.length === 0 ? (
                                <p className="text-sm text-text-muted">
                                    Kwitansi ini tidak merujuk pembayaran tercatat (kwitansi lama atau dibatalkan).
                                </p>
                            ) : (
                                <ul className="flex flex-col gap-3">
                                    {receipt_payments.map((payment) => (
                                        <li key={payment.id} className="border-b border-outline/60 pb-3 text-sm last:border-b-0 last:pb-0">
                                            <div className="flex flex-wrap items-center justify-between gap-2">
                                                <span className="font-medium text-text">
                                                    {formatRupiah(payment.amount)} &middot; {payment.label}
                                                </span>
                                                <span className="text-text-muted">{formatTanggalTabel(payment.paid_on)}</span>
                                            </div>
                                            <p className="mt-1 text-xs text-text-muted">
                                                {paymentMethodLabel(payment.method)}
                                                {payment.invoice_number ? ` \u00b7 Invoice ${payment.invoice_number}` : ''}
                                                {payment.notes ? ` \u00b7 ${payment.notes}` : ''}
                                            </p>
                                            {payment.reversed ? (
                                                <p className="mt-1 text-xs font-medium text-danger-fg">
                                                    Pembayaran telah dibalik
                                                    {payment.reversal ? ` pada ${formatTanggalTabel(payment.reversal.paid_on)}` : ''}
                                                    {payment.reversal?.notes ? `: ${payment.reversal.notes}` : ''}
                                                </p>
                                            ) : null}
                                        </li>
                                    ))}
                                </ul>
                            )}

                            <p className="mt-4 border-t border-outline pt-3 text-xs text-text-muted">
                                Pembatalan kwitansi tidak membalik pembayaran. Bila dana dikembalikan, balikkan pembayaran
                                lewat halaman invoice terkait; kwitansi tetap berlaku sebagai dokumen historis.
                            </p>
                        </section>
                    ) : null}

                    {isInvoice ? (
                        <section className="rounded-card border border-outline bg-surface p-5">
                            <div className="mb-4 flex flex-wrap items-center justify-between gap-2">
                                <h2 className="text-section-title text-text">Pembayaran</h2>
                                <p className="text-xs text-text-muted">
                                    Bersih {formatRupiah(payment_summary.net)} dari {payments.length} entri
                                </p>
                            </div>

                            <PaymentTimeline
                                payments={payments}
                                canReverse={canReversePayments}
                                reversingId={reverseTarget?.id ?? null}
                                onReverse={(payment) => setReverseTarget(payment)}
                            />

                            <p className="mt-4 border-t border-outline pt-3 text-xs text-text-muted">
                                Koreksi tidak menghapus entri. Pembayaran yang salah dicatat ulang lewat entri pembalik.
                            </p>
                        </section>
                    ) : null}
                </div>

                <aside className="flex flex-col gap-6">
                    <section className="rounded-card border border-outline bg-surface p-5">
                        <h2 className="mb-3 text-section-title text-text">Status dokumen</h2>
                        <p className="mb-3 text-xs text-text-muted">
                            {document.is_draft
                                ? 'Draft belum difinalkan. Nomor resmi diberikan saat Finalkan.'
                                : document.is_unlocked
                                  ? `Kunci terbuka${document.unlocked_at ? ` sejak ${formatTimestamp(document.unlocked_at)}` : ''}. Finalkan ulang untuk mengunci kembali.`
                                  : `Terkunci sejak difinalkan${document.finalized_at ? ` ${formatTimestamp(document.finalized_at)}` : ''}.`}
                        </p>
                        <dl className="space-y-2 text-sm">
                            <div className="flex items-center justify-between gap-3">
                                <dt className="text-text-muted">Nomor resmi</dt>
                                <dd className="text-right font-medium text-text">{document.number ?? 'Belum ada'}</dd>
                            </div>
                            {document.due_on ? (
                                <div className="flex items-center justify-between gap-3">
                                    <dt className="text-text-muted">Jatuh tempo</dt>
                                    <dd className="text-right font-medium text-text">{formatTanggal(document.due_on)}</dd>
                                </div>
                            ) : null}
                            {document.valid_until ? (
                                <div className="flex items-center justify-between gap-3">
                                    <dt className="text-text-muted">Berlaku sampai</dt>
                                    <dd className="text-right font-medium text-text">{formatTanggal(document.valid_until)}</dd>
                                </div>
                            ) : null}
                            {document.finalized_by ? (
                                <div className="flex items-center justify-between gap-3">
                                    <dt className="text-text-muted">Difinalkan oleh</dt>
                                    <dd className="text-right text-text">{document.finalized_by}</dd>
                                </div>
                            ) : null}
                        </dl>
                    </section>

                    {margin ? <MarginPanel margin={margin} /> : null}

                    <section className="rounded-card border border-outline bg-surface p-5">
                        <h2 className="mb-3 text-section-title text-text">Riwayat versi</h2>
                        {versions.length === 0 ? (
                            <p className="text-sm text-text-muted">Belum ada riwayat versi.</p>
                        ) : (
                            <ul className="space-y-3">
                                {versions.map((version) => (
                                    <li key={`${version.version}-${version.label}`} className="flex gap-3 text-sm">
                                        <span className="w-6 shrink-0 text-xs font-medium text-primary">
                                            v{version.version}
                                        </span>
                                        <div className="min-w-0 flex-1">
                                            <p className="font-medium text-text">{version.label}</p>
                                            <p className="text-xs text-text-muted">
                                                {formatTimestamp(version.created_at)}
                                                {version.actor ? ` · oleh ${version.actor}` : ''}
                                            </p>
                                            {version.download_url ? (
                                                <a
                                                    href={version.download_url}
                                                    target="_blank"
                                                    rel="noreferrer"
                                                    className="mt-1 inline-block text-xs font-medium text-primary hover:underline"
                                                >
                                                    Unduh v{version.version}
                                                </a>
                                            ) : null}
                                        </div>
                                    </li>
                                ))}
                            </ul>
                        )}
                    </section>

                    <section className="rounded-card border border-outline bg-surface p-5">
                        <h2 className="mb-3 text-section-title text-text">Dokumen terkait</h2>
                        <ul className="space-y-2 text-sm">
                            {document.schedule ? (
                                <li className="text-text">
                                    Jadwal {document.schedule.code}
                                    {document.schedule.location ? ` · ${document.schedule.location}` : ''}
                                </li>
                            ) : null}
                            {document.client ? (
                                <li>
                                    <Link
                                        href={`/klien/${document.client.id}`}
                                        className="text-text hover:text-primary hover:underline"
                                    >
                                        Klien {document.client.name}
                                    </Link>
                                </li>
                            ) : null}
                            {document.contact ? (
                                <li className="text-text-muted">Kontak {document.contact.name}</li>
                            ) : null}
                            {!document.schedule && !document.client && !document.contact ? (
                                <li className="text-text-muted">Tidak ada dokumen terkait.</li>
                            ) : null}
                        </ul>
                    </section>
                </aside>
            </div>

            {document.can_finalize ? (
                <ConfirmDialog
                    open={confirmOpen}
                    title={dialogTitle}
                    description={dialogDescription}
                    confirmLabel={dialogConfirmLabel}
                    processing={processing}
                    onConfirm={() => submitFinalize(false)}
                    onCancel={() => {
                        if (!processing) {
                            setConfirmOpen(false);
                        }
                    }}
                >
                    <div className="mt-4 rounded-control bg-surface-muted p-4 text-sm">
                        <dl className="space-y-2">
                            <div className="flex items-center justify-between gap-4">
                                <dt className="text-text-muted">Klien</dt>
                                <dd className="text-right font-medium text-text">{document.client?.name ?? '-'}</dd>
                            </div>
                            <div className="flex items-center justify-between gap-4">
                                <dt className="text-text-muted">Total</dt>
                                <dd className="text-right font-semibold text-text">{formatRupiah(document.total)}</dd>
                            </div>
                            {document.due_on ? (
                                <div className="flex items-center justify-between gap-4">
                                    <dt className="text-text-muted">Jatuh tempo</dt>
                                    <dd className="text-right font-medium text-text">{formatTanggal(document.due_on)}</dd>
                                </div>
                            ) : null}
                        </dl>
                    </div>
                    <p className="mt-4 text-sm text-text-muted">
                        {isRefinalize
                            ? `Tindakan ini memakai nomor tetap ${document.number ?? '-'} dan membuat versi PDF baru. Pastikan data klien dan nominal sudah benar.`
                            : `Tindakan ini memakai nomor urut berikutnya, ${next_number ?? 'otomatis'}, dan tidak bisa dibatalkan. Pastikan data klien dan nominal sudah benar.`}
                    </p>
                </ConfirmDialog>
            ) : null}

            {canUnlock ? (
                <ConfirmDialog
                    open={unlockOpen}
                    title={`Buka kunci ${typeLabel} ini?`}
                    description={`Membuka kunci ${document.display_number} akan menaikkan versi dan mencatat alasan di audit. Isi ${typeLabel} dapat disunting lalu difinalkan ulang sebagai versi baru tanpa mengubah nomor.`}
                    confirmLabel={`Ya, buka kunci ${typeLabel}`}
                    processing={unlocking}
                    requireReason
                    reasonLabel="Alasan buka kunci"
                    reasonRequiredMessage="Alasan wajib diisi minimal 10 karakter."
                    reasonMinLength={10}
                    onConfirm={submitUnlock}
                    onCancel={() => {
                        if (!unlocking) {
                            setUnlockOpen(false);
                        }
                    }}
                >
                    <div className="mt-4 rounded-control bg-surface-muted p-4 text-sm">
                        <dl className="space-y-2">
                            <div className="flex items-center justify-between gap-4">
                                <dt className="text-text-muted">Nomor</dt>
                                <dd className="text-right font-medium text-text">{document.number ?? '-'}</dd>
                            </div>
                            <div className="flex items-center justify-between gap-4">
                                <dt className="text-text-muted">Klien</dt>
                                <dd className="text-right font-medium text-text">{document.client?.name ?? '-'}</dd>
                            </div>
                            <div className="flex items-center justify-between gap-4">
                                <dt className="text-text-muted">Total</dt>
                                <dd className="text-right font-semibold text-text">{formatRupiah(document.total)}</dd>
                            </div>
                        </dl>
                        <p className="mt-3 text-xs text-text-muted">
                            Akibat: kunci terbuka sampai difinalkan ulang. PDF dan snapshot versi lama tidak ditimpa atau
                            dihapus.
                        </p>
                    </div>
                </ConfirmDialog>
            ) : null}

            {!document.is_draft && !document.is_unlocked ? (
                <ConfirmDialog
                    open={replaceOpen}
                    title={`Ganti ${typeLabel} ini dengan dokumen baru?`}
                    description={`Dokumen baru dibuat sebagai Draft salinan isi tanpa nomor. ${document.display_number} milik ${document.client?.name ?? document.receipt_details?.payer_name ?? 'klien'} senilai ${formatRupiah(document.total)} akan ditandai ${document.type === 'quote' ? 'Ditolak' : 'Dibatalkan'} dan tetap tersimpan.`}
                    confirmLabel="Ya, ganti dengan dokumen baru"
                    variant="danger"
                    processing={replacing}
                    requireReason
                    reasonLabel="Alasan penggantian"
                    reasonRequiredMessage="Alasan wajib diisi minimal 10 karakter."
                    reasonMinLength={10}
                    onConfirm={submitReplace}
                    onCancel={() => {
                        if (!replacing) {
                            setReplaceOpen(false);
                        }
                    }}
                >
                    <div className="mt-4 rounded-control bg-surface-muted p-4 text-xs text-text-muted">
                        Nomor baru diberikan saat dokumen Draft baru difinalkan. Tindakan ini dicatat di audit.
                    </div>
                </ConfirmDialog>
            ) : null}

            {canRecordPayment ? (
                <PaymentForm
                    open={paymentOpen}
                    sisa={sisaDisplay}
                    today={today}
                    processing={paymentProcessing}
                    serverErrors={paymentServerErrors}
                    onCancel={() => {
                        if (!paymentProcessing) {
                            setPaymentOpen(false);
                            setPaymentServerErrors({});
                        }
                    }}
                    onSubmit={(payload) => submitPayment(payload)}
                />
            ) : null}

            <OverpaymentDialog
                open={overpaymentMessage !== null}
                message={overpaymentMessage ?? ''}
                processing={paymentProcessing}
                onConfirm={() => {
                    if (lastPaymentPayload) {
                        submitPayment(lastPaymentPayload, { asOverpayment: true });
                    }
                }}
                onCancel={() => {
                    if (!paymentProcessing) {
                        setOverpaymentMessage(null);
                    }
                }}
            />

            <ConfirmDialog
                open={similarMessage !== null}
                title="Pembayaran mirip terdeteksi"
                description={similarMessage ?? ''}
                confirmLabel="Tetap simpan"
                cancelLabel="Batal"
                processing={paymentProcessing}
                onConfirm={() => {
                    if (lastPaymentPayload) {
                        submitPayment(lastPaymentPayload, { confirmSimilar: true });
                    }
                }}
                onCancel={() => {
                    if (!paymentProcessing) {
                        setSimilarMessage(null);
                    }
                }}
            />

            <ConfirmDialog
                open={reverseTarget !== null}
                title="Balikkan pembayaran ini?"
                description={
                    reverseTarget
                        ? `Pembayaran ${formatRupiah(reverseTarget.amount)} akan dikoreksi lewat entri pembalik. Entri asli tidak dihapus dan status invoice dihitung ulang.`
                        : ''
                }
                confirmLabel="Ya, balikkan pembayaran"
                variant="danger"
                processing={reversing}
                requireReason
                reasonLabel="Alasan pembalikan"
                reasonRequiredMessage="Alasan wajib diisi minimal 10 karakter."
                reasonMinLength={10}
                onConfirm={submitReverse}
                onCancel={() => {
                    if (!reversing) {
                        setReverseTarget(null);
                    }
                }}
            />

            {!document.is_draft && (isInvoice || isReceipt) ? (
                <ConfirmDialog
                    open={cancelOpen}
                    title={isReceipt ? 'Batalkan kwitansi ini?' : 'Batalkan invoice ini?'}
                    description={
                        isReceipt
                            ? `Kwitansi ${document.display_number} akan ditandai Dibatalkan. Nomor dan dokumen tetap tersimpan. Pembayaran yang dirujuk tidak dibalik otomatis; balikkan pembayaran secara terpisah bila dana dikembalikan.`
                            : `Invoice ${document.display_number} akan ditandai Dibatalkan. Nomor dan dokumen tetap tersimpan.`
                    }
                    confirmLabel={isReceipt ? 'Ya, batalkan kwitansi' : 'Ya, batalkan invoice'}
                    variant="danger"
                    processing={cancelling}
                    requireReason
                    reasonLabel="Alasan pembatalan"
                    reasonRequiredMessage="Alasan wajib diisi."
                    onConfirm={submitCancel}
                    onCancel={() => {
                        if (!cancelling) {
                            setCancelOpen(false);
                        }
                    }}
                />
            ) : null}

            <ConfirmDialog
                open={finalizeSimilarMessage !== null}
                title="Pembayaran mirip terdeteksi"
                description={finalizeSimilarMessage ?? ''}
                confirmLabel="Tetap simpan"
                cancelLabel="Batal"
                processing={processing}
                onConfirm={() => submitFinalize(true)}
                onCancel={() => {
                    if (!processing) {
                        setFinalizeSimilarMessage(null);
                    }
                }}
            />

            <ReceiptFromPaymentsDialog
                open={receiptDialogOpen}
                invoiceNumber={document.number}
                payments={receiptable_payments}
                defaultIssuedOn={today}
                processing={receiptProcessing}
                serverErrors={receiptServerErrors}
                onCancel={() => {
                    if (!receiptProcessing) {
                        setReceiptDialogOpen(false);
                        setReceiptServerErrors({});
                    }
                }}
                onSubmit={submitReceiptFromPayments}
            />

            <Toast
                message={toast?.message ?? flashWarning ?? flashStatus ?? errors?.document ?? errors?.reason ?? null}
                tone={toast?.tone ?? (errors?.document || errors?.reason ? 'danger' : flashWarning ? 'info' : 'success')}
                onClose={() => {
                    setToast(null);
                }}
            />
        </AppLayout>
    );
}
