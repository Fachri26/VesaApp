import { useState } from 'react';
import { router, useForm } from '@inertiajs/react';
import FormField from '../../../Components/FormField';
import TextInput from '../../../Components/TextInput';
import Button from '../../../Components/Button';
import Table from '../../../Components/Table';
import ConfirmDialog from '../../../Components/ConfirmDialog';
import { formatJamWib, formatTanggal } from '../../../lib/format';
import type { TelegramUserRow } from '../types';

interface TelegramSectionProps {
    users: TelegramUserRow[];
    botTokenConfigured: boolean;
}

export default function TelegramSection({ users, botTokenConfigured }: TelegramSectionProps) {
    const [revokeTarget, setRevokeTarget] = useState<TelegramUserRow | null>(null);
    const [revoking, setRevoking] = useState(false);

    const form = useForm({
        action: 'add',
        telegram_id: '',
        chat_name: '',
    });

    const submit = (event: React.FormEvent) => {
        event.preventDefault();
        form.put('/pengaturan/telegram', {
            preserveScroll: true,
            onSuccess: () => form.reset('telegram_id', 'chat_name'),
        });
    };

    const confirmRevoke = () => {
        if (revokeTarget === null) {
            return;
        }

        setRevoking(true);
        router.put(
            '/pengaturan/telegram',
            { action: 'revoke', telegram_id: String(revokeTarget.telegram_id) },
            {
                preserveScroll: true,
                onFinish: () => {
                    setRevoking(false);
                    setRevokeTarget(null);
                },
            },
        );
    };

    return (
        <section id="telegram" className="scroll-mt-4 rounded-card border border-outline bg-surface p-4 md:p-6">
            <h2 className="text-section-title text-text">Telegram</h2>
            <p className="mt-1 text-sm text-text-muted">
                Daftar akun Telegram yang boleh memakai bot. ID pengembang hanya untuk pengujian dan harus dicabut
                sebelum dipakai nyata.
            </p>

            <div className="mt-4 flex flex-wrap items-center gap-2 rounded-control border border-outline bg-surface-muted px-3 py-2">
                <span className="text-label font-medium text-text">Token bot</span>
                <span
                    className={`inline-flex rounded-pill px-2.5 py-0.5 text-xs font-medium ${
                        botTokenConfigured ? 'bg-success-bg text-success-fg' : 'bg-warning-bg text-warning-fg'
                    }`}
                >
                    {botTokenConfigured ? 'Tersimpan' : 'Belum diisi'}
                </span>
                <span className="text-xs text-text-muted">
                    Token hanya dibaca dari berkas .env dan tidak pernah ditampilkan di halaman ini.
                </span>
            </div>

            <form onSubmit={submit} className="mt-4 rounded-control border border-outline p-4">
                <h3 className="text-label font-semibold text-text">Tambah akun Telegram</h3>
                <div className="mt-3 grid grid-cols-1 gap-3 sm:grid-cols-[minmax(0,1fr)_minmax(0,1fr)_auto] sm:items-end">
                    <FormField label="ID Telegram" htmlFor="telegram_id" required error={form.errors.telegram_id}>
                        <TextInput
                            id="telegram_id"
                            inputMode="numeric"
                            autoComplete="off"
                            value={form.data.telegram_id}
                            onChange={(event) => form.setData('telegram_id', event.target.value)}
                            invalid={Boolean(form.errors.telegram_id)}
                            placeholder="Hanya angka"
                        />
                    </FormField>

                    <FormField label="Nama chat" htmlFor="chat_name" error={form.errors.chat_name}>
                        <TextInput
                            id="chat_name"
                            value={form.data.chat_name}
                            onChange={(event) => form.setData('chat_name', event.target.value)}
                            invalid={Boolean(form.errors.chat_name)}
                            maxLength={100}
                        />
                    </FormField>

                    <Button type="submit" loading={form.processing} disabled={form.processing}>
                        Tambah ID
                    </Button>
                </div>
                <p className="mt-2 text-xs text-text-muted">
                    ID harus berupa angka bulat positif (bigint). Akun yang sudah dicabut dapat diaktifkan kembali
                    dengan menambah ulang ID yang sama.
                </p>
            </form>

            <div className="mt-4">
                <h3 className="mb-2 text-label font-semibold text-text">Akun terdaftar</h3>
                <Table
                    caption="Daftar akun Telegram terdaftar"
                    columns={[
                        {
                            key: 'telegram_id',
                            header: 'ID Telegram',
                            render: (row) => <span className="tabular-nums">{row.telegram_id}</span>,
                        },
                        {
                            key: 'chat_name',
                            header: 'Nama chat',
                            render: (row) => row.chat_name ?? '-',
                        },
                        {
                            key: 'started_at',
                            header: 'Waktu /start',
                            render: (row) =>
                                row.started_at
                                    ? `${formatTanggal(row.started_at)} ${formatJamWib(row.started_at)}`
                                    : '-',
                        },
                        {
                            key: 'status',
                            header: 'Status',
                            render: (row) => (
                                <span
                                    className={`inline-flex whitespace-nowrap rounded-pill px-2.5 py-0.5 text-xs font-medium ${
                                        row.status === 'aktif'
                                            ? 'bg-success-bg text-success-fg'
                                            : 'bg-neutral-bg text-neutral-fg'
                                    }`}
                                >
                                    {row.status === 'aktif' ? 'Aktif' : 'Dicabut'}
                                </span>
                            ),
                        },
                        {
                            key: 'action',
                            header: 'Aksi',
                            render: (row) =>
                                row.status === 'aktif' ? (
                                    <Button variant="secondary" onClick={() => setRevokeTarget(row)}>
                                        Cabut
                                    </Button>
                                ) : (
                                    <span className="text-xs text-text-muted">-</span>
                                ),
                        },
                    ]}
                    rows={users}
                    rowKey={(row) => row.telegram_id}
                    empty="Belum ada akun Telegram terdaftar."
                />
            </div>

            <ConfirmDialog
                open={revokeTarget !== null}
                title="Cabut izin akun Telegram?"
                description={
                    revokeTarget
                        ? `ID ${revokeTarget.telegram_id}${revokeTarget.chat_name ? ` (${revokeTarget.chat_name})` : ''} tidak akan bisa memakai bot lagi. Pesan dari ID ini tidak masuk ke antrean.`
                        : ''
                }
                confirmLabel="Cabut izin"
                variant="danger"
                processing={revoking}
                onConfirm={confirmRevoke}
                onCancel={() => setRevokeTarget(null)}
            />
        </section>
    );
}
