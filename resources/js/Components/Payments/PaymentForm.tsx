import { useEffect, useId, useState } from 'react';
import Button from '../Button';
import FormField from '../FormField';
import MoneyInput from '../MoneyInput';
import Select from '../Select';
import TextInput from '../TextInput';
import Textarea from '../Textarea';
import { formatRupiah } from '../../lib/format';

export interface PaymentFormPayload {
    paid_on: string;
    amount: string;
    method: string;
    notes: string | null;
}

interface PaymentFormProps {
    open: boolean;
    sisa: string;
    today: string;
    processing?: boolean;
    serverErrors?: Record<string, string>;
    onCancel: () => void;
    onSubmit: (payload: PaymentFormPayload) => void;
}

export default function PaymentForm({
    open,
    sisa,
    today,
    processing = false,
    serverErrors,
    onCancel,
    onSubmit,
}: PaymentFormProps) {
    const titleId = useId();
    const paidOnId = useId();
    const amountId = useId();
    const methodId = useId();
    const customMethodId = useId();
    const notesId = useId();

    const [paidOn, setPaidOn] = useState(today);
    const [amount, setAmount] = useState('');
    const [method, setMethod] = useState('transfer');
    const [customMethod, setCustomMethod] = useState('');
    const [notes, setNotes] = useState('');
    const [errors, setErrors] = useState<Record<string, string>>({});

    useEffect(() => {
        if (open) {
            setPaidOn(today);
            setAmount('');
            setMethod('transfer');
            setCustomMethod('');
            setNotes('');
            setErrors({});
        }
    }, [open, today]);

    useEffect(() => {
        if (serverErrors && Object.keys(serverErrors).length > 0) {
            setErrors(serverErrors);
        }
    }, [serverErrors]);

    if (!open) {
        return null;
    }

    const handleSubmit = () => {
        const nextErrors: Record<string, string> = {};
        const cleanAmount = amount.trim();
        const resolvedMethod = method === 'lainnya' ? customMethod.trim() : method;

        if (paidOn.trim() === '') {
            nextErrors.paid_on = 'Tanggal pembayaran wajib diisi.';
        }

        if (!/^\d+$/.test(cleanAmount) || cleanAmount === '0') {
            nextErrors.amount = 'Nominal pembayaran harus lebih dari 0.';
        }

        if (resolvedMethod === '') {
            nextErrors.method = 'Metode pembayaran wajib diisi.';
        } else if (resolvedMethod.length > 50) {
            nextErrors.method = 'Metode pembayaran maksimal 50 karakter.';
        }

        if (Object.keys(nextErrors).length > 0) {
            setErrors(nextErrors);
            return;
        }

        setErrors({});
        onSubmit({
            paid_on: paidOn,
            amount: cleanAmount,
            method: resolvedMethod,
            notes: notes.trim() === '' ? null : notes.trim(),
        });
    };

    return (
        <div className="fixed inset-0 z-50 flex items-center justify-center bg-black/40 p-4">
            <div
                role="dialog"
                aria-modal="true"
                aria-labelledby={titleId}
                className="max-h-[90vh] w-full max-w-md overflow-y-auto rounded-card border border-outline bg-surface p-6 shadow-sm"
            >
                <h2 id={titleId} className="text-section-title text-text">
                    Catat pembayaran
                </h2>
                <p className="mt-1 text-sm text-text-muted">
                    Sisa tagihan {formatRupiah(sisa)}. Semua nominal dihitung ulang di server.
                </p>

                <div className="mt-4 flex flex-col gap-4">
                    <FormField label="Tanggal pembayaran" htmlFor={paidOnId} required error={errors.paid_on}>
                        <TextInput
                            id={paidOnId}
                            type="date"
                            value={paidOn}
                            max={today}
                            onChange={(event) => setPaidOn(event.target.value)}
                            disabled={processing}
                            invalid={Boolean(errors.paid_on)}
                        />
                    </FormField>

                    <FormField label="Nominal" htmlFor={amountId} required error={errors.amount}>
                        <MoneyInput
                            id={amountId}
                            value={amount}
                            onChange={(digits) => setAmount(digits)}
                            disabled={processing}
                            invalid={Boolean(errors.amount)}
                        />
                    </FormField>

                    <FormField label="Metode pembayaran" htmlFor={methodId} required error={errors.method}>
                        <Select
                            id={methodId}
                            value={method}
                            onChange={(event) => setMethod(event.target.value)}
                            disabled={processing}
                            invalid={Boolean(errors.method)}
                        >
                            <option value="transfer">Transfer bank</option>
                            <option value="tunai">Tunai</option>
                            <option value="lainnya">Lainnya</option>
                        </Select>
                    </FormField>

                    {method === 'lainnya' ? (
                        <FormField label="Metode lainnya" htmlFor={customMethodId} required error={errors.method}>
                            <TextInput
                                id={customMethodId}
                                value={customMethod}
                                maxLength={50}
                                placeholder="Contoh: QRIS"
                                onChange={(event) => setCustomMethod(event.target.value)}
                                disabled={processing}
                                invalid={Boolean(errors.method)}
                            />
                        </FormField>
                    ) : null}

                    <FormField label="Catatan (opsional)" htmlFor={notesId} error={errors.notes}>
                        <Textarea
                            id={notesId}
                            value={notes}
                            maxLength={500}
                            onChange={(event) => setNotes(event.target.value)}
                            disabled={processing}
                            invalid={Boolean(errors.notes)}
                        />
                    </FormField>
                </div>

                {errors.payment ? (
                    <p role="alert" className="mt-3 text-sm text-danger-fg">
                        {errors.payment}
                    </p>
                ) : null}

                <div className="mt-6 flex flex-col-reverse gap-2 sm:flex-row sm:justify-end">
                    <Button variant="secondary" onClick={onCancel} disabled={processing}>
                        Batal
                    </Button>
                    <Button onClick={handleSubmit} loading={processing}>
                        Simpan pembayaran
                    </Button>
                </div>
            </div>
        </div>
    );
}
