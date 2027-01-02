import StatusBadge from '../StatusBadge';

export interface PortalStatusStep {
    value: string;
    label: string;
}

interface StatusStepperProps {
    status: string;
    statusLabel: string;
    steps: PortalStatusStep[];
    collectedAt?: string | null;
    collectedLabel?: string | null;
}

export default function StatusStepper({
    status,
    statusLabel,
    steps,
    collectedAt = null,
    collectedLabel = null,
}: StatusStepperProps) {
    const currentIndex = steps.findIndex((item) => item.value === status);

    return (
        <section className="rounded-card border border-outline bg-surface p-5">
            <div className="flex items-center justify-between gap-3 border-b border-outline pb-4">
                <h2 className="text-section-title text-text">Tahap perbaikan</h2>
                <StatusBadge status={statusLabel} />
            </div>

            <ol className="mt-4 flex flex-col">
                {steps.map((item, index) => {
                    const done = currentIndex >= 0 && index < currentIndex;
                    const current = index === currentIndex;

                    return (
                        <li
                            key={item.value}
                            aria-current={current ? 'step' : undefined}
                            className="relative flex items-start gap-3 pb-5 last:pb-0"
                        >
                            {index < steps.length - 1 ? (
                                <span
                                    aria-hidden="true"
                                    className="absolute left-[13px] top-7 h-[calc(100%-12px)] w-px bg-outline"
                                />
                            ) : null}
                            <span
                                aria-hidden="true"
                                className={`relative z-10 flex h-7 w-7 shrink-0 items-center justify-center rounded-pill text-xs font-semibold ${
                                    done
                                        ? 'bg-success-fg text-white'
                                        : current
                                          ? 'border-2 border-primary bg-accent-soft text-primary-deep'
                                          : 'border border-outline bg-surface text-text-muted'
                                }`}
                            >
                                {done ? (
                                    <svg viewBox="0 0 16 16" className="h-3.5 w-3.5" fill="currentColor">
                                        <path d="M6.4 11.3 3.2 8.1l1.1-1.1 2.1 2.1 4.9-4.9 1.1 1.1-6 6Z" />
                                    </svg>
                                ) : (
                                    index + 1
                                )}
                            </span>
                            <span
                                className={`pt-1 text-sm ${
                                    current
                                        ? 'font-semibold text-primary-deep'
                                        : done
                                          ? 'font-medium text-text'
                                          : 'text-text-muted'
                                }`}
                            >
                                {item.label}
                            </span>
                        </li>
                    );
                })}
            </ol>

            {collectedAt ? (
                <p className="mt-4 border-t border-outline pt-4 text-sm text-text-muted">
                    {collectedLabel ?? 'Diambil pada'} {collectedAt}
                </p>
            ) : null}
        </section>
    );
}
