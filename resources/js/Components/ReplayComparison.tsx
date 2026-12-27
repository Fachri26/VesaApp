import { router } from '@inertiajs/react';
import Button from './Button';

export interface ReplayDiffEntry {
    label: string;
    old: string;
    new: string;
}

export interface ReplayComparisonData {
    entry_id?: number | null;
    entry_type?: string;
    entry_version?: number;
    parse_result_id?: number;
    payload_hash?: string;
    diff: Record<string, ReplayDiffEntry>;
    expires_at?: string;
    type_changed?: boolean;
    conflict_case_id?: number | null;
    pesan_masuk_id?: number | null;
}

interface ReplayComparisonProps {
    preview: ReplayComparisonData;
    processing?: boolean;
    showActions?: boolean;
    confirmLabel?: string;
    cancelLabel?: string;
    onConfirm?: (confirmTypeChange: boolean) => void;
    onCancel?: () => void;
    className?: string;
}

function displayValue(value: string | null | undefined): string {
    if (value === null || value === undefined || value === '') {
        return '-';
    }

    return value;
}

function normalizeDiff(diff: Record<string, ReplayDiffEntry> | null | undefined): ReplayDiffEntry[] {
    if (!diff) {
        return [];
    }

    return Object.values(diff)
        .filter((entry): entry is ReplayDiffEntry => entry !== null && typeof entry === 'object')
        .map((entry) => ({
            label: String(entry.label ?? ''),
            old: displayValue(entry.old),
            new: displayValue(entry.new),
        }));
}

export default function ReplayComparison({
    preview,
    processing = false,
    showActions = true,
    confirmLabel,
    cancelLabel = 'Batalkan',
    onConfirm,
    onCancel,
    className = '',
}: ReplayComparisonProps) {
    const changes = normalizeDiff(preview.diff);
    const typeChanged = Boolean(preview.type_changed);
    const canApply = preview.parse_result_id !== undefined || onConfirm !== undefined;
    const renderActions = showActions && (canApply || onCancel !== undefined);
    const changedLabels = changes.map((change) => change.label).join(', ');

    const apply = (confirmTypeChange: boolean) => {
        if (onConfirm) {
            onConfirm(confirmTypeChange);
            return;
        }

        router.post(
            '/proses-ulang/terapkan',
            {
                parse_result_id: preview.parse_result_id,
                confirm_type_change: confirmTypeChange,
            },
            { preserveScroll: true },
        );
    };

    const cancel = () => {
        if (onCancel) {
            onCancel();
            return;
        }

        router.post(
            '/proses-ulang/terapkan',
            {
                parse_result_id: preview.parse_result_id,
                cancel: true,
            },
            { preserveScroll: true },
        );
    };

    return (
        <div className={`flex flex-col gap-4 ${className}`} data-testid="replay-comparison">
            {typeChanged ? (
                <p
                    role="alert"
                    className="rounded-card border border-warning-fg/30 bg-warning-bg px-4 py-3 text-sm text-warning-fg"
                >
                    Jenis entri berubah. Periksa perbandingan lalu pilih &ldquo;Buat entri baru&rdquo; atau
                    &ldquo;Batalkan&rdquo;. Entri lama tidak ditimpa otomatis.
                </p>
            ) : null}

            <div className="grid grid-cols-1 gap-4 md:grid-cols-2">
                <section
                    aria-label="Sebelum"
                    className="rounded-card border border-outline bg-surface p-4"
                    data-testid="replay-before"
                >
                    <h3 className="border-b border-outline pb-3 text-section-title text-text">Sebelum</h3>

                    {changes.length === 0 ? (
                        <p className="pt-4 text-sm text-text-muted">tidak ada perubahan.</p>
                    ) : (
                        <dl className="flex flex-col pt-2">
                            {changes.map((change, index) => (
                                <div key={`before-${index}-${change.label}`} className="px-2 py-2">
                                    <dt className="text-[13px] leading-[18px] text-text-muted">{change.label}</dt>
                                    <dd className="mt-0.5 text-[15px] leading-[22px] font-medium text-text">
                                        {change.old}
                                    </dd>
                                </div>
                            ))}
                        </dl>
                    )}
                </section>

                <section
                    aria-label="Sesudah"
                    className="rounded-card border border-outline bg-surface p-4"
                    data-testid="replay-after"
                >
                    <h3 className="border-b border-outline pb-3 text-section-title text-text">Sesudah</h3>

                    {changes.length === 0 ? (
                        <p className="pt-4 text-sm text-text-muted">tidak ada perubahan.</p>
                    ) : (
                        <dl className="flex flex-col gap-1 pt-2">
                            {changes.map((change, index) => (
                                <div
                                    key={`after-${index}-${change.label}`}
                                    className="rounded-card bg-accent-soft px-3 py-2"
                                    data-changed="true"
                                >
                                    <dt className="text-[13px] leading-[18px] text-text-muted">{change.label}</dt>
                                    <dd className="mt-0.5 text-[15px] leading-[22px] font-semibold text-accent-strong">
                                        {change.new}
                                    </dd>
                                </div>
                            ))}
                        </dl>
                    )}
                </section>
            </div>

            <section
                aria-label="Konfirmasi proses ulang"
                className="flex flex-col gap-3 rounded-card border border-accent/40 bg-accent-soft p-4 sm:flex-row sm:items-center sm:justify-between"
            >
                <div>
                    <p className="text-[15px] leading-[22px] font-semibold text-accent-strong">
                        {changes.length === 0
                            ? 'tidak ada perubahan.'
                            : `${changes.length} kolom berubah: ${changedLabels}`}
                    </p>
                    <p className="mt-1 text-[13px] leading-[18px] text-accent-strong">
                        Pesan asli tetap tersimpan sampai masa retensi berakhir. Perubahan baru berlaku setelah
                        dikonfirmasi.
                    </p>
                </div>

                {renderActions ? (
                    <div className="flex flex-col-reverse gap-2 sm:flex-row sm:shrink-0">
                        <Button variant="secondary" onClick={cancel} disabled={processing}>
                            {cancelLabel}
                        </Button>
                        {typeChanged ? (
                            <Button onClick={() => apply(true)} loading={processing} disabled={processing}>
                                {confirmLabel ?? 'Buat entri baru'}
                            </Button>
                        ) : (
                            <Button onClick={() => apply(false)} loading={processing} disabled={processing}>
                                {confirmLabel ?? 'Terapkan perubahan'}
                            </Button>
                        )}
                    </div>
                ) : null}
            </section>
        </div>
    );
}
