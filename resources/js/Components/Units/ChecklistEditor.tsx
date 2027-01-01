import { useEffect, useState } from 'react';
import Button from '../Button';
import FormField from '../FormField';
import TextInput from '../TextInput';

export interface UnitChecklistData {
    bawaan: string[];
    kurang: string[];
    lebih: string[];
}

interface ChecklistEditorProps {
    checklist: UnitChecklistData;
    version: number;
    processing?: boolean;
    error?: string | null;
    onSave: (checklist: UnitChecklistData) => void;
}

const ITEM_LABELS: Record<string, string> = {
    unit: 'Unit',
    charger: 'Charger',
};

const COMMON_ITEMS = ['Charger', 'Mouse', 'Tas laptop', 'Kabel', 'Adaptor'];

function itemLabel(item: string): string {
    return ITEM_LABELS[item] ?? item;
}

function normalizeItem(item: string): string {
    return item.trim().toLowerCase();
}

export default function ChecklistEditor({
    checklist,
    version,
    processing = false,
    error = null,
    onSave,
}: ChecklistEditorProps) {
    const [kurang, setKurang] = useState<string[]>(checklist.kurang);
    const [lebih, setLebih] = useState<string[]>(checklist.lebih);
    const [newKurang, setNewKurang] = useState('');
    const [newLebih, setNewLebih] = useState('');
    const [duplicateError, setDuplicateError] = useState<string | null>(null);

    useEffect(() => {
        setKurang(checklist.kurang);
        setLebih(checklist.lebih);
        setDuplicateError(null);
    }, [checklist]);

    const addNamedItem = (bucket: 'kurang' | 'lebih', item: string): boolean => {
        const value = item.trim();
        const key = normalizeItem(value);

        if (value === '') {
            return false;
        }

        const current = bucket === 'kurang' ? kurang : lebih;
        const other = bucket === 'kurang' ? lebih : kurang;
        const otherLabel = bucket === 'kurang' ? 'lebih' : 'kurang';

        if (other.some((entry) => normalizeItem(entry) === key)) {
            setDuplicateError(
                `"${value}" sudah tercatat di barang ${otherLabel}. Satu barang hanya boleh ada di satu daftar.`,
            );
            return false;
        }

        if (current.some((entry) => normalizeItem(entry) === key)) {
            return false;
        }

        setDuplicateError(null);

        if (bucket === 'kurang') {
            setKurang((items) => [...items, value]);
        } else {
            setLebih((items) => [...items, value]);
        }

        return true;
    };

    const addItem = (bucket: 'kurang' | 'lebih') => {
        const value = (bucket === 'kurang' ? newKurang : newLebih).trim();

        if (value === '' || !addNamedItem(bucket, value)) {
            return;
        }

        if (bucket === 'kurang') {
            setNewKurang('');
        } else {
            setNewLebih('');
        }
    };

    const removeItem = (bucket: 'kurang' | 'lebih', index: number) => {
        setDuplicateError(null);

        if (bucket === 'kurang') {
            setKurang((current) => current.filter((_, position) => position !== index));
        } else {
            setLebih((current) => current.filter((_, position) => position !== index));
        }
    };

    const save = () => {
        onSave({
            bawaan: ['unit'],
            kurang,
            lebih,
        });
    };

    return (
        <section
            data-version={version}
            className="rounded-card border border-outline bg-surface p-5"
        >
            <div className="flex flex-wrap items-start justify-between gap-2">
                <h2 className="text-section-title text-text">Checklist kelengkapan</h2>
                <span className="text-xs text-text-muted">Versi {version}</span>
            </div>

            <div className="mt-4">
                <h3 className="text-label font-semibold text-text">Bawaan (wajib)</h3>
                <p className="mt-1 text-xs text-text-muted">
                    Unit selalu masuk checklist dan tidak dapat dihapus. Barang lain, termasuk charger, dicatat sebagai
                    barang kurang atau lebih.
                </p>
                <div className="mt-2 flex flex-wrap gap-4">
                    {checklist.bawaan.map((item) => (
                        <label
                            key={item}
                            title="Bawaan wajib, tidak dapat diubah"
                            className="inline-flex min-h-[44px] items-center gap-2 text-sm text-text"
                        >
                            <input
                                type="checkbox"
                                checked
                                readOnly
                                disabled
                                className="h-4 w-4 accent-success-fg"
                            />
                            <span>{itemLabel(item)}</span>
                        </label>
                    ))}
                </div>
            </div>

            <div className="mt-4 grid grid-cols-1 gap-4 md:grid-cols-2">
                {(['kurang', 'lebih'] as const).map((bucket) => {
                    const items = bucket === 'kurang' ? kurang : lebih;
                    const otherItems = bucket === 'kurang' ? lebih : kurang;
                    const value = bucket === 'kurang' ? newKurang : newLebih;
                    const setValue = bucket === 'kurang' ? setNewKurang : setNewLebih;
                    const id = `checklist-${bucket}`;
                    const title = bucket === 'kurang' ? 'Barang kurang' : 'Barang lebih';
                    const usedItems = new Set([...items, ...otherItems].map(normalizeItem));

                    return (
                        <div key={bucket} className="flex flex-col gap-2">
                            <h3 className="text-label font-semibold text-text">{title}</h3>
                            {items.length === 0 ? (
                                <p className="text-sm text-text-muted">Belum ada barang {bucket}.</p>
                            ) : (
                                <ul className="flex flex-col gap-1.5">
                                    {items.map((item, index) => (
                                        <li
                                            key={`${item}-${index}`}
                                            className="flex items-center justify-between gap-2 rounded-control bg-surface-muted px-3 py-1.5 text-sm text-text"
                                        >
                                            <span className="min-w-0 break-words">{item}</span>
                                            <button
                                                type="button"
                                                aria-label={`Hapus ${item} dari ${bucket}`}
                                                onClick={() => removeItem(bucket, index)}
                                                disabled={processing}
                                                className="inline-flex h-9 w-9 min-h-[36px] min-w-[36px] shrink-0 items-center justify-center rounded-control text-text-muted hover:bg-surface hover:text-text disabled:opacity-60"
                                            >
                                                ×
                                            </button>
                                        </li>
                                    ))}
                                </ul>
                            )}
                            <div className="flex flex-wrap items-center gap-1.5">
                                <span className="text-xs text-text-muted">Pilih cepat:</span>
                                {COMMON_ITEMS.map((item) => (
                                    <button
                                        key={item}
                                        type="button"
                                        onClick={() => addNamedItem(bucket, item)}
                                        disabled={processing || usedItems.has(normalizeItem(item))}
                                        className="inline-flex min-h-[36px] items-center rounded-pill border border-outline bg-surface px-3 text-xs font-medium text-text hover:border-accent hover:bg-accent-soft disabled:cursor-not-allowed disabled:opacity-50"
                                    >
                                        + {item}
                                    </button>
                                ))}
                            </div>
                            <div className="flex items-end gap-2">
                                <div className="min-w-0 flex-1">
                                    <FormField
                                        label={`Tambah barang ${bucket}`}
                                        htmlFor={id}
                                        hint="Bisa pilih cepat di atas atau ketik manual, misalnya mouse atau tas laptop."
                                    >
                                        <TextInput
                                            id={id}
                                            value={value}
                                            maxLength={100}
                                            placeholder="Ketik nama barang"
                                            onChange={(event) => setValue(event.target.value)}
                                            onKeyDown={(event) => {
                                                if (event.key === 'Enter') {
                                                    event.preventDefault();
                                                    addItem(bucket);
                                                }
                                            }}
                                            disabled={processing}
                                        />
                                    </FormField>
                                </div>
                                <Button
                                    variant="secondary"
                                    onClick={() => addItem(bucket)}
                                    disabled={processing || value.trim() === ''}
                                >
                                    Tambah
                                </Button>
                            </div>
                        </div>
                    );
                })}
            </div>

            {duplicateError ? (
                <p role="alert" className="mt-4 text-sm text-danger-fg">
                    {duplicateError}
                </p>
            ) : null}

            {error ? (
                <p role="alert" className="mt-4 text-sm text-danger-fg">
                    {error}
                </p>
            ) : null}

            <div className="mt-5 flex justify-end border-t border-outline pt-4">
                <Button onClick={save} loading={processing} disabled={processing}>
                    Simpan checklist
                </Button>
            </div>
        </section>
    );
}
