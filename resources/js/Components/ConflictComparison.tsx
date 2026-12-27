import ReplayComparison from './ReplayComparison';
import type { ReplayComparisonData } from './ReplayComparison';
import Button from './Button';

export interface ConflictComparisonRow {
    label: string;
    old: string;
    new: string;
    changed: boolean;
}

export interface ConflictOption {
    value: string;
    label: string;
    is_default: boolean;
    warning: string | null;
}

export interface ConflictComparisonData {
    rows: ConflictComparisonRow[];
    replay: ReplayComparisonData | null;
}

interface ConflictComparisonProps {
    kind: string;
    comparison: ConflictComparisonData;
    options: ConflictOption[];
    processing?: boolean;
    onResolve: (option: string) => void;
}

export default function ConflictComparison({
    kind,
    comparison,
    options,
    processing = false,
    onResolve,
}: ConflictComparisonProps) {
    const replay = comparison.replay;
    const rows = comparison.rows ?? [];

    return (
        <div className="flex flex-col gap-4" data-testid="conflict-comparison">
            {kind === 'K2' && replay ? (
                <ReplayComparison preview={replay} showActions={false} />
            ) : (
                <div className="grid grid-cols-1 gap-4 md:grid-cols-2" data-testid="conflict-side-by-side">
                    <section
                        aria-label="Data lama"
                        className="rounded-card border border-outline bg-surface p-4"
                        data-testid="conflict-old"
                    >
                        <h3 className="flex items-center gap-2 border-b border-outline pb-3 text-section-title text-text">
                            <span>Data lama</span>
                            <span className="rounded-pill bg-neutral-bg px-2 py-0.5 text-xs font-medium text-neutral-fg">
                                Lama
                            </span>
                        </h3>

                        {rows.length === 0 ? (
                            <p className="pt-4 text-sm text-text-muted">Tidak ada rincian data lama.</p>
                        ) : (
                            <dl className="flex flex-col pt-2">
                                {rows.map((row, index) => (
                                    <div
                                        key={`old-${index}-${row.label}`}
                                        data-changed={row.changed ? 'true' : undefined}
                                        className={`px-2 py-2 ${row.changed ? 'rounded-card bg-surface-muted' : ''}`}
                                    >
                                        <dt className="flex items-center gap-2 text-[13px] leading-[18px] text-text-muted">
                                            <span>{row.label}</span>
                                            {row.changed ? (
                                                <span className="rounded-pill bg-warning-bg px-1.5 py-0.5 text-[11px] font-medium text-warning-fg">
                                                    Berbeda
                                                </span>
                                            ) : null}
                                        </dt>
                                        <dd className="mt-0.5 break-words text-[15px] leading-[22px] font-medium text-text">
                                            {row.old || '-'}
                                        </dd>
                                    </div>
                                ))}
                            </dl>
                        )}
                    </section>

                    <section
                        aria-label="Data baru"
                        className="rounded-card border border-outline bg-surface p-4"
                        data-testid="conflict-new"
                    >
                        <h3 className="flex items-center gap-2 border-b border-outline pb-3 text-section-title text-text">
                            <span>Data baru</span>
                            <span className="rounded-pill bg-accent-soft px-2 py-0.5 text-xs font-medium text-accent-strong">
                                Usulan
                            </span>
                        </h3>

                        {rows.length === 0 ? (
                            <p className="pt-4 text-sm text-text-muted">Tidak ada rincian data baru.</p>
                        ) : (
                            <dl className="flex flex-col gap-1 pt-2">
                                {rows.map((row, index) => (
                                    <div
                                        key={`new-${index}-${row.label}`}
                                        data-changed={row.changed ? 'true' : undefined}
                                        className={`px-2 py-2 ${
                                            row.changed ? 'rounded-card bg-accent-soft' : ''
                                        }`}
                                    >
                                        <dt className="text-[13px] leading-[18px] text-text-muted">{row.label}</dt>
                                        <dd
                                            className={`mt-0.5 break-words text-[15px] leading-[22px] ${
                                                row.changed
                                                    ? 'font-semibold text-accent-strong'
                                                    : 'font-medium text-text'
                                            }`}
                                        >
                                            {row.new || '-'}
                                        </dd>
                                    </div>
                                ))}
                            </dl>
                        )}
                    </section>
                </div>
            )}

            <section aria-label="Pilihan penyelesaian bentrok" className="flex flex-col gap-2">
                <h3 className="text-label font-semibold text-text">Pilih penyelesaian</h3>
                {options.length === 0 ? (
                    <p className="rounded-card border border-outline bg-surface-muted px-3 py-2 text-sm text-text-muted">
                        Belum ada opsi penyelesaian untuk kasus ini.
                    </p>
                ) : (
                    <div className="flex flex-col gap-2">
                        {options.map((option) => (
                            <div key={option.value} className="flex flex-col gap-1">
                                <Button
                                    variant={option.is_default ? 'primary' : 'secondary'}
                                    className="justify-start text-left"
                                    disabled={processing}
                                    data-option={option.value}
                                    onClick={() => onResolve(option.value)}
                                >
                                    <span className="flex flex-wrap items-center gap-2">
                                        <span className="font-mono text-xs opacity-80">{option.value}</span>
                                        <span>{option.label}</span>
                                        {option.is_default ? (
                                            <span className="rounded-pill bg-surface/20 px-2 py-0.5 text-[11px] font-semibold">
                                                Disarankan
                                            </span>
                                        ) : null}
                                    </span>
                                </Button>
                                {option.warning ? (
                                    <p
                                        role="alert"
                                        data-warning="true"
                                        className="rounded-card border border-warning-fg/30 bg-warning-bg px-3 py-2 text-xs text-warning-fg"
                                    >
                                        {option.warning}
                                    </p>
                                ) : null}
                            </div>
                        ))}
                    </div>
                )}
            </section>
        </div>
    );
}
