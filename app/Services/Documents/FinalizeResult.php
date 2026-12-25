<?php

namespace App\Services\Documents;

final readonly class FinalizeResult
{
    public function __construct(
        public int $documentId,
        public string $number,
        public int $version,
        public string $status,
        public ?string $pdfPath,
        public bool $alreadyFinalized = false,
    ) {}
}
