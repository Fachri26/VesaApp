<?php

namespace App\Services\Parser\Decision;

final readonly class ConflictDetection
{
    /**
     * @param  array<string, mixed>  $proposed
     */
    public function __construct(
        public string $kind,
        public string $reason = 'bentrok',
        public ?string $entryType = null,
        public ?int $candidateId = null,
        public array $proposed = [],
    ) {}

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'kind' => $this->kind,
            'entry_type' => $this->entryType,
            'candidate_id' => $this->candidateId,
            'proposed' => $this->proposed,
        ];
    }
}
