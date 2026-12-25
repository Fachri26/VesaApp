<?php

namespace Database\Factories;

use App\Enums\ItemType;
use App\Models\Document;
use App\Models\DocumentItem;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<DocumentItem>
 */
class DocumentItemFactory extends Factory
{
    public function definition(): array
    {
        return [
            'document_id' => Document::factory(),
            'type' => ItemType::Jasa->value,
            'description' => fake()->sentence(3),
            'qty' => 1,
            'unit' => 'unit',
            'unit_price' => 100000,
            'position' => 0,
        ];
    }
}
