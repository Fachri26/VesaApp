<?php

namespace App\Services\Parser\Decision;

final readonly class ConflictDetection
{
    public function __construct(
        public string $kind,
        public string $reason = 'bentrok',
    ) {}
}
