import Button from '../Button';
import { formatJamWib, formatRupiah, formatTanggal, formatTanggalTabel } from '../../lib/format';

export interface PaymentTimelineRow {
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

const METHOD_LABEL: Record<string, string> = {
    tunai: 'Tunai',
    transfer: 'Transfer bank',
    lainnya: 'Lainnya',
};

function methodLabel(method: string): string {
    return METHOD_LABEL[method] ?? method;
}

interface PaymentTimelineProps {
    payments: PaymentTimelineRow[];
    canReverse: boolean;
    reversingId?: number | null;
    onReverse: (payment: PaymentTimelineRow) => void;
}

export default function PaymentTimeline({ payments, canReverse, reversingId = null, onReverse }: PaymentTimelineProps) {
    if (payments.length === 0) {
        return <p className="text-sm text-text-muted">Belum ada pembayaran tercatat.</p>;
    }

    return (
        <ul className="space-y-4">
            {payments.map((payment) => {
                const negative = payment.is_reversal || payment.reversed;
                const dotClass = negative ? 'bg-danger-solid' : 'bg-success-fg';
                const amountPrefix = payment.is_reversal ? '- ' : '';
                const reversible = canReverse && !payment.is_reversal && !payment.reversed;

                return (
                    <li key={payment.id} className="flex gap-3">
                        <span aria-hidden="true" className={`mt-1.5 h-2 w-2 shrink-0 rounded-full ${dotClass}`} />
                        <div className="min-w-0 flex-1">
                            <div className="flex flex-wrap items-center justify-between gap-2">
                                <p className="text-sm font-medium text-text">
                                    {amountPrefix}
                                    {formatRupiah(payment.amount)} {'\u00b7'} {methodLabel(payment.method)}
                                    {payment.reversed ? ' (dibatalkan)' : ''}
                                </p>
                                <span className="text-xs text-text-muted">{payment.label}</span>
                            </div>
                            <p className="mt-0.5 text-xs text-text-muted">
                                {formatTanggal(payment.paid_on)}
                                {payment.created_at ? ` \u00b7 ${formatJamWib(payment.created_at)}` : ''}
                            </p>
                            {payment.notes ? <p className="mt-0.5 text-xs text-text-muted">{payment.notes}</p> : null}
                            {payment.reversal ? (
                                <p className="mt-0.5 text-xs text-danger-fg">
                                    Pembalik: {payment.reversal.notes ?? 'koreksi'}
                                    {payment.reversal.created_at
                                        ? `, ${formatTanggalTabel(payment.reversal.created_at)} \u00b7 ${formatJamWib(payment.reversal.created_at)}`
                                        : ''}
                                </p>
                            ) : null}
                            {reversible ? (
                                <div className="mt-2">
                                    <Button
                                        variant="secondary"
                                        onClick={() => onReverse(payment)}
                                        loading={reversingId === payment.id}
                                        className="min-h-[36px] px-3 text-xs"
                                    >
                                        Balikkan
                                    </Button>
                                </div>
                            ) : null}
                        </div>
                    </li>
                );
            })}
        </ul>
    );
}
