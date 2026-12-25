import type { ReactNode } from 'react';
import { formatRupiah } from '../../lib/format';

export interface SummaryItemInput {
    qty: string;
    unit_price: string;
}

export interface DocumentTotalsPreview {
    lines: bigint[];
    subtotal: bigint;
    discount: bigint;
    total: bigint;
}

export interface ServerTotals {
    subtotal: number;
    discount: number;
    total: number;
}

function parseQtyScaled(qty: string): bigint {
    const text = qty.trim();

    if (!/^\d+(?:\.\d{0,3})?$/.test(text)) {
        return 0n;
    }

    const [whole, fraction = ''] = text.split('.');
    const padded = `${fraction}000`.slice(0, 3);

    return BigInt(whole === '' ? '0' : whole) * 1000n + BigInt(padded);
}

function parseDigits(value: string): bigint {
    const text = value.trim();

    if (!/^\d+$/.test(text)) {
        return 0n;
    }

    return BigInt(text);
}

/**
 * Pratinjau tampilan dengan algoritma yang sama dengan DocumentCalculator (T-044):
 * qty berskala 1/1000, pembulatan half-up, tanpa float untuk uang.
 * Nilai ini tidak pernah dikirim sebagai total; server selalu menghitung ulang.
 */
export function previewLineAmount(qty: string, unitPrice: string): bigint {
    const lineScaled = parseQtyScaled(qty) * parseDigits(unitPrice);

    return (lineScaled + 500n) / 1000n;
}

export function previewTotals(items: SummaryItemInput[], discountInput: string): DocumentTotalsPreview {
    let exactMilli = 0n;
    const lines: bigint[] = [];

    for (const item of items) {
        const qtyScaled = parseQtyScaled(item.qty);
        const unitPrice = parseDigits(item.unit_price);
        const lineScaled = qtyScaled * unitPrice;

        exactMilli += lineScaled;
        lines.push((lineScaled + 500n) / 1000n);
    }

    const subtotal = (exactMilli + 500n) / 1000n;
    const discount = parseDigits(discountInput);
    const total = subtotal > discount ? subtotal - discount : 0n;

    return { lines, subtotal, discount, total };
}

interface DocumentSummaryProps {
    items: SummaryItemInput[];
    discount: string;
    serverSummary?: ServerTotals | null;
    actions?: ReactNode;
}

export default function DocumentSummary({ items, discount, serverSummary = null, actions }: DocumentSummaryProps) {
    const preview = previewTotals(items, discount);

    const matchesServer =
        serverSummary !== null &&
        BigInt(serverSummary.subtotal) === preview.subtotal &&
        BigInt(serverSummary.discount) === preview.discount &&
        BigInt(serverSummary.total) === preview.total;

    return (
        <section aria-label="Ringkasan total" className="rounded-card border border-outline bg-surface p-4">
            <h2 className="mb-3 text-section-title text-text">Ringkasan</h2>

            <dl className="flex flex-col gap-2">
                <div className="flex items-center justify-between gap-3 text-table">
                    <dt className="text-text-muted">Subtotal</dt>
                    <dd className="tabular-nums text-text" data-testid="summary-subtotal">
                        {formatRupiah(preview.subtotal.toString())}
                    </dd>
                </div>

                {preview.discount > 0n ? (
                    <div className="flex items-center justify-between gap-3 text-table">
                        <dt className="text-text-muted">Diskon</dt>
                        <dd className="tabular-nums text-text" data-testid="summary-discount">
                            {formatRupiah(`-${preview.discount.toString()}`)}
                        </dd>
                    </div>
                ) : null}

                <div className="flex items-center justify-between gap-3 border-t border-outline pt-2">
                    <dt className="text-label font-semibold text-text">Total</dt>
                    <dd className="text-section-title tabular-nums text-text" data-testid="summary-total">
                        {formatRupiah(preview.total.toString())}
                    </dd>
                </div>
            </dl>

            {serverSummary !== null ? (
                <p className="mt-3 text-xs text-text-muted">
                    {matchesServer
                        ? 'Sesuai perhitungan server.'
                        : `Tersimpan di server: ${formatRupiah(serverSummary.total)}. Simpan ulang untuk memperbarui.`}
                </p>
            ) : (
                <p className="mt-3 text-xs text-text-muted">Total dihitung ulang server saat disimpan.</p>
            )}

            {actions ? <div className="mt-4 flex flex-col gap-2">{actions}</div> : null}
        </section>
    );
}
