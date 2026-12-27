<?php

namespace App\Services\Reminders;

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

    public function markFailed(string $date): void
    {
        DB::table('pengingat_log')
            ->where('schedule_id', null)
            ->where('kind', 'pagi')
            ->where('date', $date)
            ->update([
                'sent_at' => null,
                'failed_at' => now('UTC'),
            ]);
    }
}
