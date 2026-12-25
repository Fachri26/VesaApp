import { useRef, useState } from 'react';
import { router, useForm } from '@inertiajs/react';
import FormField from '../../../Components/FormField';
import TextInput from '../../../Components/TextInput';
import Textarea from '../../../Components/Textarea';
import Button from '../../../Components/Button';
import ConfirmDialog from '../../../Components/ConfirmDialog';
import type { BusinessProfileData } from '../types';

interface ProfileSectionProps {
    profile: BusinessProfileData;
}

type AssetKey = 'logo' | 'stamp' | 'signature';

const ASSETS: { key: AssetKey; label: string; hint: string; urlKey: keyof BusinessProfileData }[] = [
    {
        key: 'logo',
        label: 'Logo usaha',
        hint: 'PNG atau JPG, maksimal 1 MB. Disimpan di penyimpanan privat.',
        urlKey: 'logo_url',
    },
    {
        key: 'stamp',
        label: 'Stempel',
        hint: 'PNG transparan, maksimal 1 MB.',
        urlKey: 'stamp_url',
    },
    {
        key: 'signature',
        label: 'Tanda tangan',
        hint: 'PNG transparan, maksimal 1 MB.',
        urlKey: 'signature_url',
    },
];

function AssetUploader({
    assetKey,
    label,
    hint,
    url,
}: {
    assetKey: AssetKey;
    label: string;
    hint: string;
    url: string | null;
}) {
    const inputRef = useRef<HTMLInputElement | null>(null);
    const [confirmDelete, setConfirmDelete] = useState(false);
    const [deleting, setDeleting] = useState(false);

    const form = useForm<{ file: File | null }>({ file: null });
    const errors = form.errors as Record<string, string | undefined>;
    const error = errors[assetKey] ?? errors.file;

    const submit = (event: React.FormEvent) => {
        event.preventDefault();

        if (form.data.file === null) {
            return;
        }

        form.post(`/pengaturan/profil/aset/${assetKey}`, {
            forceFormData: true,
            preserveScroll: true,
            onSuccess: () => {
                form.reset('file');
                if (inputRef.current) {
                    inputRef.current.value = '';
                }
            },
        });
    };

    const remove = () => {
        setDeleting(true);
        router.delete(`/pengaturan/profil/aset/${assetKey}`, {
            preserveScroll: true,
            onFinish: () => {
                setDeleting(false);
                setConfirmDelete(false);
            },
        });
    };

    return (
        <div className="rounded-control border border-outline p-4">
            <div className="flex flex-col gap-3 sm:flex-row sm:items-start sm:justify-between">
                <div className="min-w-0">
                    <h3 className="text-label font-semibold text-text">{label}</h3>
                    <p className="mt-0.5 text-xs text-text-muted">{hint}</p>
                </div>
                {url ? (
                    <img
                        src={url}
                        alt={label}
                        className="h-20 w-auto max-w-[180px] rounded border border-outline bg-surface-muted object-contain p-1"
                    />
                ) : (
                    <span className="text-xs text-text-muted">Belum ada berkas.</span>
                )}
            </div>

            <form onSubmit={submit} className="mt-3 flex flex-col gap-3">
                <FormField label={`Pilih berkas ${label.toLowerCase()}`} htmlFor={`asset-${assetKey}`} error={error}>
                    <input
                        ref={inputRef}
                        id={`asset-${assetKey}`}
                        type="file"
                        accept={assetKey === 'logo' ? 'image/png,image/jpeg' : 'image/png'}
                        onChange={(event) => form.setData('file', event.target.files?.[0] ?? null)}
                        className="block w-full text-sm text-text file:mr-3 file:min-h-[44px] file:rounded-control file:border-0 file:bg-surface-muted file:px-4 file:text-label file:text-text"
                    />
                </FormField>

                <div className="flex flex-wrap justify-end gap-2">
                    {url ? (
                        <Button variant="secondary" onClick={() => setConfirmDelete(true)}>
                            Hapus aset
                        </Button>
                    ) : null}
                    <Button type="submit" loading={form.processing} disabled={form.processing || form.data.file === null}>
                        Unggah {label.toLowerCase()}
                    </Button>
                </div>
            </form>

            <ConfirmDialog
                open={confirmDelete}
                title={`Hapus ${label.toLowerCase()}?`}
                description="Aset hanya dapat dihapus bila tidak dirujuk oleh dokumen atau snapshot. Berkas lama yang sudah dirujuk tetap aman."
                confirmLabel="Hapus aset"
                variant="danger"
                processing={deleting}
                onConfirm={remove}
                onCancel={() => setConfirmDelete(false)}
            />
        </div>
    );
}

