<?php

namespace App\Services\Reports;

/**
 * Margin internal satu dokumen. Hanya untuk panel admin, bukan snapshot/PDF.
 */
final class DocumentMargin
{
    /**
     * @param  list<ItemMargin>  $items
     */
    public function __construct(
        public readonly int $documentId,
        public readonly array $items,
        public readonly int $subtotal,
        public readonly int $discount,
        public readonly int $totalModal,
        public readonly int $dasar,
        public readonly int $labaKotor,
        public readonly ?string $persen,
    ) {}

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'document_id' => $this->documentId,
            'items' => array_map(static fn (ItemMargin $item): array => $item->toArray(), $this->items),
            'subtotal' => $this->subtotal,
            'discount' => $this->discount,
            'total_modal' => $this->totalModal,
            'dasar' => $this->dasar,
            'laba_kotor' => $this->labaKotor,
            'persen' => $this->persen,
        ];
    }
}
