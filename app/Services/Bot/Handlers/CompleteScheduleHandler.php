<?php

namespace App\Services\Bot\Handlers;

use App\Models\IncomingMessage;
use App\Models\Schedule;
use App\Services\Audit\EntryWriter;
use App\Services\Audit\VersionMismatchException;
use App\Services\Bot\EntryResolver;
use App\Services\Bot\ScheduleText;
use App\Support\Wib;

final class CompleteScheduleHandler
{
    public function __construct(
        private readonly EntryResolver $resolver,
        private readonly EntryWriter $entries,
    ) {}

    /**
     * @return array{text: string, buttons?: list<list<array{text: string, callback_data: string}>>}
     */
    public function handle(IncomingMessage $message, ?string $explicitCode = null): array
    {
        $target = $this->resolver->resolveTarget($message, $explicitCode);

        if ($target['status'] === 'not_found') {
            return ['text' => 'Kode tidak ditemukan.'];
        }

        if ($target['status'] === 'multiple') {
            return [
                'text' => 'Pilih jadwal yang ingin ditandai selesai:',
                'buttons' => $this->resolver->choiceButtons($target['schedules'], 'selesai', false),
            ];
        }

        if ($target['status'] === 'none') {
            $latest = $this->resolver->latestEditable(3)->all();

            if ($latest === []) {
                return ['text' => 'Tidak ada jadwal yang dapat ditandai selesai.'];
            }

            return [
                'text' => 'Pilih jadwal yang ingin ditandai selesai:',
                'buttons' => $this->resolver->choiceButtons($latest, 'selesai', true),
            ];
        }

        return $this->complete($target['schedule'], $message);
    }

    /**
     * @return array{text: string, buttons?: list<list<array{text: string, callback_data: string}>>}
     */
    public function complete(Schedule $schedule, IncomingMessage $message): array
    {
        if ($schedule->trashed() || $schedule->status->value === 'dibatalkan') {
            return ['text' => "Jadwal {$schedule->code} sudah dibatalkan dan tidak dapat ditandai selesai."];
        }

        if ($schedule->status->value === 'belum_sepakat') {
            return ['text' => "Jadwal {$schedule->code} belum sepakat dan belum dapat ditandai selesai."];
        }

        if ($schedule->status->value === 'selesai') {
            return ['text' => "Jadwal {$schedule->code} sudah selesai."];
        }

        $today = Wib::today();

        try {
            $this->entries->update(
                $schedule,
                (int) $schedule->version,
                [
                    'status' => 'selesai',
                    'completed_on' => $today->toDateString(),
                ],
                (string) $message->telegram_id,
                'bot',
            );
        } catch (VersionMismatchException) {
            return ['text' => 'Data jadwal sudah berubah. Silakan muat ulang lalu coba lagi.'];
        }

        return ['text' => "Jadwal {$schedule->code} ditandai selesai pada ".ScheduleText::dateShort($today).'.'];
    }
}
