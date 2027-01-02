import { formatJamWib, formatTanggal } from '../../lib/format';

export interface PortalNote {
    body: string;
    created_at: string | null;
}

interface NoteListProps {
    notes: PortalNote[];
}

export default function NoteList({ notes }: NoteListProps) {
    return (
        <section className="rounded-card border border-outline bg-surface p-5">
            <h2 className="text-section-title text-text">Catatan kondisi</h2>

            {notes.length === 0 ? (
                <p className="mt-3 text-sm text-text-muted">Belum ada catatan kondisi.</p>
            ) : (
                <ol className="mt-4 flex flex-col gap-4">
                    {notes.map((note, index) => (
                        <li
                            key={`${note.created_at ?? ''}-${index}`}
                            className="border-b border-outline pb-4 last:border-b-0 last:pb-0"
                        >
                            <p className="text-xs text-text-muted">
                                {formatTanggal(note.created_at)} - {formatJamWib(note.created_at)}
                            </p>
                            <p className="mt-1 break-words text-sm text-text">{note.body}</p>
                        </li>
                    ))}
                </ol>
            )}
        </section>
    );
}
