<?php

namespace App\Services\Clients;

use InvalidArgumentException;

final readonly class MatchResult
{
    public const STATUS_COCOK = 'cocok';

    public const STATUS_BANYAK = 'banyak';

    public const STATUS_TIDAK_DIKENAL = 'tidak_dikenal';

    public const STATUS_PERLU_PILIHAN = 'perlu_pilihan';

    public const VIA_ALIAS = 'alias';

    public const VIA_NAMA_KLIEN = 'nama_klien';

    public const VIA_NOMOR = 'nomor';

    public const VIA_PLACEHOLDER = 'placeholder';

    /**
     * @param  list<array{clientId: int, label: string}>  $candidates
     */
    public function __construct(
        public string $status,
        public ?int $clientId,
        public ?int $contactId,
        public array $candidates,
        public ?string $via,
    ) {}

    public static function tidakDikenal(): self
    {
        return new self(self::STATUS_TIDAK_DIKENAL, null, null, [], null);
    }

    public function isResolved(): bool
    {
        return $this->status === self::STATUS_COCOK && $this->clientId !== null;
    }

    public function choose(int $clientId): self
    {
        foreach ($this->candidates as $candidate) {
            if ($candidate['clientId'] === $clientId) {
                return new self(
                    self::STATUS_COCOK,
                    $clientId,
                    $this->contactId,
                    $this->candidates,
                    $this->via,
                );
            }
        }

        throw new InvalidArgumentException("Klien {$clientId} bukan kandidat hasil pencocokan.");
    }
}
