import { useForm } from '@inertiajs/react';
import FormField from '../../../Components/FormField';
import Select from '../../../Components/Select';
import Button from '../../../Components/Button';
import type { ConflictSetting } from '../types';

interface ConflictSectionProps {
    conflicts: ConflictSetting[];
}

export default function ConflictSection({ conflicts }: ConflictSectionProps) {
    const form = useForm<{ options: Record<string, string> }>({
        options: Object.fromEntries(conflicts.map((conflict) => [conflict.key, conflict.value])),
    });

    const errors = form.errors as Record<string, string | undefined>;

    const submit = (event: React.FormEvent) => {
        event.preventDefault();
        form.put('/pengaturan/bentrok', { preserveScroll: true });
    };

    return (
        <section id="bentrok" className="scroll-mt-4 rounded-card border border-outline bg-surface p-4 md:p-6">
            <h2 className="text-section-title text-text">Penanganan bentrok</h2>
            <p className="mt-1 text-sm text-text-muted">
                Pilih opsi untuk setiap jenis bentrok K1 sampai K9. Opsi bertanda Disarankan adalah bawaan. Aturan
                tetap K10 dan K12 tidak dapat diubah.
            </p>

            <form onSubmit={submit} className="mt-4 flex flex-col gap-4">
                {errors.options ? (
                    <p role="alert" className="rounded-control border border-danger-fg/30 bg-danger-bg px-3 py-2 text-sm text-danger-fg">
                        {errors.options}
                    </p>
                ) : null}

                <div className="flex flex-col gap-4">
                    {conflicts.map((conflict) => {
                        const error = errors[`options.${conflict.key}`];

                        return (
                            <FormField
                                key={conflict.key}
                                label={`${conflict.key} — ${conflict.label}`}
                                htmlFor={`conflict-${conflict.key}`}
                                error={error}
                            >
                                <Select
                                    id={`conflict-${conflict.key}`}
                                    value={form.data.options[conflict.key] ?? conflict.default}
                                    onChange={(event) =>
                                        form.setData('options', {
                                            ...form.data.options,
                                            [conflict.key]: event.target.value,
                                        })
                                    }
                                    invalid={Boolean(error)}
                                >
                                    {Object.entries(conflict.options).map(([code, label]) => (
                                        <option key={code} value={code}>
                                            {code}. {label}
                                            {code === conflict.default ? ' (Disarankan)' : ''}
                                        </option>
                                    ))}
                                </Select>
                            </FormField>
                        );
                    })}
                </div>

                <div className="flex justify-end">
                    <Button type="submit" loading={form.processing} disabled={form.processing}>
                        Simpan opsi bentrok
                    </Button>
                </div>
            </form>
        </section>
    );
}
