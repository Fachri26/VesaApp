<?php

namespace Database\Factories;

use App\Enums\ClientType;
use App\Models\Client;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<Client>
 */
class ClientFactory extends Factory
{
    public function definition(): array
    {
        return [
            'type' => fake()->randomElement(ClientType::cases())->value,
            'name' => fake()->name(),
            'address' => fake()->address(),
            'notes' => null,
            'default_due_days' => 7,
            'merged_into_id' => null,
            'archived_at' => null,
        ];
    }

    public function instansi(): static
    {
        return $this->state(fn (): array => [
            'type' => ClientType::Instansi->value,
            'name' => fake()->company(),
        ]);
    }

    public function perorangan(): static
    {
        return $this->state(fn (): array => [
            'type' => ClientType::Perorangan->value,
        ]);
    }
}
