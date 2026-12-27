<?php

namespace App\Services\Export;

use Carbon\CarbonImmutable;

final class ExportResult
{
    public function __construct(
        public readonly string $id,
        public readonly int $size,
        public readonly string $sha256,
        public readonly CarbonImmutable $createdAt,
        public readonly string $trigger,
    ) {}

    /**
     * @return array{id: string, size: int, sha256: string, created_at: string, trigger: string}
     */
    public function toArray(): array
    {
        return [
            'id' => $this->id,
            'size' => $this->size,
            'sha256' => $this->sha256,
            'created_at' => $this->createdAt->toIso8601ZuluString(),
            'trigger' => $this->trigger,
        ];
    }
}
