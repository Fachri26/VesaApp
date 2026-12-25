<?php

namespace App\Services\Bot\Handlers;

use App\Models\IncomingMessage;
use App\Models\Schedule;
use App\Services\Audit\EntryWriter;
use App\Services\Audit\VersionMismatchException;
use App\Services\Bot\EntryResolver;
use App\Services\Bot\ScheduleText;
use App\Support\Wib;
use Carbon\CarbonImmutable;

final class EditEntryHandler
{
    public function __construct(
        private readonly EntryResolver $resolver,
        private readonly EntryWriter $entries,
    ) {}

    /**
     * @return array{text: string, buttons?: list<list<array{text: string, callback_data: string}>>}
     */
    public function handle(IncomingMessage $message, ?string $explicitCode = null, string $remainder = ''): array
    {
        $target = $this->resolver->resolveTarget($message, $explicitCode);

        if ($target['status'] === 'not_found') {
            return ['text' => 'Kode tidak ditemukan.'];
        }

        if ($target['status'] === 'multiple') {
            return [
                'text' => 'Pilih jadwal yang ingin diubah:',
                'buttons' => $this->resolver->choiceButtons($target['schedules'], 'ubah', false),
            ];
        }

        if ($target['status'] === 'none') {
            $latest = $this->resolver->latestEditable(3)->all();

            if ($latest === []) {
                return ['text' => 'Tidak ada jadwal yang dapat diubah.'];
            }

            return [
                'text' => 'Pilih jadwal yang ingin diubah:',
                'buttons' => $this->resolver->choiceButtons($latest, 'ubah', true),
            ];
        }

        /** @var Schedule $schedule */
        $schedule = $target['schedule'];

        if ($schedule->trashed() || $schedule->status->value === 'dibatalkan') {
            return ['text' => "Jadwal {$schedule->code} sudah dibatalkan dan tidak dapat diubah."];
        }

        $changes = $this->parseChanges($remainder, $schedule);

        if ($changes === []) {
            return [
                'text' => "Apa yang ingin diubah pada jadwal {$schedule->code}? Sebutkan satu field, misalnya: ubah {$schedule->code} lokasi Jl. Melati No. 9. Untuk banyak field, ubah lewat web.",
            ];
        }

        return $this->applyUpdate($schedule, (int) $schedule->version, $changes, $message);
    }

    /**
     * @param  array<string, mixed>  $changes
     * @return array{text: string, buttons?: list<list<array{text: string, callback_data: string}>>}
     */
    public function applyUpdate(Schedule $schedule, int $expectedVersion, array $changes, IncomingMessage $message): array
    {
        if ($changes === []) {
            return ['text' => 'Tidak ada perubahan yang dikenali.'];
        }

        try {
            $this->entries->update(
                $schedule,
                $expectedVersion,
                $changes,
                (string) $message->telegram_id,
                'bot',
            );
        } catch (VersionMismatchException) {
            $fresh = Schedule::query()->with('client')->withTrashed()->find($schedule->id);
            $latest = $fresh instanceof Schedule
                ? ScheduleText::summary($fresh)
                : 'data terbaru tidak tersedia';

            return ['text' => "Jadwal sudah diubah di tempat lain. Data terbaru: {$latest}."];
        }

        return ['text' => "Jadwal {$schedule->code} diperbarui."];
    }

    /**
     * @return array<string, mixed>
     */
    private function parseChanges(string $remainder, Schedule $schedule): array
    {
        $text = trim($remainder);

        if ($text === '') {
            return [];
        }

        if (preg_match('/^lokasi\s*[:\-]?\s*(.+)$/iu', $text, $match) === 1) {
            return ['location' => trim($match[1])];
        }

        if (preg_match('/^masalah\s*[:\-]?\s*(.+)$/iu', $text, $match) === 1) {
            return ['problem' => trim($match[1])];
        }

        if (preg_match('/^durasi\s+(\d{1,4})\s*(?:menit)?$/iu', $text, $match) === 1) {
            $minutes = (int) $match[1];

            return $minutes > 0 ? ['duration_min' => $minutes] : [];
        }

        if (preg_match('/^jenis\s+(.+)$/iu', $text, $match) === 1) {
            $value = mb_strtolower(trim($match[1]));
            $jobType = match (true) {
                str_contains($value, 'laptop'), str_contains($value, 'komputer') => 'laptop_komputer',
                str_contains($value, 'cctv') => 'cctv',
                str_contains($value, 'listrik'), str_contains($value, 'jaringan') => 'listrik_jaringan',
                default => 'lainnya',
            };

            return ['job_type' => $jobType];
        }

        if (preg_match('/^jam\s+(\d{1,2})[.:](\d{2})$/iu', $text, $match) === 1) {
            $hour = (int) $match[1];
            $minute = (int) $match[2];

            if ($hour > 23 || $minute > 59) {
                return [];
            }

            if ($hour >= 1 && $hour <= 6) {
                $hour += 12;
            }

            $base = $schedule->starts_at !== null
                ? Wib::fromUtc($schedule->starts_at)
                : Wib::today();
            $wib = CarbonImmutable::instance($base)->setTime($hour, $minute);

            return [
                'starts_at' => $wib->utc(),
                'time_exact' => true,
                'window_end' => null,
            ];
        }

        return [];
    }
}
