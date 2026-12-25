import { useForm } from '@inertiajs/react';
import FormField from '../../../Components/FormField';
import TextInput from '../../../Components/TextInput';
import MoneyInput from '../../../Components/MoneyInput';
import Button from '../../../Components/Button';
import type { SettingsValues } from '../types';

interface ThresholdSectionProps {
    values: SettingsValues;
}

export default function ThresholdSection({ values }: ThresholdSectionProps) {
    const form = useForm({
        confirm_below: String(values.confirm_below),
        confirm_above: String(values.confirm_above),
        long_threshold: String(values.long_threshold),
        max_questions: String(values.max_questions),
        expire_hours: String(values.expire_hours),
    });

    const submit = (event: React.FormEvent) => {
        event.preventDefault();
        form.put('/pengaturan/ambang', { preserveScroll: true });
    };

    return (
        <section id="ambang" className="scroll-mt-4 rounded-card border border-outline bg-surface p-4 md:p-6">
            <h2 className="text-section-title text-text">Ambang konfirmasi</h2>
            <p className="mt-1 text-sm text-text-muted">
                Pengeluaran di bawah ambang bawah atau di atas ambang atas selalu dimintakan konfirmasi. Nilai baru
                berlaku untuk pemrosesan berikutnya.
            </p>

            <form onSubmit={submit} className="mt-4 flex flex-col gap-4">
                <div className="grid grid-cols-1 gap-4 sm:grid-cols-2">
                    <FormField
                        label="Ambang bawah"
                        htmlFor="confirm_below"
                        required
                        error={form.errors.confirm_below}
                        hint="Nominal rupiah bulat. Harus lebih kecil dari ambang atas."
                    >
                        <MoneyInput
                            id="confirm_below"
                            value={form.data.confirm_below}
                            onChange={(digits) => form.setData('confirm_below', digits)}
                            invalid={Boolean(form.errors.confirm_below)}
                        />
                    </FormField>

                    <FormField
                        label="Ambang atas"
                        htmlFor="confirm_above"
                        required
                        error={form.errors.confirm_above}
                        hint="Nominal rupiah bulat. Harus lebih besar dari ambang bawah."
                    >
                        <MoneyInput
                            id="confirm_above"
                            value={form.data.confirm_above}
                            onChange={(digits) => form.setData('confirm_above', digits)}
                            invalid={Boolean(form.errors.confirm_above)}
                        />
                    </FormField>

                    <FormField
                        label="Batas panjang pesan"
                        htmlFor="long_threshold"
                        required
                        error={form.errors.long_threshold}
                        hint="500 sampai 4096 karakter."
                    >
                        <TextInput
                            id="long_threshold"
                            type="number"
                            min={500}
                            max={4096}
                            inputMode="numeric"
                            value={form.data.long_threshold}
                            onChange={(event) => form.setData('long_threshold', event.target.value)}
                            invalid={Boolean(form.errors.long_threshold)}
                        />
                    </FormField>

                    <FormField
                        label="Jumlah pertanyaan maksimal"
                        htmlFor="max_questions"
                        required
                        error={form.errors.max_questions}
                        hint="1 sampai 3 pertanyaan."
                    >
                        <TextInput
                            id="max_questions"
                            type="number"
                            min={1}
                            max={3}
                            inputMode="numeric"
                            value={form.data.max_questions}
                            onChange={(event) => form.setData('max_questions', event.target.value)}
                            invalid={Boolean(form.errors.max_questions)}
                        />
                    </FormField>

                    <FormField
                        label="Masa berlaku konfirmasi (jam)"
                        htmlFor="expire_hours"
                        required
                        error={form.errors.expire_hours}
                        hint="1 sampai 72 jam. Tidak mengubah konfirmasi yang sudah menunggu."
                    >
                        <TextInput
                            id="expire_hours"
                            type="number"
                            min={1}
                            max={72}
                            inputMode="numeric"
                            value={form.data.expire_hours}
                            onChange={(event) => form.setData('expire_hours', event.target.value)}
                            invalid={Boolean(form.errors.expire_hours)}
                        />
                    </FormField>
                </div>

                <div className="flex justify-end">
                    <Button type="submit" loading={form.processing} disabled={form.processing}>
                        Simpan ambang
                    </Button>
                </div>
            </form>
        </section>
    );
}
