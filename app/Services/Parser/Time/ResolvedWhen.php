<?php

namespace App\Services\Parser\Time;

use Carbon\CarbonImmutable;

final readonly class ResolvedWhen
{
    private const HARI = [
        0 => 'Minggu',
        1 => 'Senin',
        2 => 'Selasa',
        3 => 'Rabu',
        4 => 'Kamis',
        5 => 'Jumat',
        6 => 'Sabtu',
    ];

    private const BULAN = [
        1 => 'Januari',
        2 => 'Februari',
        3 => 'Maret',
        4 => 'April',
        5 => 'Mei',
        6 => 'Juni',
        7 => 'Juli',
        8 => 'Agustus',
        9 => 'September',
        10 => 'Oktober',
        11 => 'November',
        12 => 'Desember',
    ];

    /**
     * @param  list<string>  $ambiguities
     */
    public function __construct(
        public ?CarbonImmutable $startsAt,
        public ?CarbonImmutable $windowEnd,
        public bool $timeExact,
        public bool $tentative,
        public CarbonImmutable $tanggalWib,
        public ?int $durationMin,
        public bool $tanggalLampau,
        public array $ambiguities,
    ) {}

    public function isResolved(): bool
    {
        return $this->startsAt !== null;
    }

    public function hasAmbiguity(string $reason): bool
    {
        return in_array($reason, $this->ambiguities, true);
    }

    public function tanggalLengkapWib(): string
    {
        $date = $this->tanggalWib->setTimezone('Asia/Jakarta');

        return self::HARI[$date->dayOfWeek].', '.$date->day.' '.self::BULAN[$date->month].' '.$date->year;
    }
}
