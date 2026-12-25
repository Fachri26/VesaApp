<?php

namespace App\Services\Reports;

/**
 * Margin internal satu baris item dokumen. Tidak pernah masuk snapshot/PDF.
 */
final class ItemMargin
{
    public function __construct(
        public readonly int $position,
        public readonly string $description,
        public readonly string $type,
        public readonly string $qty,
        public readonly int $unitPrice,
        public readonly int $revenue,
        public readonly int $cost,
        public readonly int $margin,
        public readonly ?string $marginPercent,
        public readonly bool $hasCost,
    ) {}

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'position' => $this->position,
            'description' => $this->description,
            'type' => $this->type,
            'qty' => $this->qty,
            'unit_price' => $this->unitPrice,
            'revenue' => $this->revenue,
            'cost' => $this->cost,
            'margin' => $this->margin,
            'margin_percent' => $this->marginPercent,
            'has_cost' => $this->hasCost,
        ];
    }
}
