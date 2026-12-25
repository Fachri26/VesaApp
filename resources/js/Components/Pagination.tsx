import Button from './Button';

interface PaginationProps {
    page: number;
    totalPages: number;
    onPageChange: (page: number) => void;
}

export default function Pagination({ page, totalPages, onPageChange }: PaginationProps) {
    const safeTotal = Math.max(1, totalPages);
    const safePage = Math.min(Math.max(1, page), safeTotal);

    return (
        <nav aria-label="Paginasi" className="mt-4 flex flex-col items-center justify-between gap-2 sm:flex-row">
            <p className="text-sm text-text-muted">
                Halaman {safePage} dari {safeTotal}
            </p>
            <div className="flex items-center gap-2">
                <Button
                    variant="secondary"
                    onClick={() => onPageChange(safePage - 1)}
                    disabled={safePage <= 1}
                >
                    Sebelumnya
                </Button>
                <Button
                    variant="secondary"
                    onClick={() => onPageChange(safePage + 1)}
                    disabled={safePage >= safeTotal}
                >
                    Berikutnya
                </Button>
            </div>
        </nav>
    );
}
