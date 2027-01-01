<?php

namespace App\Services\Reminders;

use App\Models\Schedule;
use App\Support\Wib;

final class AfterAppointmentReminderBuilder
{
    /**
     * @return array{text: string, buttons: list<list<array{text: string, callback_data: string}>>}
     */
    public function build(Schedule $schedule): array
    {
        $time = Wib::fromUtc($schedule->starts_at)->format('H.i');
        $client = (string) ($schedule->client?->name ?? 'Klien');

        return [
            'text' => "Sudah lewat 30 menit sejak jadwal {$time} WIB {$client} ({$schedule->code}). Sudah selesai?",
            'buttons' => [
                [
                    ['text' => 'Sudah', 'callback_data' => "r30:{$schedule->id}:sudah"],
                    ['text' => 'Akan ke sana', 'callback_data' => "r30:{$schedule->id}:jalan"],
                    ['text' => 'Batal', 'callback_data' => "r30:{$schedule->id}:batal"],
                ],
            ],
        ];
    }
}