export default function ProfileSection({ profile }: ProfileSectionProps) {
    const form = useForm({
        name: profile.name,
        address: profile.address,
        phone: profile.phone ?? '',
        email: profile.email ?? '',
        bank_account: profile.bank_account ?? '',
        default_payment_terms: profile.default_payment_terms ?? '',
        default_warranty: profile.default_warranty ?? '',
        default_notes: profile.default_notes ?? '',
    });

    const submit = (event: React.FormEvent) => {
        event.preventDefault();
        form.put('/pengaturan/profil', {
            preserveScroll: true,
            preserveState: true,
        });
    };

    return (
        <section id="profil" className="scroll-mt-4 rounded-card border border-outline bg-surface p-4 md:p-6">
            <h2 className="text-section-title text-text">Profil usaha</h2>
            <p className="mt-1 text-sm text-text-muted">
                Nama dan alamat dipakai di semua dokumen. Perubahan profil tidak mengubah dokumen yang sudah final.
            </p>

            <form onSubmit={submit} className="mt-4 flex flex-col gap-4">
                <div className="grid grid-cols-1 gap-4 sm:grid-cols-2">
                    <FormField label="Nama usaha" htmlFor="profile_name" required error={form.errors.name}>
                        <TextInput
                            id="profile_name"
                            value={form.data.name}
                            onChange={(event) => form.setData('name', event.target.value)}
                            invalid={Boolean(form.errors.name)}
                            maxLength={255}
                        />
                    </FormField>

                    <FormField label="Telepon" htmlFor="profile_phone" error={form.errors.phone}>
                        <TextInput
                            id="profile_phone"
                            value={form.data.phone}
                            onChange={(event) => form.setData('phone', event.target.value)}
                            invalid={Boolean(form.errors.phone)}
                            maxLength={50}
                        />
                    </FormField>

                    <FormField label="Email" htmlFor="profile_email" error={form.errors.email}>
                        <TextInput
                            id="profile_email"
                            type="email"
                            value={form.data.email}
                            onChange={(event) => form.setData('email', event.target.value)}
                            invalid={Boolean(form.errors.email)}
                            maxLength={255}
                        />
                    </FormField>
                </div>

                <FormField label="Alamat usaha" htmlFor="profile_address" required error={form.errors.address}>
                    <Textarea
                        id="profile_address"
                        rows={3}
                        value={form.data.address}
                        onChange={(event) => form.setData('address', event.target.value)}
                        invalid={Boolean(form.errors.address)}
                    />
                </FormField>

                <FormField
                    label="Rekening pembayaran"
                    htmlFor="profile_bank_account"
                    error={form.errors.bank_account}
                    hint="Teks multi-baris: nama bank, nomor rekening, atas nama."
                >
                    <Textarea
                        id="profile_bank_account"
                        rows={3}
                        value={form.data.bank_account}
                        onChange={(event) => form.setData('bank_account', event.target.value)}
                        invalid={Boolean(form.errors.bank_account)}
                    />
                </FormField>

                <FormField
                    label="Syarat pembayaran baku"
                    htmlFor="profile_default_payment_terms"
                    error={form.errors.default_payment_terms}
                >
                    <Textarea
                        id="profile_default_payment_terms"
                        rows={2}
                        value={form.data.default_payment_terms}
                        onChange={(event) => form.setData('default_payment_terms', event.target.value)}
                        invalid={Boolean(form.errors.default_payment_terms)}
                    />
                </FormField>

                <FormField label="Garansi baku" htmlFor="profile_default_warranty" error={form.errors.default_warranty}>
                    <Textarea
                        id="profile_default_warranty"
                        rows={2}
                        value={form.data.default_warranty}
                        onChange={(event) => form.setData('default_warranty', event.target.value)}
                        invalid={Boolean(form.errors.default_warranty)}
                    />
                </FormField>

                <FormField label="Catatan baku" htmlFor="profile_default_notes" error={form.errors.default_notes}>
                    <Textarea
                        id="profile_default_notes"
                        rows={2}
                        value={form.data.default_notes}
                        onChange={(event) => form.setData('default_notes', event.target.value)}
                        invalid={Boolean(form.errors.default_notes)}
                    />
                </FormField>

                <div className="flex justify-end">
                    <Button type="submit" loading={form.processing} disabled={form.processing}>
                        Simpan profil usaha
                    </Button>
                </div>
            </form>

            <div className="mt-6 flex flex-col gap-4">
                <div>
                    <h3 className="text-label font-semibold text-text">Aset dokumen</h3>
                    <p className="mt-0.5 text-xs text-text-muted">
                        Berkas disimpan di disk privat dan hanya dapat dilihat admin melalui URL bertanda tangan yang
                        berlaku singkat. Mengganti aset tidak menimpa berkas lama.
                    </p>
                </div>

                {ASSETS.map((asset) => (
                    <AssetUploader
                        key={asset.key}
                        assetKey={asset.key}
                        label={asset.label}
                        hint={asset.hint}
                        url={profile[asset.urlKey] as string | null}
                    />
                ))}
            </div>
        </section>
    );
}
