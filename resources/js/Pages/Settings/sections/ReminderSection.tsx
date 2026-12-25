import { useForm } from '@inertiajs/react';
import FormField from '../../../Components/FormField';
import TextInput from '../../../Components/TextInput';
import Button from '../../../Components/Button';
import type { SettingsValues } from '../types';

interface ReminderSectionProps {
    values: SettingsValues;
}

export default function ReminderSection({ values }: ReminderSectionProps) {
    const form = useForm({
        morning_time: values.morning_time,
        morning_enabled: values.morning_enabled,
        morning_empty_message: values.morning_empty_message,
        catchup_window_hours: String(values.catchup_window_hours),
    });

    const submit = (event: React.FormEvent) => {
        event.preventDefault();
        form.put('/pengaturan/pengingat', { preserveScroll: true });
    };

    return (
        <section id="pengingat" className="scroll-mt-4 rounded-card border border-outline bg-surface p-4 md:p-6">
            <h2 className="text-section-title text-text">Pengingat pagi</h2>
            <p className="mt-1 text-sm text-text-muted">
                Bot mengirim ringkasan jadwal hari ini pada jam yang dipilih (WIB).
            </p>

            <form onSubmit={submit} className="mt-4 flex flex-col gap-4">
                <div className="grid grid-cols-1 gap-4 sm:grid-cols-2">
                    <FormField
                        label="Jam pengingat"
                        htmlFor="morning_time"
                        required
                        error={form.errors.morning_time}
                        hint="Format 24 jam WIB, misalnya 07:00."
                    >
                        <TextInput
                            id="morning_time"
                            type="time"
                            value={form.data.morning_time}
                            onChange={(event) => form.setData('morning_time', event.target.value)}
                            invalid={Boolean(form.errors.morning_time)}
                        />
                    </FormField>

                    <FormField
                        label="Batas susulan (jam)"
                        htmlFor="catchup_window_hours"
                        required
                        error={form.errors.catchup_window_hours}
                        hint="0 sampai 12 jam. 0 berarti tanpa susulan."
                    >
                        <TextInput
                            id="catchup_window_hours"
                            type="number"
                            min={0}
                            max={12}
                            inputMode="numeric"
                            value={form.data.catchup_window_hours}
                            onChange={(event) => form.setData('catchup_window_hours', event.target.value)}
                            invalid={Boolean(form.errors.catchup_window_hours)}
                        />
                    </FormField>
                </div>

                <div className="flex flex-col gap-3">
                    <label htmlFor="morning_enabled" className="flex items-center gap-2 text-sm text-text">
                        <input
                            id="morning_enabled"
                            type="checkbox"
                            checked={form.data.morning_enabled}
                            onChange={(event) => form.setData('morning_enabled', event.target.checked)}
                            className="h-5 w-5 rounded border-outline-input accent-primary"
                        />
                        <span>Kirim pengingat pagi</span>
                    </label>

                    <label htmlFor="morning_empty_message" className="flex items-center gap-2 text-sm text-text">
                        <input
                            id="morning_empty_message"
                            type="checkbox"
                            checked={form.data.morning_empty_message}
                            onChange={(event) => form.setData('morning_empty_message', event.target.checked)}
                            className="h-5 w-5 rounded border-outline-input accent-primary"
                        />
                        <span>Kirim pesan walau tidak ada jadwal hari ini</span>
                    </label>

                    {form.errors.morning_enabled ? (
                        <p role="alert" className="text-xs text-danger-fg">
                            {form.errors.morning_enabled}
                        </p>
                    ) : null}
                    {form.errors.morning_empty_message ? (
                        <p role="alert" className="text-xs text-danger-fg">
                            {form.errors.morning_empty_message}
                        </p>
                    ) : null}
                </div>

                <div className="flex justify-end">
                    <Button type="submit" loading={form.processing} disabled={form.processing}>
                        Simpan pengingat
                    </Button>
                </div>
            </form>
        </section>
    );
}
