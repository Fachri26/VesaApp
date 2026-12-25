<?php

namespace Database\Factories;

use App\Enums\JobType;
use App\Enums\ScheduleStatus;
use App\Models\Client;
use App\Models\Schedule;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<Schedule>
 */
class ScheduleFactory extends Factory
{
    public function definition(): array
    {
        return [
            'client_id' => Client::factory(),
            'contact_id' => null,
            'job_type' => fake()->randomElement(JobType::cases())->value,
            'starts_at' => now()->addDay()->setTime(10, 0),
            'window_end' => null,
            'duration_min' => 60,
            'time_exact' => true,
            'location' => fake()->address(),
            'problem' => fake()->sentence(),
            'status' => ScheduleStatus::Terjadwal->value,
            'completed_on' => null,
            'version' => 1,
            'reminder_enabled' => true,
        ];
    }

    public function belumSepakat(): static
    {
        return $this->state(fn (): array => [
            'status' => ScheduleStatus::BelumSepakat->value,
            'starts_at' => null,
            'time_exact' => false,
        ]);
    }
}
