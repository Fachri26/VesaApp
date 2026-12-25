import Button from '../Button';
import IconButton from '../IconButton';
import MoneyInput from '../MoneyInput';
import Select from '../Select';
import TextInput from '../TextInput';
import { formatRupiah } from '../../lib/format';
import { previewLineAmount } from './DocumentSummary';

export interface ItemRow {
    key: string;
    id: number | null;
    type: string;
    description: string;
    qty: string;
    unit: string;
    unit_price: string;
    expense_ids?: number[];
}

export interface ItemTypeOption {
    value: string;
    label: string;
}

interface ItemEditorProps {
    items: ItemRow[];
    onChange: (items: ItemRow[]) => void;
    itemTypes: ItemTypeOption[];
    unitSuggestions: string[];
    itemSuggestions: string[];
    errors?: Record<string, string | undefined>;
    disabled?: boolean;
}

let rowSequence = 0;

export function nextItemRowKey(): string {
    rowSequence += 1;

    return `item-${rowSequence}`;
}

export function emptyItemRow(defaultType: string): ItemRow {
    return {
        key: nextItemRowKey(),
        id: null,
        type: defaultType,
        description: '',
        qty: '1',
        unit: '',
        unit_price: '',
        expense_ids: [],
    };
}

export default function ItemEditor({
    items,
    onChange,
    itemTypes,
    unitSuggestions,
    itemSuggestions,
    errors = {},
    disabled = false,
}: ItemEditorProps) {
    const defaultType = itemTypes[0]?.value ?? 'jasa';
    const descriptionListId = 'saran-uraian-item';
    const unitListId = 'saran-satuan-item';

    const updateRow = (index: number, patch: Partial<ItemRow>) => {
        onChange(items.map((row, rowIndex) => (rowIndex === index ? { ...row, ...patch } : row)));
    };

    const removeRow = (index: number) => {
        onChange(items.filter((_, rowIndex) => rowIndex !== index));
    };

    const moveRow = (index: number, direction: -1 | 1) => {
        const target = index + direction;

        if (target < 0 || target >= items.length) {
            return;
        }

        const next = [...items];
        const [row] = next.splice(index, 1);
        next.splice(target, 0, row);
        onChange(next);
    };

    return (
        <section aria-label="Item dokumen" className="rounded-card border border-outline bg-surface p-4 md:p-6">
            <div className="mb-4 flex flex-wrap items-center justify-between gap-2">
                <div>
                    <h2 className="text-section-title text-text">Item</h2>
                    <p className="text-xs text-text-muted">Minimal satu item. Total dihitung ulang oleh server saat disimpan.</p>
                </div>
                {!disabled ? (
                    <Button variant="secondary" onClick={() => onChange([...items, emptyItemRow(defaultType)])}>
                        Tambah baris
                    </Button>
                ) : null}
            </div>

            <datalist id={descriptionListId}>
                {itemSuggestions.map((suggestion) => (
                    <option key={suggestion} value={suggestion} />
                ))}
            </datalist>
            <datalist id={unitListId}>
                {unitSuggestions.map((suggestion) => (
                    <option key={suggestion} value={suggestion} />
                ))}
            </datalist>

            {errors.items ? (
                <p role="alert" className="mb-3 text-sm text-danger-fg">
                    {errors.items}
                </p>
            ) : null}

            {items.length === 0 ? (
                <p className="rounded-control border border-dashed border-outline px-4 py-6 text-center text-sm text-text-muted">
                    Belum ada item. Tambahkan minimal satu baris.
                </p>
            ) : (
                <ol className="flex flex-col gap-4">
                    {items.map((row, index) => {
                        const rowError = (field: string) => errors[`items.${index}.${field}`];
                        const amount = previewLineAmount(row.qty, row.unit_price);

                        return (
                            <li key={row.key} className="rounded-control border border-outline p-3">
                                {(row.expense_ids ?? []).map((expenseId) => (
                                    <input
                                        key={expenseId}
                                        type="hidden"
                                        name={`items[${index}][expense_ids][]`}
                                        value={expenseId}
                                    />
                                ))}
                                <div className="mb-2 flex flex-wrap items-center justify-between gap-2">
                                    <span className="text-label font-medium text-text">Baris {index + 1}</span>
                                    {!disabled ? (
                                        <div className="flex items-center gap-1">
                                            <IconButton
                                                label={`Naikkan baris ${index + 1}`}
                                                variant="secondary"
                                                disabled={index === 0}
                                                onClick={() => moveRow(index, -1)}
                                            >
                                                <span aria-hidden="true">&#8593;</span>
                                            </IconButton>
                                            <IconButton
                                                label={`Turunkan baris ${index + 1}`}
                                                variant="secondary"
                                                disabled={index === items.length - 1}
                                                onClick={() => moveRow(index, 1)}
                                            >
                                                <span aria-hidden="true">&#8595;</span>
                                            </IconButton>
                                            <IconButton
                                                label={`Hapus baris ${index + 1}`}
                                                variant="danger"
                                                disabled={items.length <= 1}
                                                onClick={() => removeRow(index)}
                                            >
                                                <span aria-hidden="true">&#215;</span>
                                            </IconButton>
                                        </div>
                                    ) : null}
                                </div>

                                <div className="grid grid-cols-1 gap-3 md:grid-cols-12">
                                    <div className="flex flex-col gap-1 md:col-span-2">
                                        <label htmlFor={`item-type-${row.key}`} className="text-xs text-text-muted">
                                            Tipe
                                        </label>
                                        <Select
                                            id={`item-type-${row.key}`}
                                            value={row.type}
                                            disabled={disabled}
                                            invalid={Boolean(rowError('type'))}
                                            onChange={(event) => updateRow(index, { type: event.target.value })}
                                        >
                                            {itemTypes.map((option) => (
                                                <option key={option.value} value={option.value}>
                                                    {option.label}
                                                </option>
                                            ))}
                                        </Select>
                                        {rowError('type') ? (
                                            <p role="alert" className="text-xs text-danger-fg">
                                                {rowError('type')}
                                            </p>
                                        ) : null}
                                    </div>

                                    <div className="flex flex-col gap-1 md:col-span-4">
                                        <label htmlFor={`item-description-${row.key}`} className="text-xs text-text-muted">
                                            Uraian <span aria-hidden="true">*</span>
                                        </label>
                                        <TextInput
                                            id={`item-description-${row.key}`}
                                            list={descriptionListId}
                                            value={row.description}
                                            disabled={disabled}
                                            invalid={Boolean(rowError('description'))}
                                            maxLength={2000}
                                            onChange={(event) => updateRow(index, { description: event.target.value })}
                                        />
                                        {rowError('description') ? (
                                            <p role="alert" className="text-xs text-danger-fg">
                                                {rowError('description')}
                                            </p>
                                        ) : null}
                                    </div>

                                    <div className="flex flex-col gap-1 md:col-span-2">
                                        <label htmlFor={`item-qty-${row.key}`} className="text-xs text-text-muted">
                                            Jumlah <span aria-hidden="true">*</span>
                                        </label>
                                        <TextInput
                                            id={`item-qty-${row.key}`}
                                            inputMode="decimal"
                                            value={row.qty}
                                            disabled={disabled}
                                            invalid={Boolean(rowError('qty'))}
                                            onChange={(event) => updateRow(index, { qty: event.target.value })}
                                        />
                                        {rowError('qty') ? (
                                            <p role="alert" className="text-xs text-danger-fg">
                                                {rowError('qty')}
                                            </p>
                                        ) : null}
                                    </div>

                                    <div className="flex flex-col gap-1 md:col-span-2">
                                        <label htmlFor={`item-unit-${row.key}`} className="text-xs text-text-muted">
                                            Satuan
                                        </label>
                                        <TextInput
                                            id={`item-unit-${row.key}`}
                                            list={unitListId}
                                            value={row.unit}
                                            disabled={disabled}
                                            invalid={Boolean(rowError('unit'))}
                                            maxLength={100}
                                            onChange={(event) => updateRow(index, { unit: event.target.value })}
                                        />
                                        {rowError('unit') ? (
                                            <p role="alert" className="text-xs text-danger-fg">
                                                {rowError('unit')}
                                            </p>
                                        ) : null}
                                    </div>

                                    <div className="flex flex-col gap-1 md:col-span-2">
                                        <label htmlFor={`item-price-${row.key}`} className="text-xs text-text-muted">
                                            Harga satuan <span aria-hidden="true">*</span>
                                        </label>
                                        <MoneyInput
                                            id={`item-price-${row.key}`}
                                            value={row.unit_price}
                                            disabled={disabled}
                                            invalid={Boolean(rowError('unit_price'))}
                                            onChange={(digits) => updateRow(index, { unit_price: digits })}
                                        />
                                        {rowError('unit_price') ? (
                                            <p role="alert" className="text-xs text-danger-fg">
                                                {rowError('unit_price')}
                                            </p>
                                        ) : null}
                                    </div>
                                </div>

                                <p className="mt-2 text-right text-xs text-text-muted">
                                    Jumlah baris:{' '}
                                    <span className="tabular-nums text-text">{formatRupiah(amount.toString())}</span>
                                </p>
                            </li>
                        );
                    })}
                </ol>
            )}
        </section>
    );
}
