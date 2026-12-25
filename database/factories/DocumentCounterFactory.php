<?php

namespace Database\Factories;

use App\Enums\DocumentType;
use App\Models\DocumentCounter;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<DocumentCounter>
 */
class DocumentCounterFactory extends Factory
{
    public function definition(): array
    {
        return [
            'type' => DocumentType::Invoice->value,
            'year' => 2026,
            'last_number' => 0,
        ];
    }
}
