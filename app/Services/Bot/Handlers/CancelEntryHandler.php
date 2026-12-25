<?php

namespace App\Services\Bot\Handlers;

use App\Models\IncomingMessage;
use App\Models\Schedule;
use App\Services\Audit\EntryWriter;
use App\Services\Audit\VersionMismatchException;
use App\Services\Bot\EntryResolver;
use Carbon\CarbonImmutable;

final class CancelEntryHandler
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
                'text' => 'Pilih jadwal yang ingin dibatalkan:',
                'buttons' => $this->resolver->choiceButtons($target['schedules'], 'batal', false),
            ];
        }

        if ($target['status'] === 'none') {
            $latest = $this->resolver->latestEditable(3)->all();

            if ($latest === []) {
                return ['text' => 'Tidak ada jadwal yang dapat dibatalkan.'];
            }

            return [
                'text' => 'Pilih jadwal yang ingin dibatalkan:',
                'buttons' => $this->resolver->choiceButtons($latest, 'batal', true),
            ];
        }

        return $this->cancel($target['schedule'], $message);
    }

    /**
     * @return array{text: string, buttons?: list<list<array{text: string, callback_data: string}>>}
     */
    public function cancel(Schedule $schedule, IncomingMessage $message): array
    {
        if ($schedule->trashed() || $schedule->status->value === 'dibatalkan') {
            return ['text' => "Jadwal {$schedule->code} sudah dibatalkan."];
        }

        try {
            $this->entries->update(
                $schedule,
                (int) $schedule->version,
                [
                    'status' => 'dibatalkan',
                    'deleted_at' => CarbonImmutable::now('UTC'),
                ],
                (string) $message->telegram_id,
                'bot',
            );
        } catch (VersionMismatchException) {
            return ['text' => 'Data jadwal sudah berubah. Silakan muat ulang lalu coba lagi.'];
        }

        return ['text' => "Jadwal {$schedule->code} dibatalkan."];
    }
}
