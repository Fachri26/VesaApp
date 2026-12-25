import { useState } from 'react';
import { Link, usePage } from '@inertiajs/react';
import AppLayout from '../../Layouts/AppLayout';
import PageHeader from '../../Components/PageHeader';
import TelegramSection from './sections/TelegramSection';
import ParserSection from './sections/ParserSection';
import ThresholdSection from './sections/ThresholdSection';
import ReminderSection from './sections/ReminderSection';
import ConflictSection from './sections/ConflictSection';
import ProfileSection from './sections/ProfileSection';
import type { PageProps } from '../../types/inertia';
import type { BusinessProfileData, ConflictSetting, SettingsValues, TelegramUserRow } from './types';

interface Props extends PageProps {
    values: SettingsValues;
    conflicts: ConflictSetting[];
    telegramUsers: TelegramUserRow[];
    botTokenConfigured: boolean;
    warnings: string[];
    profile: BusinessProfileData;
}

const NAV_ITEMS: { id: string; label: string }[] = [
    { id: 'profil', label: 'Profil usaha' },
    { id: 'telegram', label: 'Telegram' },
    { id: 'teknisi', label: 'Nama teknisi' },
    { id: 'ambang', label: 'Ambang konfirmasi' },
    { id: 'pengingat', label: 'Pengingat' },
    { id: 'bentrok', label: 'Penanganan bentrok' },
];

export default function SettingsIndex() {
    const { auth, nav, values, conflicts, telegramUsers, botTokenConfigured, warnings, profile } =
        usePage<Props>().props;
    const [activeSection, setActiveSection] = useState('profil');

    return (
        <AppLayout reviewCount={nav.reviewCount} currentPath="/pengaturan" user={auth.user}>
            <PageHeader
                title="Pengaturan"
                description="Profil usaha, bot Telegram, nama teknisi, ambang konfirmasi, pengingat, dan opsi penanganan bentrok."
            />

            {warnings.length > 0 ? (
                <div
                    role="alert"
                    className="mb-4 flex flex-col gap-1 rounded-card border border-warning-fg/30 bg-warning-bg px-4 py-3 text-sm text-warning-fg"
                >
                    {warnings.map((warning) => (
                        <p key={warning}>{warning}</p>
                    ))}
                </div>
            ) : null}

            <div className="grid grid-cols-1 gap-4 lg:grid-cols-[220px_minmax(0,1fr)] lg:items-start">
                <nav
                    aria-label="Bagian pengaturan"
                    className="rounded-card border border-outline bg-surface p-3 lg:sticky lg:top-4"
                >
                    <ul className="flex flex-col gap-1">
                        {NAV_ITEMS.map((item) => {
                            const active = activeSection === item.id;

                            return (
                                <li key={item.id}>
                                    <a
                                        href={`#${item.id}`}
                                        onClick={() => setActiveSection(item.id)}
                                        aria-current={active ? 'true' : undefined}
                                        className={`block min-h-[44px] rounded-control px-3 py-2 text-sm leading-6 transition-colors duration-150 ${
                                            active
                                                ? 'bg-primary-soft font-semibold text-primary'
                                                : 'text-text hover:bg-surface-muted'
                                        }`}
                                    >
                                        {item.label}
                                    </a>
                                </li>
                            );
                        })}
                        <li>
                            <Link
                                href="/pengeluaran/kategori"
                                className="block min-h-[44px] rounded-control px-3 py-2 text-sm leading-6 text-text transition-colors duration-150 hover:bg-surface-muted"
                            >
                                Kategori pengeluaran
                            </Link>
                        </li>
                    </ul>
                </nav>

                <div className="flex min-w-0 flex-col gap-4">
                    <ProfileSection profile={profile} />
                    <TelegramSection users={telegramUsers} botTokenConfigured={botTokenConfigured} />
                    <ParserSection technicianNames={values.technician_names} />
                    <ThresholdSection values={values} />
                    <ReminderSection values={values} />
                    <ConflictSection conflicts={conflicts} />

                    <section id="kategori" className="scroll-mt-4 rounded-card border border-outline bg-surface p-4 md:p-6">
                        <h2 className="text-section-title text-text">Kategori pengeluaran</h2>
                        <p className="mt-1 text-sm text-text-muted">
                            Tambah, ganti nama, atau nonaktifkan kategori pengeluaran di halaman Pengeluaran. Kategori
                            nonaktif tidak ditawarkan pada form pengeluaran baru.
                        </p>
                        <div className="mt-3">
                            <Link
                                href="/pengeluaran/kategori"
                                className="inline-flex min-h-[44px] items-center justify-center rounded-control border border-outline-input bg-surface px-4 text-label text-text hover:bg-surface-muted"
                            >
                                Kelola kategori pengeluaran
                            </Link>
                        </div>
                    </section>

                    <section id="ekspor" className="scroll-mt-4 rounded-card border border-outline bg-surface p-4 md:p-6">
                        <h2 className="text-section-title text-text">Ekspor data</h2>
                        <p className="mt-1 text-sm text-text-muted">
                            Ekspor data terenkripsi akan ditautkan ke halaman ini setelah fitur ekspor tersedia.
                        </p>
                    </section>
                </div>
            </div>
        </AppLayout>
    );
}
