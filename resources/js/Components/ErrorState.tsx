import Button from './Button';

interface ErrorStateProps {
    title?: string;
    message?: string;
    onRetry?: () => void;
    retryLabel?: string;
}

export default function ErrorState({
    title = 'Gagal memuat data',
    message = 'Terjadi kendala saat mengambil data. Periksa koneksi lalu coba lagi.',
    onRetry,
    retryLabel = 'Coba lagi',
}: ErrorStateProps) {
    return (
        <div role="alert" className="flex flex-col items-center gap-3 rounded-card border border-outline bg-surface px-6 py-10 text-center">
            <p className="text-section-title text-danger-fg">{title}</p>
            <p className="max-w-md text-sm text-text-muted">{message}</p>
            {onRetry ? (
                <Button variant="secondary" onClick={onRetry}>
                    {retryLabel}
                </Button>
            ) : null}
        </div>
    );
}
