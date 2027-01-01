import Button from '../Button';

export interface UnitStatusOption {
    value: string;
    label: string;
}

interface StatusStepperProps {
    status: string;
    statuses: UnitStatusOption[];
    nextStatus: UnitStatusOption | null;
    processing?: boolean;
    onNext: () => void;
}

export default function StatusStepper({
    status,
    statuses,
    nextStatus,
    processing = false,
    onNext,
}: StatusStepperProps) {
    const currentIndex = statuses.findIndex((item) => item.value === status);

    return (
        <section className="rounded-card border border-outline bg-surface p-5">
            <h2 className="text-section-title text-text">Tahap unit</h2>
            <ol className="mt-4 grid grid-cols-2 gap-3 sm:grid-cols-3 lg:grid-cols-6">
                {statuses.map((item, index) => {
                    const done = currentIndex >= 0 && index < currentIndex;
                    const current = index === currentIndex;

                    return (
                        <li
                            key={item.value}
                            aria-current={current ? 'step' : undefined}
                            className="flex flex-col items-start gap-2"
                        >
                            <span
                                aria-hidden="true"
                                className={`flex h-7 w-7 shrink-0 items-center justify-center rounded-pill text-xs font-semibold ${
                                    done
                                        ? 'bg-success-fg text-white'
                                        : current
                                          ? 'border-2 border-primary bg-accent-soft text-primary-deep'
                                          : 'border border-outline text-text-muted'
                                }`}
                            >
                                {done ? '✓' : index + 1}
                            </span>
                            <span
                                className={`text-xs leading-4 ${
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

            {nextStatus !== null ? (
                <div className="mt-5 flex flex-col gap-2 border-t border-outline pt-4 sm:flex-row sm:items-center sm:justify-between">
                    <p className="text-sm text-text-muted">
                        Status berikutnya: <span className="font-medium text-text">{nextStatus.label}</span>
                    </p>
                    <Button onClick={onNext} loading={processing} disabled={processing}>
                        Lanjut ke {nextStatus.label}
                    </Button>
                </div>
            ) : (
                <p className="mt-5 border-t border-outline pt-4 text-sm text-text-muted">
                    Unit sudah diambil. Status Diambil bersifat final.
                </p>
            )}
        </section>
    );
}
