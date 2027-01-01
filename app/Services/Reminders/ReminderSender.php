<?php

namespace App\Services\Reminders;

use App\Enums\ReminderKind;
use App\Services\Messaging\Outbox;
use Illuminate\Support\Facades\DB;

final class ReminderSender
{
    public function __construct(
        private readonly Outbox $outbox,
    ) {}

    public function send(int $telegramId, string $text, string $date): void
    {
        $this->outbox->enqueue(
            "reminder:pagi:{$date}",
            $telegramId,
            'teks',
            ['text' => $text],
            $telegramId,
        );
    }

    /**
     * @param  list<list<array{text: string, callback_data: string}>>  $buttons
     */
    public function sendAfterAppointment(
        int $scheduleId,
        string $date,
        int $telegramId,
        string $text,
        array $buttons,
    ): void {
        $this->outbox->enqueue(
            "reminder:susulan_30:{$scheduleId}:{$date}:{$telegramId}",
            $telegramId,
            'tombol',
            [
                'text' => $text,
                'buttons' => $buttons,
            ],
            $telegramId,
        );
    }

    public function markFailed(string $date): void
    {
        DB::table('pengingat_log')
            ->where('schedule_id', null)
            ->where('kind', ReminderKind::Pagi->value)
            ->where('date', $date)
            ->update([
                'sent_at' => null,
                'failed_at' => now('UTC'),
            ]);
    }

    public function markAfterAppointmentFailed(int $scheduleId, string $date): void
    {
        DB::table('pengingat_log')
            ->where('schedule_id', $scheduleId)
            ->where('kind', ReminderKind::Susulan30->value)
            ->where('date', $date)
            ->update([
                'sent_at' => null,
                'failed_at' => now('UTC'),
            ]);
    }
}
