interface LoadingStateProps {
    label?: string;
}

export default function LoadingState({ label = 'Memuat...' }: LoadingStateProps) {
    return (
        <div role="status" aria-live="polite" className="flex items-center justify-center gap-2 rounded-card border border-outline bg-surface px-6 py-10 text-sm text-text-muted">
            <span
                aria-hidden="true"
                className="inline-block h-4 w-4 animate-spin rounded-full border-2 border-outline border-t-primary"
            />
            <span>{label}</span>
        </div>
    );
}
