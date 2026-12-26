<?php

namespace App\Services\Conflicts\Detection;

final readonly class DuplicatePasteMatch
{
    public function __construct(
        public int $messageId,
        public int $updateId,
        public ?string $entryType = null,
        public ?int $entryId = null,
        public ?string $entryCode = null,
    ) {}
}
