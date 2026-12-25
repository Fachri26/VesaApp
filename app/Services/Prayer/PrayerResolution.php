<?php

namespace App\Services\Prayer;

use App\Enums\PrayerName;
use Carbon\CarbonImmutable;

final readonly class PrayerResolution
{
    /**
     * @param  list<string>  $reasons
     */
    public function __construct(
        public PrayerName $nama,
        public ?string $keterangan,
        public ?CarbonImmutable $at,
        public bool $ambiguous,
        public array $reasons = [],
    ) {}

    public static function ambiguous(PrayerName $nama, ?string $keterangan, string $reason): self
    {
        return new self($nama, $keterangan, null, true, [$reason]);
    }

    public function isResolved(): bool
    {
        return ! $this->ambiguous && $this->at !== null;
    }
}
