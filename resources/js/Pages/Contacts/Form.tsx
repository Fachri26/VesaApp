import { useState } from 'react';
import { Link, router, useForm, usePage } from '@inertiajs/react';
import AppLayout from '../../Layouts/AppLayout';
import PageHeader from '../../Components/PageHeader';
import FormField from '../../Components/FormField';
import TextInput from '../../Components/TextInput';
import Textarea from '../../Components/Textarea';
import Button from '../../Components/Button';
import ConfirmDialog from '../../Components/ConfirmDialog';
import Toast from '../../Components/Toast';
import type { PageProps } from '../../types/inertia';

interface ContactFormData {
    id: number;
    name: string;
    phone: string | null;
    notes: string | null;
    aliases: { id: number; alias: string }[];
    clients: { id: number; name: string }[];
}

interface Props extends PageProps {
    contact: ContactFormData | null;
    clientContext: { id: number; name: string } | null;
}

export default function ContactForm() {
    const { auth, nav, contact, clientContext } = usePage<Props>().props;
    const editing = contact !== null;
    const [toast, setToast] = useState<string | null>(null);
    const [confirmDelete, setConfirmDelete] = useState(false);
    const [alias, setAlias] = useState('');
    const [aliasError, setAliasError] = useState<string | null>(null);

    const form = useForm({
        name: contact?.name ?? '',
        phone: contact?.phone ?? '',
        notes: contact?.notes ?? '',
        client_id: clientContext?.id ?? null,
    });

    const submit = (event: React.FormEvent) => {
        event.preventDefault();

        if (editing) {
            form.put(`/kontak/${contact.id}`, {
                preserveScroll: true,
                onSuccess: () => setToast('Kontak berhasil diperbarui.'),
            });
        } else {
            form.post('/kontak');
        }
    };

    const addAlias = (event: React.FormEvent) => {
        event.preventDefault();
        if (!editing) {
            return;
        }

        router.post(
            `/kontak/${contact.id}/alias`,
            { alias },
            {
                preserveScroll: true,
                onSuccess: () => {
                    setAlias('');
                    setAliasError(null);
                    setToast('Alias ditambahkan.');
                },
                onError: (errors) => setAliasError(errors.alias ?? 'Alias gagal disimpan.'),
            },
        );
    };

    return (
        <AppLayout reviewCount={nav.reviewCount} currentPath="/klien" user={auth.user}>
            <PageHeader
                title={editing ? 'Ubah kontak' : 'Tambah kontak'}
                description={
                    editing
                        ? `Perbarui data ${contact.name} dan aliasnya.`
                        : clientContext
                          ? `Kontak baru untuk ${clientContext.name}.`
                          : 'Isi data kontak baru.'
                }
            />

            <div className="grid max-w-4xl gap-4 md:grid-cols-2">
                <form
                    onSubmit={submit}
                    className="rounded-card border border-outline bg-surface p-4 md:p-6"
                >
                    <div className="flex flex-col gap-4">
                        <FormField label="Nama kontak" htmlFor="contact-name" required error={form.errors.name}>
                            <TextInput
                                id="contact-name"
                                value={form.data.name}
                                onChange={(event) => form.setData('name', event.target.value)}
                                invalid={Boolean(form.errors.name)}
                            />
                        </FormField>
                        <FormField label="Nomor telepon" htmlFor="contact-phone" error={form.errors.phone}>
                            <TextInput
                                id="contact-phone"
                                value={form.data.phone}
                                onChange={(event) => form.setData('phone', event.target.value)}
                                invalid={Boolean(form.errors.phone)}
                            />
                        </FormField>
                        <FormField label="Catatan" htmlFor="contact-notes" error={form.errors.notes}>
                            <Textarea
                                id="contact-notes"
                                value={form.data.notes}
                                onChange={(event) => form.setData('notes', event.target.value)}
                                invalid={Boolean(form.errors.notes)}
                            />
                        </FormField>
                    </div>

                    <div className="mt-6 flex flex-col-reverse gap-2 sm:flex-row sm:justify-end">
                        <Link
                            href={clientContext ? `/klien/${clientContext.id}` : '/klien'}
                            className="inline-flex min-h-[44px] items-center justify-center rounded-control border border-outline-input bg-surface px-4 text-label text-text hover:bg-surface-muted"
                        >
                            Batal
                        </Link>
                        <Button type="submit" loading={form.processing} disabled={form.processing}>
                            Simpan
                        </Button>
                    </div>
                </form>

                {editing ? (
                    <div className="flex flex-col gap-4">
                        <section className="rounded-card border border-outline bg-surface p-4 md:p-6">
                            <h2 className="mb-3 text-section-title text-text">Alias</h2>
                            {contact.aliases.length === 0 ? (
                                <p className="mb-3 text-sm text-text-muted">Belum ada alias.</p>
                            ) : (
                                <ul className="mb-3 flex flex-col gap-2">
                                    {contact.aliases.map((item) => (
                                        <li key={item.id} className="flex items-center justify-between gap-2">
                                            <span className="break-words text-sm text-text">{item.alias}</span>
                                            <Button
                                                variant="secondary"
                                                onClick={() =>
                                                    router.delete(`/kontak/${contact.id}/alias/${item.id}`, {
                                                        preserveScroll: true,
                                                        onSuccess: () => setToast('Alias dihapus.'),
                                                    })
                                                }
                                            >
                                                Hapus alias
                                            </Button>
                                        </li>
                                    ))}
                                </ul>
                            )}
                            <form onSubmit={addAlias} className="flex flex-col gap-2">
                                <FormField label="Tambah alias" htmlFor="alias" error={aliasError}>
                                    <TextInput
                                        id="alias"
                                        value={alias}
                                        onChange={(event) => setAlias(event.target.value)}
                                        invalid={aliasError !== null}
                                    />
                                </FormField>
                                <div>
                                    <Button type="submit" variant="secondary" disabled={alias.trim() === ''}>
                                        Tambah alias
                                    </Button>
                                </div>
                            </form>
                        </section>

                        <section className="rounded-card border border-outline bg-surface p-4 md:p-6">
                            <h2 className="mb-3 text-section-title text-text">Klien terkait</h2>
                            {contact.clients.length === 0 ? (
                                <p className="text-sm text-text-muted">Kontak ini belum tertaut ke klien mana pun.</p>
                            ) : (
                                <ul className="flex flex-col gap-1.5">
                                    {contact.clients.map((client) => (
                                        <li key={client.id}>
                                            <Link
                                                href={`/klien/${client.id}`}
                                                className="text-primary underline"
                                            >
                                                {client.name}
                                            </Link>
                                        </li>
                                    ))}
                                </ul>
                            )}
                        </section>

                        <section className="rounded-card border border-outline bg-surface p-4 md:p-6">
                            <h2 className="mb-2 text-section-title text-text">Hapus kontak</h2>
                            <p className="mb-3 text-sm text-text-muted">
                                Menghapus kontak tidak menghapus jadwal atau dokumen yang pernah merujuknya.
                            </p>
                            <Button variant="danger" onClick={() => setConfirmDelete(true)}>
                                Hapus kontak
                            </Button>
                        </section>
                    </div>
                ) : null}
            </div>

            {editing ? (
                <ConfirmDialog
                    open={confirmDelete}
                    title={`Hapus kontak ${contact.name}?`}
                    description="Kontak dilepas dari semua klien dan dihapus permanen. Riwayat jadwal dan dokumen tetap tersimpan."
                    confirmLabel="Hapus kontak"
                    variant="danger"
                    onCancel={() => setConfirmDelete(false)}
                    onConfirm={() => router.delete(`/kontak/${contact.id}`)}
                />
            ) : null}

            <Toast message={toast} onClose={() => setToast(null)} />
        </AppLayout>
    );
}
