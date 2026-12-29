// @vitest-environment jsdom
import { fireEvent, render, screen, within } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { useState } from 'react';
import { describe, expect, it, vi } from 'vitest';
import Button from '../../resources/js/Components/Button';
import IconButton from '../../resources/js/Components/IconButton';
import FormField from '../../resources/js/Components/FormField';
import TextInput from '../../resources/js/Components/TextInput';
import Select from '../../resources/js/Components/Select';
import Textarea from '../../resources/js/Components/Textarea';
import Table from '../../resources/js/Components/Table';
import PageHeader from '../../resources/js/Components/PageHeader';
import EmptyState from '../../resources/js/Components/EmptyState';
import ErrorState from '../../resources/js/Components/ErrorState';
import LoadingState from '../../resources/js/Components/LoadingState';
import ConfirmDialog from '../../resources/js/Components/ConfirmDialog';
import Toast from '../../resources/js/Components/Toast';
import Pagination from '../../resources/js/Components/Pagination';
import FilterChips from '../../resources/js/Components/FilterChips';
import EntryCode from '../../resources/js/Components/EntryCode';

describe('Button dan IconButton', () => {
    it('menonaktifkan tombol selama proses dan memakai tinggi minimal 44px', () => {
        const onClick = vi.fn();
        render(
            <Button loading onClick={onClick}>
                Simpan
            </Button>,
        );

        const button = screen.getByRole('button', { name: 'Simpan' });
        expect(button).toBeDisabled();
        expect(button).toHaveAttribute('aria-busy', 'true');
        expect(button.className).toContain('min-h-[44px]');
        fireEvent.click(button);
        expect(onClick).not.toHaveBeenCalled();
    });

    it('memakai warna danger.solid untuk tombol bahaya', () => {
        render(<Button variant="danger">Batalkan invoice</Button>);
        expect(screen.getByRole('button', { name: 'Batalkan invoice' }).className).toContain('bg-danger-solid');
    });

    it('memakai bentuk pil, gradasi primary, dan varian emphasis', () => {
        const { rerender } = render(<Button>Simpan</Button>);
        const primary = screen.getByRole('button', { name: 'Simpan' });
        expect(primary.className).toContain('rounded-pill');
        expect(primary.className).toContain('from-primary');
        expect(primary.className).toContain('to-primary-deep');

        rerender(<Button variant="emphasis">Konfirmasi</Button>);
        const emphasis = screen.getByRole('button', { name: 'Konfirmasi' });
        expect(emphasis.className).toContain('bg-accent-soft');
        expect(emphasis.className).toContain('text-accent-strong');
    });

    it('IconButton memiliki label aksesibel dan ukuran 44px', () => {
        render(
            <IconButton label="Tutup" onClick={() => undefined}>
                ×
            </IconButton>,
        );

        const button = screen.getByRole('button', { name: 'Tutup' });
        expect(button.className).toContain('min-h-[44px]');
        expect(button.className).toContain('min-w-[44px]');
    });
});

describe('FormField dan input', () => {
    it('menampilkan label di atas input, tanda wajib, dan pesan galat di bawah kolom', () => {
        const { container } = render(
            <FormField label="Nama klien" htmlFor="nama" required error="Nama wajib diisi.">
                <TextInput id="nama" invalid aria-describedby="nama-error" />
            </FormField>,
        );

        const label = screen.getByText('Nama klien');
        const input = screen.getByLabelText(/Nama klien/);
        const error = screen.getByRole('alert');

        expect(label).toHaveAttribute('for', 'nama');
        expect(label.textContent).toContain('*');
        expect(screen.getByText('(wajib)')).toBeInTheDocument();
        expect(error).toHaveTextContent('Nama wajib diisi.');
        expect(input).toHaveAttribute('aria-invalid', 'true');
        expect(input).toHaveAttribute('aria-describedby', 'nama-error');

        const nodes = Array.from(container.querySelectorAll('label, input, p'));
        expect(nodes.indexOf(label)).toBeLessThan(nodes.indexOf(input));
        expect(nodes.indexOf(input)).toBeLessThan(nodes.indexOf(error));
    });

    it('Select dan Textarea dapat dioperasikan dengan label', () => {
        render(
            <div>
                <FormField label="Kategori" htmlFor="kategori">
                    <Select id="kategori" defaultValue="sparepart">
                        <option value="sparepart">Sparepart</option>
                        <option value="transport">Transport</option>
                    </Select>
                </FormField>
                <FormField label="Catatan" htmlFor="catatan">
                    <Textarea id="catatan" />
                </FormField>
            </div>,
        );

        expect(screen.getByLabelText('Kategori')).toHaveValue('sparepart');
        expect(screen.getByLabelText('Catatan').tagName).toBe('TEXTAREA');
    });
});

interface Row {
    code: string;
    client: string;
    amount: string;
    status: string;
}

const ROWS: Row[] = [
    { code: 'INV-1', client: 'Bu Sari dengan nama klien yang sangat panjang sampai membungkus baris', amount: 'Rp 375.000', status: 'Lunas' },
    { code: 'INV-2', client: 'Pak Budi', amount: 'Rp 1.500.000', status: 'Draft' },
];

