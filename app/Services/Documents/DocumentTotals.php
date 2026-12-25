<?php

namespace App\Services\Documents;

final readonly class DocumentTotals
{
    /**
     * @param  list<array{amount: int}>  $lines
     */
    public function __construct(
        public array $lines,
        public int $subtotal,
        public int $discount,
        public int $tax,
        public int $total,
        public int $roundingDelta,
    ) {}
}
