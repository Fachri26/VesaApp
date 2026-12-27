import { motion } from 'motion/react';

export interface FilterChipOption {
    value: string;
    label: string;
    count?: number;
}

interface FilterChipsProps {
    label: string;
    options: FilterChipOption[];
    value: string;
    onChange: (value: string) => void;
}

export default function FilterChips({ label, options, value, onChange }: FilterChipsProps) {
    return (
        <div role="group" aria-label={label} className="flex flex-wrap gap-2">
            {options.map((option) => {
                const selected = option.value === value;

                return (
                    <motion.button
                        key={option.value}
                        type="button"
                        aria-pressed={selected}
                        onClick={() => onChange(option.value)}
                        whileTap={{ scale: 0.97 }}
                        transition={{ duration: 0.12 }}
                        className={`inline-flex min-h-[44px] items-center gap-1.5 rounded-pill border px-3.5 text-label transition-colors duration-150 ${
                            selected
                                ? 'border-accent-strong bg-accent-soft font-semibold text-accent-strong'
                                : 'border-outline bg-surface text-text hover:bg-surface-muted'
                        }`}
                    >
                        <span>{option.label}</span>
                        {option.count !== undefined ? (
                            <span className="text-xs tabular-nums">{option.count}</span>
                        ) : null}
                    </motion.button>
                );
            })}
        </div>
    );
}
