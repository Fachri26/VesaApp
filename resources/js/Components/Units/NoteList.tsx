import { useEffect, useState } from 'react';
import Button from '../Button';
import FormField from '../FormField';
import Textarea from '../Textarea';
import { formatJamWib, formatTanggalTabel } from '../../lib/format';

export interface UnitNoteRow {
    id: number;
    body: string;
    client_visible: boolean;
    author: string;
    created_at: string | null;
}

interface NoteListProps {
    notes: UnitNoteRow[];
    processing?: boolean;
    error?: string | null;
    resetSignal?: number;
    onSubmit: (body: string, clientVisible: boolean) => void;
}

export default function NoteList({
    notes,
    processing = false,
    error = null,
    resetSignal = 0,
    onSubmit,
}: NoteListProps) {
    const [body, setBody] = useState('');
    const [clientVisible, setClientVisible] = useState(false);
    const [localError, setLocalError] = useState<string | null>(null);

    useEffect(() => {
        if (resetSignal > 0) {
            setBody('');
            setClientVisible(false);
            setLocalError(null);
        }
    }, [resetSignal]);

    const submit = () => {
        const trimmed = body.trim();

        if (trimmed === '') {
            setLocalError('Catatan wajib diisi.');
            return;
        }

        setLocalError(null);
        onSubmit(trimmed, clientVisible);
    };

    const shownError = localError ?? error;

    return (
        <section className="rounded-card border border-outline bg-surface p-5">
            <h2 className="text-section-title text-text">Catatan kondisi</h2>

            {notes.length === 0 ? (
                <p className="mt-3 text-sm text-text-muted">Belum ada catatan kondisi.</p>
            ) : (
                <ol className="mt-4 flex flex-col gap-4">
                    {notes.map((note) => (
                        <li key={note.id} className="flex flex-col gap-1 border-b border-outline pb-4 last:border-b-0 last:pb-0">
                            <div className="flex flex-wrap items-start justify-between gap-2">
                                <p className="text-xs text-text-muted">
                                    {formatTanggalTabel(note.created_at)} · {formatJamWib(note.created_at)} · {note.author}
                                </p>
                                <span
                                    className={`inline-flex items-center whitespace-nowrap rounded-pill px-2.5 py-0.5 text-xs font-medium ${
                                        note.client_visible
                                            ? 'bg-info-bg text-info-fg'
                                            : 'bg-neutral-bg text-neutral-fg'
                                    }`}
                                >
                                    {note.client_visible ? 'Tampil ke klien' : 'Internal'}
                                </span>
                            </div>
                            <p className="break-words text-sm text-text">{note.body}</p>
                        </li>
                    ))}
                </ol>
            )}

            <div className="mt-5 flex flex-col gap-3 border-t border-outline pt-4">
                <FormField label="Tambah catatan" htmlFor="unit-note-body" error={shownError}>
                    <Textarea
                        id="unit-note-body"
                        value={body}
                        maxLength={2000}
                        rows={3}
                        placeholder="Tulis kondisi unit, keluhan, atau perkembangan pekerjaan"
                        onChange={(event) => {
                            setBody(event.target.value);
                            if (localError) {
                                setLocalError(null);
                            }
                        }}
                        invalid={shownError !== null}
                        disabled={processing}
                    />
                </FormField>

                <label htmlFor="unit-note-client-visible" className="inline-flex min-h-[44px] items-center gap-2 text-sm text-text">
                    <input
                        id="unit-note-client-visible"
                        type="checkbox"
                        checked={clientVisible}
                        onChange={(event) => setClientVisible(event.target.checked)}
                        disabled={processing}
                        className="h-4 w-4 accent-primary"
                    />
                    <span>Tampilkan ke klien</span>
                </label>

                <div className="flex justify-end">
                    <Button onClick={submit} loading={processing} disabled={processing}>
                        Tambah catatan
                    </Button>
                </div>
            </div>
        </section>
    );
}
