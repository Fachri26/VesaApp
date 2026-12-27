<?php

namespace App\Services\Bot;

use App\Enums\EntryType;
use App\Models\IncomingMessage;
use App\Models\Schedule;
use App\Services\Audit\EntryWriter;
use App\Services\Audit\VersionMismatchException;
use App\Services\Bot\Handlers\ReplayCallbackHandler;
use App\Services\Messaging\Outbox;
use App\Services\Telegram\ConfirmationService;
use App\Services\Telegram\ScheduleCallback;
use App\Support\Wib;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

final class ScheduleCallbackHandler
{
    public function __construct(
        private readonly EntryResolver $resolver,
        private readonly EntryWriter $entries,
        private readonly Outbox $outbox,
        private readonly ReplayCallbackHandler $replayCallbacks,
    ) {}

    public function handle(IncomingMessage $message, ScheduleCallback $callback): string
    {
        if ($callback->action === 'lainnya') {
            return 'Sebutkan kode entri, misalnya batal J-12.';
        }

        $schedule = $this->resolver->findById($callback->scheduleId, true);

        if (! $schedule instanceof Schedule) {
            return ConfirmationService::STALE_TEXT;
        }

        if (! $this->ownedBySender($message, $schedule)) {
            return ConfirmationService::STALE_TEXT;
        }

        if ($schedule->trashed() || $schedule->status->value === 'dibatalkan') {
            return ConfirmationService::STALE_TEXT;
        }

        if ((int) $callback->version !== (int) $schedule->version) {
            return ConfirmationService::STALE_TEXT;
        }

        return match ($callback->action) {
            'replay' => $this->replayCallbacks->handle($message, EntryType::Schedule, (int) $schedule->id, (string) $schedule->code),
            'ubah' => $this->askEdit($message, $schedule),
            'batal' => $this->cancel($message, $schedule),
            'selesai' => $this->complete($message, $schedule),
            default => ConfirmationService::STALE_TEXT,
        };
    }

    private function ownedBySender(IncomingMessage $message, Schedule $schedule): bool
    {
        if ($message->chat_id === null || $message->message_id === null) {
            return true;
        }

        $row = DB::table('outbound_messages')
            ->where('telegram_message_id', $message->message_id)
            ->orderByDesc('id')
            ->first();

        if ($row === null) {
            return true;
        }

        if ((int) $row->chat_id !== (int) $message->chat_id) {
            return false;
        }

        if ($row->telegram_id === null) {
            return true;
        }

        if ((int) $row->telegram_id !== (int) $message->telegram_id) {
            return false;
        }

        $payload = json_decode((string) $row->payload, true);

        if (is_array($payload) && is_string($payload['text'] ?? null)) {
            return str_contains($payload['text'], $schedule->code);
        }

        return true;
    }

    private function askEdit(IncomingMessage $message, Schedule $schedule): string
    {
        $this->outbox->enqueue(
            "cb:ubah:{$message->id}",
            (int) ($message->chat_id ?? $message->telegram_id),
            'teks',
            [
                'text' => "Sebutkan perubahan untuk jadwal {$schedule->code}, misalnya: ubah {$schedule->code} lokasi Jl. Melati No. 9. Untuk banyak field, ubah lewat web.",
            ],
            (int) $message->telegram_id,
        );

        return 'Silakan sebutkan perubahan.';
    }

    private function cancel(IncomingMessage $message, Schedule $schedule): string
    {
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
            return ConfirmationService::STALE_TEXT;
        }

        $this->editSummary($message, "Jadwal {$schedule->code} dibatalkan.");

        return 'Jadwal dibatalkan.';
    }

    private function complete(IncomingMessage $message, Schedule $schedule): string
    {
        if ($schedule->status->value === 'selesai') {
            return "Jadwal {$schedule->code} sudah selesai.";
        }

        if ($schedule->status->value === 'belum_sepakat') {
            return "Jadwal {$schedule->code} belum sepakat dan belum dapat ditandai selesai.";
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
            return ConfirmationService::STALE_TEXT;
        }

        $this->editSummary(
            $message,
            "Jadwal {$schedule->code} selesai pada ".ScheduleText::dateShort($today).'.',
        );

        return 'Jadwal ditandai selesai.';
    }

    private function editSummary(IncomingMessage $message, string $text): void
    {
        if ($message->message_id === null || $message->chat_id === null) {
            return;
        }

        $this->outbox->enqueue(
            "cb:edit:{$message->id}",
            (int) $message->chat_id,
            'edit',
            [
                'message_id' => (int) $message->message_id,
                'text' => $text,
                'buttons' => [],
            ],
            (int) $message->telegram_id,
        );
    }
}
