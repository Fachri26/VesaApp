<?php

namespace Database\Factories;

use App\Enums\DocumentStatus;
use App\Enums\DocumentType;
use App\Models\Client;
use App\Models\Document;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<Document>
 */
class DocumentFactory extends Factory
{
    public function definition(): array
    {
        return [
            'type' => DocumentType::Invoice->value,
            'number' => null,
            'client_id' => Client::factory(),
            'contact_id' => null,
            'schedule_id' => null,
            'source_quote_id' => null,
            'subject' => fake()->sentence(3),
            'job_location' => fake()->address(),
            'issued_on' => '2026-12-25',
            'due_on' => '2027-01-01',
            'discount' => 0,
            'tax_percent' => 0,
            'total' => 0,
            'status' => DocumentStatus::Draft->value,
            'version' => 1,
            'work_completed_on' => null,
            'valid_until' => null,
            'estimated_days' => null,
            'payment_terms' => null,
            'warranty' => null,
            'notes' => null,
            'unlocked_at' => null,
            'unlocked_by' => null,
        ];
    }

    public function quote(): static
    {
        return $this->state(fn (): array => [
            'type' => DocumentType::Quote->value,
            'due_on' => null,
            'valid_until' => '2027-01-25',
        ]);
    }

    public function receipt(): static
    {
        return $this->state(fn (): array => [
            'type' => DocumentType::Receipt->value,
            'due_on' => null,
        ]);
    }

    public function terkirim(): static
    {
        return $this->state(fn (): array => [
            'status' => DocumentStatus::Terkirim->value,
            'number' => 'INV-001/VC/XII/2026',
        ]);
    }
}
