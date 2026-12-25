<?php

namespace App\Services\Parser\Ai;

final readonly class AiParseResult
{
    /**
     * @param  list<array<string, mixed>>  $entries
     */
    public function __construct(
        public array $entries,
        public float $confidence,
        public bool $exceedsMaxEntries = false,
    ) {}

    /**
     * @return list<array<string, mixed>>
     */
    public function entriesOfType(string $jenis): array
    {
        return array_values(array_filter(
            $this->entries,
            static fn (array $entry): bool => ($entry['jenis'] ?? null) === $jenis,
        ));
    }

    public function hasEntries(): bool
    {
        foreach ($this->entries as $entry) {
            if (($entry['jenis'] ?? 'tidak_ada') !== 'tidak_ada') {
                return true;
            }
        }

        return false;
    }

    /**
     * @return array{entries: list<array<string, mixed>>}
     */
    public function toArray(): array
    {
        return ['entries' => $this->entries];
    }
}
