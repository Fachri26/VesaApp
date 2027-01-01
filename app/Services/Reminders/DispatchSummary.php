<?php

namespace App\Services\Reminders;

final readonly class DispatchSummary
{
    public function __construct(
        public int $sent = 0,
        public int $skipped = 0,
        public int $failed = 0,
    ) {}

    public function total(): int
    {
        return $this->sent + $this->skipped + $this->failed;
    }
}
