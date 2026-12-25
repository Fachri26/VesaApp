<?php

namespace App\Services\Audit;

use RuntimeException;

class VersionMismatchException extends RuntimeException
{
    /**
     * @param  array<string, mixed>|null  $latest
     */
    public function __construct(
        string $message = 'Versi entri sudah berubah.',
        public readonly ?array $latest = null,
        public readonly ?int $currentVersion = null,
    ) {
        parent::__construct($message);
    }

    /**
     * @return array<string, mixed>|null
     */
    public function latestData(): ?array
    {
        return $this->latest;
    }
}
