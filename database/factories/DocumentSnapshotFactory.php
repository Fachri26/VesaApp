<?php

namespace Database\Factories;

use App\Models\Document;
use App\Models\DocumentSnapshot;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<DocumentSnapshot>
 */
class DocumentSnapshotFactory extends Factory
{
    public function definition(): array
    {
        return [
            'document_id' => Document::factory(),
            'version' => 1,
            'data' => ['contoh' => 'data'],
            'pdf_path' => null,
        ];
    }
}
