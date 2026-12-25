import { Link, useForm, usePage } from '@inertiajs/react';
import AppLayout from '../../Layouts/AppLayout';
import PageHeader from '../../Components/PageHeader';
import FormField from '../../Components/FormField';
import TextInput from '../../Components/TextInput';
import Select from '../../Components/Select';
import Textarea from '../../Components/Textarea';
import Button from '../../Components/Button';
import type { PageProps } from '../../types/inertia';

interface ClientFormData {
    id: number;
    type: string;
    name: string;
    address: string | null;
    notes: string | null;
    default_due_days: number | null;
    archived_at: string | null;
}

interface Props extends PageProps {
    client: ClientFormData | null;
}

export default function ClientForm() {
    const { auth, nav, client } = usePage<Props>().props;
    const editing = client !== null;

    const form = useForm({
        type: client?.type ?? 'perorangan',
        name: client?.name ?? '',
        address: client?.address ?? '',
        notes: client?.notes ?? '',
        default_due_days: client?.default_due_days ?? '',
    });

    const submit = (event: React.FormEvent) => {
        event.preventDefault();

        if (editing) {
            form.put(`/klien/${client.id}`);
        } else {
            form.post('/klien');
        }
    };

    return (
        <AppLayout reviewCount={nav.reviewCount} currentPath="/klien" user={auth.user}>
            <PageHeader
                title={editing ? 'Ubah klien' : 'Tambah klien'}
                description={editing ? `Perbarui data ${client.name}.` : 'Isi data klien baru.'}
            />

            <form onSubmit={submit} className="max-w-2xl rounded-card border border-outline bg-surface p-4 md:p-6">
                <div className="flex flex-col gap-4">
                    <FormField label="Jenis klien" htmlFor="type" required error={form.errors.type}>
                        <Select
                            id="type"
                            value={form.data.type}
                            onChange={(event) => form.setData('type', event.target.value)}
                            invalid={Boolean(form.errors.type)}
                        >
                            <option value="perorangan">Perorangan</option>
                            <option value="instansi">Instansi</option>
                        </Select>
                    </FormField>

                    <FormField label="Nama klien" htmlFor="name" required error={form.errors.name}>
                        <TextInput
                            id="name"
                            value={form.data.name}
                            onChange={(event) => form.setData('name', event.target.value)}
                            invalid={Boolean(form.errors.name)}
                            maxLength={255}
                        />
                    </FormField>

                    <FormField label="Alamat" htmlFor="address" error={form.errors.address}>
                        <Textarea
                            id="address"
                            value={form.data.address}
                            onChange={(event) => form.setData('address', event.target.value)}
                            invalid={Boolean(form.errors.address)}
                        />
                    </FormField>

                    <FormField
                        label="Jatuh tempo bawaan (hari)"
                        htmlFor="default_due_days"
                        hint="Kosongkan untuk memakai pengaturan usaha. Nilai 0 sampai 365."
                        error={form.errors.default_due_days}
                    >
                        <TextInput
                            id="default_due_days"
                            type="number"
                            min={0}
                            max={365}
                            inputMode="numeric"
                            value={form.data.default_due_days}
                            onChange={(event) => form.setData('default_due_days', event.target.value)}
                            invalid={Boolean(form.errors.default_due_days)}
                        />
                    </FormField>

                    <FormField label="Catatan" htmlFor="notes" error={form.errors.notes}>
                        <Textarea
                            id="notes"
                            value={form.data.notes}
                            onChange={(event) => form.setData('notes', event.target.value)}
                            invalid={Boolean(form.errors.notes)}
                        />
                    </FormField>
                </div>

                <div className="mt-6 flex flex-col-reverse gap-2 sm:flex-row sm:justify-end">
                    <Link
                        href={editing ? `/klien/${client.id}` : '/klien'}
                        className="inline-flex min-h-[44px] items-center justify-center rounded-control border border-outline-input bg-surface px-4 text-label text-text hover:bg-surface-muted"
                    >
                        Batal
                    </Link>
                    <Button type="submit" loading={form.processing} disabled={form.processing}>
                        Simpan
                    </Button>
                </div>
            </form>
        </AppLayout>
    );
}
