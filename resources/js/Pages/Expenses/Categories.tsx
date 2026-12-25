import { Link, router, useForm, usePage } from '@inertiajs/react';
import AppLayout from '../../Layouts/AppLayout';
import PageHeader from '../../Components/PageHeader';
import FormField from '../../Components/FormField';
import TextInput from '../../Components/TextInput';
import Button from '../../Components/Button';
import type { PageProps } from '../../types/inertia';

interface CategoryRow {
    id: number;
    name: string;
    is_active: boolean;
    usage_count: number;
    created_at: string | null;
}

interface Props extends PageProps {
    categories: CategoryRow[];
}

function CategoryItem({ category }: { category: CategoryRow }) {
    const form = useForm({
        name: category.name,
        is_active: category.is_active,
    });

    const rename = (event: React.FormEvent) => {
        event.preventDefault();
        form.put(`/pengeluaran/kategori/${category.id}`, { preserveScroll: true });
    };

    const toggleActive = () => {
        router.put(
            `/pengeluaran/kategori/${category.id}`,
            { name: category.name, is_active: !category.is_active },
            { preserveScroll: true },
        );
    };

    return (
        <li className="flex flex-col gap-3 border-t border-outline px-4 py-3 first:border-t-0 sm:flex-row sm:items-end sm:justify-between">
            <form onSubmit={rename} className="flex flex-1 flex-col gap-2 sm:flex-row sm:items-end">
                <div className="flex-1">
                    <FormField label="Nama kategori" htmlFor={`category-${category.id}`} error={form.errors.name}>
                        <TextInput
                            id={`category-${category.id}`}
                            value={form.data.name}
                            onChange={(event) => form.setData('name', event.target.value)}
                            invalid={Boolean(form.errors.name)}
                            maxLength={100}
                        />
                    </FormField>
                </div>
                <Button type="submit" variant="secondary" loading={form.processing} disabled={form.processing}>
                    Simpan nama
                </Button>
            </form>

            <div className="flex flex-wrap items-center gap-2">
                <span
                    className={`inline-flex rounded-pill px-2.5 py-0.5 text-xs font-medium ${
                        category.is_active ? 'bg-success-bg text-success-fg' : 'bg-neutral-bg text-neutral-fg'
                    }`}
                >
                    {category.is_active ? 'Aktif' : 'Nonaktif'}
                </span>
                <span className="text-xs text-text-muted">{category.usage_count} dipakai</span>
                <Button variant="secondary" onClick={toggleActive}>
                    {category.is_active ? 'Nonaktifkan' : 'Aktifkan'}
                </Button>
            </div>
        </li>
    );
}

export default function ExpenseCategories() {
    const { auth, nav, categories } = usePage<Props>().props;
    const createForm = useForm({ name: '' });

    const submit = (event: React.FormEvent) => {
        event.preventDefault();
        createForm.post('/pengeluaran/kategori', {
            preserveScroll: true,
            onSuccess: () => createForm.reset(),
        });
    };

    return (
        <AppLayout reviewCount={nav.reviewCount} currentPath="/pengeluaran" user={auth.user}>
            <div className="mb-3">
                <Link href="/pengeluaran" className="text-sm text-primary hover:underline">
                    ← Kembali ke pengeluaran
                </Link>
            </div>

            <PageHeader
                title="Kategori pengeluaran"
                description="Tambah atau ganti nama kategori. Kategori nonaktif tidak ditawarkan pada form pengeluaran baru."
            />

            <form onSubmit={submit} className="mb-4 rounded-card border border-outline bg-surface p-4 md:p-6">
                <div className="flex flex-col gap-3 sm:flex-row sm:items-end">
                    <div className="flex-1">
                        <FormField label="Nama kategori baru" htmlFor="new-category-name" required error={createForm.errors.name}>
                            <TextInput
                                id="new-category-name"
                                value={createForm.data.name}
                                onChange={(event) => createForm.setData('name', event.target.value)}
                                invalid={Boolean(createForm.errors.name)}
                                maxLength={100}
                            />
                        </FormField>
                    </div>
                    <Button type="submit" loading={createForm.processing} disabled={createForm.processing}>
                        Tambah kategori
                    </Button>
                </div>
            </form>

            <section className="rounded-card border border-outline bg-surface">
                <h2 className="sr-only">Daftar kategori</h2>
                {categories.length === 0 ? (
                    <p className="p-6 text-sm text-text-muted">Belum ada kategori pengeluaran.</p>
                ) : (
                    <ul>
                        {categories.map((category) => (
                            <CategoryItem key={category.id} category={category} />
                        ))}
                    </ul>
                )}
            </section>

            <p className="mt-3 text-xs text-text-muted">
                Kategori yang sudah dipakai tidak dapat dihapus. Nonaktifkan agar tidak ditawarkan pada form baru dan
                pemrosesan AI berikutnya.
            </p>
        </AppLayout>
    );
}
