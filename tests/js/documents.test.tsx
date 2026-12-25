// @vitest-environment jsdom
import { fireEvent, render, screen } from '@testing-library/react';
import { describe, expect, it, vi } from 'vitest';
import DocumentSummary, { previewTotals } from '../../resources/js/Components/Documents/DocumentSummary';
import ItemEditor from '../../resources/js/Components/Documents/ItemEditor';
import type { ItemRow } from '../../resources/js/Components/Documents/ItemEditor';

describe('DocumentSummary', () => {
    it('menampilkan subtotal 600.000, diskon, dan total 575.000 dari tiga item', () => {
        const preview = previewTotals(
            [
                { qty: '1', unit_price: '225000' },
                { qty: '1', unit_price: '350000' },
                { qty: '1', unit_price: '25000' },
            ],
            '25000',
        );

        expect(preview.subtotal).toBe(600000n);
        expect(preview.discount).toBe(25000n);
        expect(preview.total).toBe(575000n);

        render(
            <DocumentSummary
                items={[
                    { qty: '1', unit_price: '225000' },
                    { qty: '1', unit_price: '350000' },
                    { qty: '1', unit_price: '25000' },
                ]}
                discount="25000"
                serverSummary={{ subtotal: 600000, discount: 25000, total: 575000 }}
            />,
        );

        expect(screen.getByTestId('summary-subtotal')).toHaveTextContent('Rp 600.000');
        expect(screen.getByTestId('summary-discount')).toHaveTextContent('-Rp 25.000');
        expect(screen.getByTestId('summary-total')).toHaveTextContent('Rp 575.000');
        expect(screen.getByText('Sesuai perhitungan server.')).toBeInTheDocument();
    });

    it('membulatkan qty desimal dengan half-up seperti server', () => {
        const preview = previewTotals([{ qty: '1.5', unit_price: '20000' }], '0');

        expect(preview.lines[0]).toBe(30000n);
        expect(preview.total).toBe(30000n);

        const fractional = previewTotals([{ qty: '0.5', unit_price: '3' }], '0');
        expect(fractional.lines[0]).toBe(2n);
        expect(fractional.total).toBe(2n);
    });
});

describe('ItemEditor', () => {
    const itemTypes = [
        { value: 'jasa', label: 'Jasa' },
        { value: 'sparepart', label: 'Sparepart' },
    ];

    it('menambah, mengurutkan, dan menghapus baris item', () => {
        const onChange = vi.fn();
        const rows: ItemRow[] = [
            { key: 'a', id: null, type: 'jasa', description: 'Servis', qty: '1', unit: 'unit', unit_price: '100000' },
            { key: 'b', id: null, type: 'sparepart', description: 'RAM', qty: '1', unit: 'pcs', unit_price: '200000' },
        ];

        render(
            <ItemEditor
                items={rows}
                onChange={onChange}
                itemTypes={itemTypes}
                unitSuggestions={['unit', 'pcs']}
                itemSuggestions={['Servis laptop']}
            />,
        );

        fireEvent.click(screen.getByRole('button', { name: 'Naikkan baris 2' }));
        expect(onChange).toHaveBeenCalledWith([rows[1], rows[0]]);

        fireEvent.click(screen.getByRole('button', { name: 'Hapus baris 1' }));
        expect(onChange).toHaveBeenCalledWith([rows[1]]);

        fireEvent.click(screen.getByRole('button', { name: 'Tambah baris' }));
        const added = onChange.mock.calls.at(-1)?.[0] as ItemRow[];
        expect(added).toHaveLength(3);
        expect(added[2].description).toBe('');
    });
});
