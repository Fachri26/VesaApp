import Button from '../Button';
import FormField from '../FormField';
import MoneyInput from '../MoneyInput';
import Select from '../Select';
import Textarea from '../Textarea';
import { formatJamWib, formatRupiah, formatTanggalTabel } from '../../lib/format';
import type { UnitNoteChannelOption, UnitStatusLogRow } from './types';

interface ApprovalFormProps {
    status: string;
    version: number;
    channels: UnitNoteChannelOption[];
    amount: string;
    channel: string;
    evidence: string;
    latestApproval: UnitStatusLogRow | null;
    processing?: boolean;
    errors?: Record<string, string | undefined>;
    onChange: (field: 'amount' | 'channel' | 'evidence', value: string) => void;
    onApprove: () => void;
}

const CHANNEL_LABELS: Record<string, string> = {
    telegram: 'Telegram',
    whatsapp: 'WhatsApp',
    tatap_muka: 'Tatap muka',
    telepon: 'Telepon',
    lainnya: 'Lainnya',
};

export default function ApprovalForm({
    status,
    version,
    channels,
    amount,
    channel,
    evidence,
    latestApproval,
    processing = false,
    errors = {},
    onChange,
    onApprove,
}: ApprovalFormProps) {
    const waiting = status === 'menunggu_persetujuan';

    return (
        <section
            data-version={version}
            className="rounded-card bg-gradient-to-br from-primary to-primary-deep p-5 text-on-primary"
        >
            <h2 className="text-section-title text-on-primary">Persetujuan biaya</h2>

            {latestApproval ? (
                <div className="mt-3 rounded-control bg-white/10 p-3 text-sm">
                    <p className="text-lg font-semibold tabular-nums text-on-primary">
                        {formatRupiah(latestApproval.approved_amount)}
                    </p>
                    <p className="mt-1 text-xs text-accent-soft">
                        {CHANNEL_LABELS[latestApproval.channel ?? ''] ?? latestApproval.channel ?? '-'} ·{' '}
                        {formatTanggalTabel(latestApproval.created_at)} {formatJamWib(latestApproval.created_at)} ·{' '}
                        {latestApproval.actor}
                    </p>
                </div>
            ) : (
                <p className="mt-2 text-sm text-accent-soft">Belum ada persetujuan biaya yang dicatat.</p>
            )}

            {waiting ? (
                <div className="mt-4 flex flex-col gap-3">
                    <p className="text-xs text-accent-soft">
                        Isi nominal bila klien sudah setuju, lalu tekan Lanjut ke Dikerjakan. Kosongkan nominal untuk
                        mencatat tanpa persetujuan.
                    </p>

                    <FormField label="Nominal disetujui" htmlFor="approval-amount" error={errors.approved_amount}>
                        <MoneyInput
                            id="approval-amount"
                            value={amount}
                            onChange={(digits) => onChange('amount', digits)}
                            invalid={Boolean(errors.approved_amount)}
                            disabled={processing}
                        />
                    </FormField>

                    <FormField label="Saluran persetujuan" htmlFor="approval-channel" error={errors.channel}>
                        <Select
                            id="approval-channel"
                            value={channel}
                            onChange={(event) => onChange('channel', event.target.value)}
                            invalid={Boolean(errors.channel)}
                            disabled={processing}
                        >
                            <option value="">Pilih saluran</option>
                            {channels.map((option) => (
                                <option key={option.value} value={option.value}>
                                    {option.label}
                                </option>
                            ))}
                        </Select>
                    </FormField>

                    <FormField label="Bukti atau catatan persetujuan" htmlFor="approval-evidence" error={errors.evidence}>
                        <Textarea
                            id="approval-evidence"
                            value={evidence}
                            rows={2}
                            maxLength={2000}
                            onChange={(event) => onChange('evidence', event.target.value)}
                            invalid={Boolean(errors.evidence)}
                            disabled={processing}
                        />
                    </FormField>

                    <div className="flex justify-end">
                        <Button variant="emphasis" onClick={onApprove} loading={processing} disabled={processing}>
                            Catat persetujuan
                        </Button>
                    </div>
                </div>
            ) : (
                <p className="mt-3 text-xs text-accent-soft">
                    Persetujuan biaya dicatat saat unit berada di tahap Menunggu persetujuan.
                </p>
            )}
        </section>
    );
}
