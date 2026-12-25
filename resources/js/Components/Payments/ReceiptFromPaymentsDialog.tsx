import { useEffect, useId, useState } from 'react';
import Button from '../Button';
import FormField from '../FormField';
import TextInput from '../TextInput';
import Textarea from '../Textarea';
import { formatRupiah, formatTanggalTabel } from '../../lib/format';

export interface ReceiptablePayment {
    id: number;
    invoice_id: number | null;
    paid_on: string;
    amount: number;
    method: string;
    category: string | null;
    notes: string | null;
    is_overpayment: boolean;
    label: string;
    created_at: string | null;
}

interface ReceiptFromPaymentsDialogProps {
    open: boolean;
    invoiceNumber?: string | null;
    payments: ReceiptablePayment[];
    defaultIssuedOn: string;
    processing?: boolean;
    serverErrors?: Record<string, string>;
    onCancel: () => void;
    onSubmit: (payload: { payment_ids: number[]; issued_on: string; subject: string; notes: string }) => void;
}

const METHOD_LABEL: Record<string, string> = {
    tunai: 'Tunai',
    transfer: 'Transfer bank',
    lainnya: 'Lainnya',
};

function methodLabel(method: string): string {
    return METHOD_LABEL[method] ?? method;
}

export default function ReceiptFromPaymentsDialog({
    open,
    invoiceNumber,
    payments,
    defaultIssuedOn,
    processing = false,
    serverErrors,
    onCancel,
    onSubmit,
}: ReceiptFromPaymentsDialogProps) {
    const titleId = useId();
    const issuedOnId = useId();
    const subjectId = useId();
    const notesId = useId();

    const [selected, setSelected] = useState<number[]>([]);
    const [issuedOn, setIssuedOn] = useState(defaultIssuedOn);
    const [subject, setSubject] = useState('');
    const [notes, setNotes] = useState('');
    const [errors, setErrors] = useState<Record<string, string>>({});

    useEffect(() => {
        if (open) {
            setSelected([]);
            setIssuedOn(defaultIssuedOn);
            setSubject('');
            setNotes('');
            setErrors({});
        }
    }, [open, defaultIssuedOn]);

    useEffect(() => {
        if (serverErrors && Object.keys(serverErrors).length > 0) {
            setErrors(serverErrors);
        }
    }, [serverErrors]);

    if (!open) {
        return null;
    }

    const toggle = (id: number) => {
        setSelected((current) => (current.includes(id) ? current.filter((item) => item !== id) : [...current, id]));
    };

    const totalSelected = payments
        .filter((payment) => selected.includes(payment.id))
        .reduce((sum, payment) => sum + payment.amount, 0);

    const handleSubmit = () => {
        const nextErrors: Record<string, string> = {};

        if (selected.length === 0) {
            nextErrors.payment_ids = 'Pilih minimal satu pembayaran.';
        }

        if (issuedOn.trim() === '') {
            nextErrors.issued_on = 'Tanggal dokumen wajib diisi.';
        }

        if (Object.keys(nextErrors).length > 0) {
            setErrors(nextErrors);
            return;
        }

        setErrors({});
        onSubmit({
            payment_ids: selected,
            issued_on: issuedOn,
            subject: subject.trim(),
            notes: notes.trim(),
        });
    };

    return (
        <div className="fixed inset-0 z-50 flex items-center justify-center bg-black/40 p-4">
            <div
                role="dialog"
                aria-modal="true"
                aria-labelledby={titleId}
                className="max-h-[90vh] w-full max-w-lg overflow-y-auto rounded-card border border-outline bg-surface p-6 shadow-sm"
            >
                <h2 id={titleId} className="text-section-title text-text">
                    Kwitansi dari pembayaran
                </h2>
                <p className="mt-1 text-sm text-text-muted">
                    Pilih satu atau lebih pembayaran invoice{invoiceNumber ? ` ${invoiceNumber}` : ''} yang akan
                    dikwitansi. Kwitansi tidak membuat pembayaran baru.
                </p>

                <div className="mt-4 flex flex-col gap-4">
                    <div>
                        <p className="mb-2 text-label font-medium text-text">Pembayaran tersedia</p>
                        {payments.length === 0 ? (
                            <p className="rounded-control border border-outline bg-surface-muted p-3 text-sm text-text-muted">
                                Belum ada pembayaran yang dapat dikwitansi.
                            </p>
                        ) : (
                            <ul className="flex flex-col gap-2">
                                {payments.map((payment) => {
                                    const checkboxId = `receipt-payment-${payment.id}`;
                                    const checked = selected.includes(payment.id);

                                    return (
                                        <li
                                            key={payment.id}
                                            className="flex items-start gap-3 rounded-control border border-outline p-3 text-sm"
                                        >
                                            <input
                                                id={checkboxId}
                                                type="checkbox"
                                                checked={checked}
                                                disabled={processing}
                                                onChange={() => toggle(payment.id)}
                                                className="mt-1 h-4 w-4"
                                            />
                                            <label htmlFor={checkboxId} className="flex-1 cursor-pointer">
                                                <span className="flex flex-wrap items-center justify-between gap-2">
                                                    <span className="font-medium text-text">
                                                        {formatRupiah(payment.amount)} &middot; {payment.label}
                                                    </span>
                                                    <span className="text-text-muted">
                                                        {formatTanggalTabel(payment.paid_on)}
                                                    </span>
                                                </span>
                                                <span className="mt-0.5 block text-xs text-text-muted">
                                                    {methodLabel(payment.method)}
                                                    {payment.notes ? ` \u00b7 ${payment.notes}` : ''}
                                                </span>
                                            </label>
                                        </li>
                                    );
                                })}
                            </ul>
                        )}
                        {errors.payment_ids ? (
                            <p role="alert" className="mt-2 text-xs text-danger-fg">
                                {errors.payment_ids}
                            </p>
                        ) : null}
                    </div>

                    <div className="rounded-control bg-surface-muted p-3 text-sm">
                        <span className="text-text-muted">Total kwitansi: </span>
                        <span className="font-semibold text-text">{formatRupiah(totalSelected)}</span>
                    </div>

                    <FormField label="Tanggal kwitansi" htmlFor={issuedOnId} required error={errors.issued_on}>
                        <TextInput
                            id={issuedOnId}
                            type="date"
                            value={issuedOn}
                            onChange={(event) => setIssuedOn(event.target.value)}
                            disabled={processing}
                            invalid={Boolean(errors.issued_on)}
                        />
                    </FormField>

                    <FormField
                        label="Untuk pembayaran (opsional)"
                        htmlFor={subjectId}
                        error={errors.subject ?? errors.purpose}
                        hint="Kosongkan untuk memakai ringkasan otomatis DP/Pelunasan pembayaran invoice."
                    >
                        <TextInput
                            id={subjectId}
                            value={subject}
                            maxLength={2000}
                            onChange={(event) => setSubject(event.target.value)}
                            disabled={processing}
                            invalid={Boolean(errors.subject ?? errors.purpose)}
                        />
                    </FormField>

                    <FormField label="Catatan (opsional)" htmlFor={notesId} error={errors.notes}>
                        <Textarea
                            id={notesId}
                            value={notes}
                            maxLength={5000}
                            onChange={(event) => setNotes(event.target.value)}
                            disabled={processing}
                            invalid={Boolean(errors.notes)}
                        />
                    </FormField>
                </div>

                {errors.invoice_id ? (
                    <p role="alert" className="mt-3 text-sm text-danger-fg">
                        {errors.invoice_id}
                    </p>
                ) : null}

                <div className="mt-6 flex flex-col-reverse gap-2 sm:flex-row sm:justify-end">
                    <Button variant="secondary" onClick={onCancel} disabled={processing}>
                        Batal
                    </Button>
                    <Button onClick={handleSubmit} loading={processing} disabled={payments.length === 0}>
                        Buat draft kwitansi
                    </Button>
                </div>
            </div>
        </div>
    );
}
