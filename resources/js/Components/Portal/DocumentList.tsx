import StatusBadge from '../StatusBadge';
import { formatTanggal } from '../../lib/format';

export interface PortalDocument {
    id: number;
    number: string;
    type: string;
    issued_on: string | null;
    subject: string | null;
    status: string;
    download_url?: string | null;
}

interface DocumentListProps {
    documents: PortalDocument[];
}

const TYPE_LABELS: Record<string, string> = {
    invoice: 'Invoice',
    quote: 'Penawaran',
    receipt: 'Kwitansi',
};

export default function DocumentList({ documents }: DocumentListProps) {
    return (
        <section className="rounded-card border border-outline bg-surface p-5">
            <h2 className="text-section-title text-text">Dokumen Anda</h2>

            {documents.length === 0 ? (
                <p className="mt-3 text-sm text-text-muted">Belum ada dokumen.</p>
            ) : (
                <ul className="mt-4 flex flex-col">
                    {documents.map((document) => (
                        <li
                            key={document.id}
                            className="flex flex-col gap-3 border-b border-outline py-4 first:pt-0 last:border-b-0 last:pb-0 sm:flex-row sm:items-start sm:justify-between"
                        >
                            <div className="min-w-0">
                                <p className="text-sm font-semibold text-text">
                                    {document.number} - {TYPE_LABELS[document.type] ?? document.type}
                                </p>
                                {document.subject ? (
                                    <p className="mt-1 break-words text-sm text-text-muted">{document.subject}</p>
                                ) : null}
                                <div className="mt-1.5 flex flex-wrap items-center gap-2">
                                    <span className="text-xs text-text-muted">
                                        {formatTanggal(document.issued_on)}
                                    </span>
                                    <StatusBadge status={document.status} />
                                </div>
                            </div>

                            {document.download_url ? (
                                <a
                                    href={document.download_url}
                                    target="_blank"
                                    rel="noreferrer"
                                    className="inline-flex min-h-[44px] shrink-0 items-center justify-center rounded-control border border-outline-input bg-surface px-4 text-label font-semibold text-primary hover:bg-surface-muted"
                                >
                                    Unduh PDF
                                </a>
                            ) : null}
                        </li>
                    ))}
                </ul>
            )}
        </section>
    );
}
