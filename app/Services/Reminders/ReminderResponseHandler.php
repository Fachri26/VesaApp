<?php

namespace App\Services\Reminders;

use App\Enums\EntryType;
use App\Models\IncomingMessage;
use App\Models\Schedule;
use App\Services\Audit\AuditLogger;
use App\Services\Entries\ReferencedEntryGuard;
use App\Services\Telegram\ConfirmationService;
use Illuminate\Support\Facades\DB;

final class ReminderResponseHandler
{
    public function __construct(
        private readonly ConfirmationService $confirmations,
        private readonly AuditLogger $audit,
        private readonly ReferencedEntryGuard $guard,
    ) {}

    public function handle(IncomingMessage $message, string $data): string
    {
        $parts = explode(':', $data);

        if (count($parts) !== 3 || $parts[0] !== 'r30') {
            return ConfirmationService::STALE_TEXT;
        }

        $scheduleId = $parts[1];
        $action = strtolower($parts[2]);

        if ($scheduleId === '' || ! ctype_digit($scheduleId) || (int) $scheduleId <= 0) {
            return ConfirmationService::STALE_TEXT;
        }

        if (! in_array($action, ['sudah', 'jalan', 'batal'], true)) {
            return ConfirmationService::STALE_TEXT;
        }

        $schedule = Schedule::withTrashed()->with('client')->find((int) $scheduleId);

        if (! $schedule instanceof Schedule) {
            return ConfirmationService::STALE_TEXT;
        }

        if (! $this->ownedBySender($message, $schedule)) {
            return ConfirmationService::STALE_TEXT;
        }

        if ($schedule->trashed() || $schedule->status->value !== 'terjadwal') {
            return ConfirmationService::STALE_TEXT;
        }

        $actor = (string) $message->telegram_id;

        if ($action === 'jalan') {
            $this->audit->log(
                $actor,
                'reminder_response',
                [
                    'schedule_id' => (int) $schedule->id,
                    'aksi' => 'jalan',
                    'version' => (int) $schedule->version,
                ],
                'schedule',
                (int) $schedule->id,
            );

            return 'Baik, ditunggu.';
        }

        if ($action === 'batal') {
            $documents = $this->guard->referencingDocuments(EntryType::Schedule, (int) $schedule->id);

            if ($documents !== []) {
                $numbers = array_values(array_filter(array_map(
                    static fn (array $document): ?string => $document['number'],
                    $documents,
                ), static fn (?string $number): bool => $number !== null && $number !== ''));

                $label = $numbers !== [] ? implode(', ', $numbers) : 'dokumen keuangan';

                $this->audit->log(
                    $actor,
                    'reminder_response',
                    [
                        'schedule_id' => (int) $schedule->id,
                        'aksi' => 'batal',
                        'version' => (int) $schedule->version,
                        'result' => 'dirujuk_dokumen',
                    ],
                    'schedule',
                    (int) $schedule->id,
                );

                return "Jadwal {$schedule->code} dirujuk dokumen {$label} sehingga tidak dapat dibatalkan lewat bot. Pembatalan harus dilakukan admin di web dengan alasan.";
            }

            $question = "Batalkan jadwal {$schedule->code}? Status jadwal akan menjadi dibatalkan.";
        } else {
            $question = "Tandai jadwal {$schedule->code} selesai? Status jadwal akan menjadi selesai dengan tanggal selesai hari ini (WIB).";
        }

        $this->confirmations->openReminderResponse(
            $message,
            [
                'jenis' => 'reminder_response',
                'schedule_id' => (int) $schedule->id,
                'aksi' => $action,
                'version' => (int) $schedule->version,
            ],
            $question,
        );

        return 'Konfirmasi diperlukan.';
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

        if ($row->telegram_id !== null && (int) $row->telegram_id !== (int) $message->telegram_id) {
            return false;
        }

        return true;
    }
}