describe('Table', () => {
    it('merender header surface-muted, nominal rata kanan tabular-nums, dan baris dapat diklik', () => {
        const onRowClick = vi.fn();
        const { container } = render(
            <Table
                caption="Daftar dokumen"
                columns={[
                    { key: 'client', header: 'Klien' },
                    { key: 'amount', header: 'Nominal', align: 'right', money: true },
                    { key: 'status', header: 'Status' },
                ]}
                rows={ROWS}
                rowKey={(row) => row.code}
                onRowClick={onRowClick}
            />,
        );

        const table = screen.getByRole('table');
        expect(table.parentElement?.className).toContain('hidden');
        expect(table.parentElement?.className).toContain('md:block');
        expect(container.querySelector('thead')?.className).toContain('bg-surface-muted');

        const headers = screen.getAllByRole('columnheader');
        expect(headers[1].className).toContain('text-right');

        const cells = screen.getAllByRole('cell');
        expect(cells[1].className).toContain('text-right');
        expect(cells[1].className).toContain('tabular-nums');

        fireEvent.click(within(table).getByText('Pak Budi'));
        expect(onRowClick).toHaveBeenCalledWith(ROWS[1]);
    });

    it('menyediakan daftar kartu di HP tanpa tabel bergeser horizontal', () => {
        const onRowClick = vi.fn();
        const { container } = render(
            <Table
                caption="Daftar dokumen"
                columns={[
                    { key: 'client', header: 'Klien' },
                    { key: 'amount', header: 'Nominal', money: true },
                ]}
                rows={ROWS}
                rowKey={(row) => row.code}
                onRowClick={onRowClick}
            />,
        );

        const mobileList = screen.getByRole('list', { name: 'Daftar dokumen' });
        expect(mobileList.className).toContain('md:hidden');
        expect(container.querySelector('table')?.parentElement?.className).not.toContain('overflow-x-auto');

        const buttons = within(mobileList).getAllByRole('button');
        expect(buttons).toHaveLength(2);
        expect(buttons[0].textContent).toContain('Bu Sari');
        expect(buttons[0].textContent).toContain('Rp 375.000');
        expect(buttons[0].className).toContain('w-full');
        expect(buttons[0].className).not.toContain('whitespace-nowrap');

        fireEvent.click(buttons[1]);
        expect(onRowClick).toHaveBeenCalledWith(ROWS[1]);
    });

    it('menampilkan keadaan kosong', () => {
        render(
            <Table
                columns={[{ key: 'client', header: 'Klien' }]}
                rows={[]}
                rowKey={(row: Row) => row.code}
                empty={<span>Belum ada dokumen.</span>}
            />,
        );

        expect(screen.getByText('Belum ada dokumen.')).toBeInTheDocument();
    });
});

describe('Keadaan halaman', () => {
    it('PageHeader, EmptyState, ErrorState, LoadingState, EntryCode, Toast', () => {
        const onRetry = vi.fn();
        const { rerender } = render(
            <>
                <PageHeader title="Dokumen" description="Kelola penawaran dan invoice." actions={<Button>Tambah dokumen</Button>} />
                <EmptyState title="Belum ada dokumen" description="Mulai dengan membuat draft." action={<Button>Tambah dokumen</Button>} />
                <ErrorState onRetry={onRetry} />
                <LoadingState />
                <EntryCode code="P-7" />
            </>,
        );

        expect(screen.getByRole('heading', { level: 1, name: 'Dokumen' })).toBeInTheDocument();
        expect(screen.getAllByRole('button', { name: 'Tambah dokumen' })).toHaveLength(2);
        expect(screen.getByText('Belum ada dokumen')).toBeInTheDocument();
        expect(screen.getByRole('status')).toHaveTextContent('Memuat...');
        expect(screen.getByText('P-7').className).toContain('font-mono');

        fireEvent.click(screen.getByRole('button', { name: 'Coba lagi' }));
        expect(onRetry).toHaveBeenCalledOnce();

        rerender(<Toast message="Data tersimpan." onClose={() => undefined} />);
        expect(screen.getByRole('status')).toHaveTextContent('Data tersimpan.');
    });
});

