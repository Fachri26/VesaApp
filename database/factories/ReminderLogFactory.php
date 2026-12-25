<?php

namespace Database\Factories;

use App\Models\ReminderLog;
use App\Models\Schedule;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<ReminderLog>
 */
class ReminderLogFactory extends Factory
{
    public function definition(): array
    {
        return [
            'schedule_id' => null,
            'kind' => 'pagi',
            'date' => now('Asia/Jakarta')->toDateString(),
            'sent_at' => null,
            'failed_at' => null,
        ];
    }

    public function susulan30(Schedule $schedule): static
    {
        return $this->state(fn (): array => [
            'schedule_id' => $schedule->id,
            'kind' => 'susulan_30',
        ]);
    }
}
