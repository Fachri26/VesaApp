import { formatRupiah } from '../../lib/format';

export interface MarginItem {
    position: number;
    description: string;
    type: string;
    qty: string;
    unit_price: number;
    revenue: number;
    cost: number;
    margin: number;
    margin_percent: string | null;
    has_cost: boolean;
}

export interface MarginData {
    document_id: number;
    items: MarginItem[];
    subtotal: number;
    discount: number;
    total_modal: number;
    dasar: number;
    laba_kotor: number;
    persen: string | null;
}

function percentLabel(value: string | null): string {
    return value === null || value === '' ? '-' : `${value}%`;
}

export default function MarginPanel({ margin }: { margin: MarginData }) {
    return (
        <section className="rounded-card border border-outline bg-surface p-5" aria-label="Margin internal">
            <div className="mb-3 flex flex-col gap-1">
                <h2 className="text-section-title text-text">Margin internal</h2>
                <p className="text-xs font-medium text-warning-fg">Internal &mdash; tidak dicetak di dokumen</p>
            </div>

            {margin.items.length === 0 ? (
                <p className="text-sm text-text-muted">Belum ada item untuk dihitung marginnya.</p>
            ) : (
                <div className="overflow-x-auto">
                    <table className="w-full text-sm">
                        <thead>
                            <tr className="border-b border-outline text-left text-xs text-text-muted">
                                <th className="py-2 pr-3 font-medium">Item</th>
                                <th className="py-2 pr-3 text-right font-medium">Harga jual</th>
                                <th className="py-2 pr-3 text-right font-medium">Modal</th>
                                <th className="py-2 pr-3 text-right font-medium">Margin</th>
                                <th className="py-2 text-right font-medium">%</th>
                            </tr>
                        </thead>
                        <tbody>
                            {margin.items.map((item, index) => (
                                <tr key={`${item.position}-${index}`} className="border-b border-outline/60 align-top">
                                    <td className="py-2 pr-3 text-text">
                                        <span className="block font-medium">{item.description}</span>
                                        <span className="block text-xs text-text-muted">
                                            {item.qty} &times; {formatRupiah(item.unit_price)}
                                        </span>
                                    </td>
                                    <td className="whitespace-nowrap py-2 pr-3 text-right tabular-nums text-text">
                                        {formatRupiah(item.revenue)}
                                    </td>
                                    <td className="whitespace-nowrap py-2 pr-3 text-right tabular-nums text-text">
                                        {item.has_cost ? (
                                            formatRupiah(item.cost)
                                        ) : (
                                            <span className="text-xs text-text-muted">belum ada modal</span>
                                        )}
                                    </td>
                                    <td className="whitespace-nowrap py-2 pr-3 text-right tabular-nums text-text">
                                        {formatRupiah(item.margin)}
                                    </td>
                                    <td className="whitespace-nowrap py-2 text-right tabular-nums text-text">
                                        {percentLabel(item.margin_percent)}
                                    </td>
                                </tr>
                            ))}
                        </tbody>
                    </table>
                </div>
            )}

            <dl className="mt-4 space-y-2 border-t border-outline pt-3 text-sm">
                <div className="flex items-center justify-between gap-4">
                    <dt className="text-text-muted">Total modal</dt>
                    <dd className="tabular-nums text-text">{formatRupiah(margin.total_modal)}</dd>
                </div>
                <div className="flex items-center justify-between gap-4">
                    <dt className="text-text-muted">
                        Dasar (setelah diskon {formatRupiah(margin.discount)})
                    </dt>
                    <dd className="tabular-nums text-text">{formatRupiah(margin.dasar)}</dd>
                </div>
                <div className="flex items-center justify-between gap-4">
                    <dt className="font-medium text-text">Laba kotor</dt>
                    <dd className="tabular-nums font-semibold text-text">{formatRupiah(margin.laba_kotor)}</dd>
                </div>
                <div className="flex items-center justify-between gap-4">
                    <dt className="text-text-muted">Persen laba kotor</dt>
                    <dd className="tabular-nums text-text">{percentLabel(margin.persen)}</dd>
                </div>
            </dl>
        </section>
    );
}
