<?php

namespace App\Services\Bot\Handlers;

use App\Enums\EntryType;
use App\Models\IncomingMessage;
use App\Models\Schedule;
use App\Services\Audit\EntryWriter;
use App\Services\Audit\VersionMismatchException;
use App\Services\Bot\EntryResolver;
use App\Services\Entries\ReferencedEntryGuard;
use Carbon\CarbonImmutable;

final class CancelEntryHandler
{
    public function __construct(
        private readonly EntryResolver $resolver,
        private readonly EntryWriter $entries,
        private readonly ReferencedEntryGuard $guard,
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

        $documents = $this->guard->referencingDocuments(EntryType::Schedule, (int) $schedule->id);

        if ($documents !== []) {
            $numbers = array_values(array_filter(array_map(
                static fn (array $document): ?string => $document['number'],
                $documents,
            ), static fn (?string $number): bool => $number !== null && $number !== ''));

            $label = $numbers !== [] ? implode(', ', $numbers) : 'dokumen keuangan';

            return [
                'text' => "Jadwal {$schedule->code} dirujuk dokumen {$label} sehingga tidak dapat dibatalkan lewat bot. Pembatalan harus dilakukan admin di web dengan alasan.",
            ];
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
