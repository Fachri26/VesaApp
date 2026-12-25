import { usePage } from '@inertiajs/react';
import AppLayout from '../Layouts/AppLayout';
import PageHeader from '../Components/PageHeader';
import EmptyState from '../Components/EmptyState';
import type { PageProps } from '../types/inertia';

export default function Beranda() {
    const { auth, nav } = usePage<PageProps>().props;

    return (
        <AppLayout reviewCount={nav.reviewCount} user={auth.user}>
            <PageHeader title="Beranda" description="Ringkasan usaha hari ini." />
            <EmptyState
                title="Belum ada data untuk ditampilkan"
                description="Jadwal hari ini, tagihan jatuh tempo, dan utang pemasok akan tampil di sini setelah fiturnya tersedia."
            />
        </AppLayout>
    );
}
