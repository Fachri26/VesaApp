import { useForm } from '@inertiajs/react';
import FormField from '../../../Components/FormField';
import Textarea from '../../../Components/Textarea';
import Button from '../../../Components/Button';

interface ParserSectionProps {
    technicianNames: string[];
}

export default function ParserSection({ technicianNames }: ParserSectionProps) {
    const form = useForm({
        technician_names: technicianNames.join('\n'),
    });

    const errorList = form.errors as Record<string, string | undefined>;
    const technicianError =
        errorList.technician_names ??
        Object.entries(errorList).find(([key]) => key.startsWith('technician_names.'))?.[1];

    const submit = (event: React.FormEvent) => {
        event.preventDefault();
        form.put('/pengaturan/parser', { preserveScroll: true });
    };

    return (
        <section id="teknisi" className="scroll-mt-4 rounded-card border border-outline bg-surface p-4 md:p-6">
            <h2 className="text-section-title text-text">Nama teknisi di chat</h2>
            <p className="mt-1 text-sm text-text-muted">
                Nama ini dipakai kode untuk mengenali baris percakapan milik teknisi saat membaca header tempelan
                WhatsApp. Perbandingan tidak membedakan huruf besar dan kecil.
            </p>

            <form onSubmit={submit} className="mt-4 flex flex-col gap-3">
                <FormField
                    label="Daftar nama teknisi"
                    htmlFor="technician_names"
                    error={technicianError}
                    hint="Satu nama per baris. Contoh: Andi"
                >
                    <Textarea
                        id="technician_names"
                        rows={4}
                        value={form.data.technician_names}
                        onChange={(event) => form.setData('technician_names', event.target.value)}
                        invalid={Boolean(technicianError)}
                    />
                </FormField>

                <div className="flex justify-end">
                    <Button type="submit" loading={form.processing} disabled={form.processing}>
                        Simpan nama teknisi
                    </Button>
                </div>
            </form>
        </section>
    );
}