describe('ConfirmDialog', () => {
    it('menyebut nomor dokumen, klien, nominal, akibat, dan menonaktifkan tombol selama proses', async () => {
        const user = userEvent.setup();
        const onConfirm = vi.fn();
        const onCancel = vi.fn();

        render(
            <ConfirmDialog
                open
                title="Finalkan invoice INV-12?"
                description="Invoice INV-12 untuk Bu Sari senilai Rp 375.000 akan dikunci, mendapat nomor final, dan PDF dibuat."
                confirmLabel="Finalkan"
                processing={false}
                onConfirm={onConfirm}
                onCancel={onCancel}
            />,
        );

        const dialog = screen.getByRole('dialog');
        expect(dialog).toHaveAttribute('aria-modal', 'true');
        expect(dialog).toHaveTextContent('INV-12');
        expect(dialog).toHaveTextContent('Bu Sari');
        expect(dialog).toHaveTextContent('Rp 375.000');
        expect(dialog).toHaveTextContent('dikunci');

        await user.click(screen.getByRole('button', { name: 'Finalkan' }));
        expect(onConfirm).toHaveBeenCalledWith('');

        fireEvent.keyDown(window, { key: 'Escape' });
        expect(onCancel).toHaveBeenCalledOnce();
    });

    it('menonaktifkan tombol saat proses dan mewajibkan alasan bila diminta', async () => {
        const user = userEvent.setup();
        const onConfirm = vi.fn();
        const onCancel = vi.fn();

        const { rerender } = render(
            <ConfirmDialog
                open
                title="Buka kunci invoice INV-12?"
                description="Membuka kunci memungkinkan perubahan pada dokumen final."
                confirmLabel="Buka kunci"
                requireReason
                onConfirm={onConfirm}
                onCancel={onCancel}
            />,
        );

        await user.click(screen.getByRole('button', { name: 'Buka kunci' }));
        expect(onConfirm).not.toHaveBeenCalled();
        expect(screen.getByRole('alert')).toHaveTextContent('Alasan wajib diisi');

        await user.type(screen.getByLabelText(/Alasan/), 'Salah harga');
        await user.click(screen.getByRole('button', { name: 'Buka kunci' }));
        expect(onConfirm).toHaveBeenCalledWith('Salah harga');

        rerender(
            <ConfirmDialog
                open
                title="Hapus klien?"
                description="Klien akan dihapus permanen."
                confirmLabel="Hapus"
                variant="danger"
                processing
                onConfirm={onConfirm}
                onCancel={onCancel}
            />,
        );
        expect(screen.getByRole('button', { name: 'Hapus' })).toBeDisabled();
        expect(screen.getByRole('button', { name: 'Batal' })).toBeDisabled();
    });

    it('menolak alasan yang lebih pendek dari batas minimal', async () => {
        const user = userEvent.setup();
        const onConfirm = vi.fn();

        render(
            <ConfirmDialog
                open
                title="Buka kunci invoice INV-12?"
                description="Membuka kunci memungkinkan perubahan pada dokumen final."
                confirmLabel="Buka kunci"
                requireReason
                reasonRequiredMessage="Alasan wajib diisi minimal 10 karakter."
                reasonMinLength={10}
                onConfirm={onConfirm}
                onCancel={() => undefined}
            />,
        );

        await user.type(screen.getByLabelText(/Alasan/), 'pendek');
        await user.click(screen.getByRole('button', { name: 'Buka kunci' }));

        expect(onConfirm).not.toHaveBeenCalled();
        expect(screen.getByRole('alert')).toHaveTextContent('minimal 10 karakter');

        await user.type(screen.getByLabelText(/Alasan/), ' ditambah');
        await user.click(screen.getByRole('button', { name: 'Buka kunci' }));

        expect(onConfirm).toHaveBeenCalledWith('pendek ditambah');
    });

    it('tidak merender apa pun saat tertutup', () => {
        render(
            <ConfirmDialog
                open={false}
                title="Hapus"
                description="Tidak tampil"
                confirmLabel="Hapus"
                onConfirm={() => undefined}
                onCancel={() => undefined}
            />,
        );

        expect(screen.queryByRole('dialog')).not.toBeInTheDocument();
    });
});

describe('Pagination dan FilterChips', () => {
    it('mengubah halaman dan menonaktifkan tombol di batas', async () => {
        const user = userEvent.setup();
        const onPageChange = vi.fn();

        render(<Pagination page={2} totalPages={3} onPageChange={onPageChange} />);

        expect(screen.getByText('Halaman 2 dari 3')).toBeInTheDocument();
        await user.click(screen.getByRole('button', { name: 'Berikutnya' }));
        expect(onPageChange).toHaveBeenCalledWith(3);

        await user.click(screen.getByRole('button', { name: 'Sebelumnya' }));
        expect(onPageChange).toHaveBeenCalledWith(1);
    });

    it('menandai chip terpilih dengan aria-pressed dan memakai accent-soft untuk pilihan', async () => {
        const user = userEvent.setup();

        function Harness() {
            const [value, setValue] = useState('semua');

            return (
                <FilterChips
                    label="Status arsip"
                    value={value}
                    onChange={setValue}
                    options={[
                        { value: 'semua', label: 'Semua', count: 12 },
                        { value: 'arsip', label: 'Arsip' },
                    ]}
                />
            );
        }

        render(<Harness />);
        const selected = screen.getByRole('button', { name: /Semua/ });

        expect(selected).toHaveAttribute('aria-pressed', 'true');
        expect(selected.className).toContain('bg-accent-soft');
        expect(selected.className).toContain('text-accent-strong');
        expect(selected.className).toContain('min-h-[44px]');
        expect(selected.className).not.toContain('text-on-primary');

        await user.click(screen.getByRole('button', { name: 'Arsip' }));
        expect(screen.getByRole('button', { name: 'Arsip' })).toHaveAttribute('aria-pressed', 'true');
        expect(screen.getByRole('button', { name: /Semua/ })).toHaveAttribute('aria-pressed', 'false');
    });
});
