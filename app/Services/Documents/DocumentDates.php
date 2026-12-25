<?php

namespace App\Services\Documents;

use Carbon\CarbonImmutable;
use DateTimeInterface;
use InvalidArgumentException;

final class DocumentDates
{
    public const TIMEZONE = 'Asia/Jakarta';

    public const AGING_0_7 = '0-7';

    public const AGING_8_30 = '8-30';

    public const AGING_OVER_30 = '>30';

    private const MONTHS = [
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

    private const MONTHS_SHORT = [
        1 => 'Jan',
        2 => 'Feb',
        3 => 'Mar',
        4 => 'Apr',
        5 => 'Mei',
        6 => 'Jun',
        7 => 'Jul',
        8 => 'Agu',
        9 => 'Sep',
        10 => 'Okt',
        11 => 'Nov',
        12 => 'Des',
    ];

    public function issuedOn(?CarbonImmutable $now = null): CarbonImmutable
    {
        $reference = $now === null
            ? CarbonImmutable::now(self::TIMEZONE)
            : $now->setTimezone(self::TIMEZONE);

        return $reference->startOfDay();
    }

    public function dueDate(CarbonImmutable $issuedOn, ?int $clientDefaultDays, int $settingDays): CarbonImmutable
    {
        $days = $clientDefaultDays ?? $settingDays;

        if ($days < 0) {
            throw new InvalidArgumentException('Jumlah hari jatuh tempo tidak boleh negatif.');
        }

        return $issuedOn->startOfDay()->addDays($days);
    }

    public function validUntil(CarbonImmutable $issuedOn, int $days = 14): CarbonImmutable
    {
        if ($days < 0) {
            throw new InvalidArgumentException('Masa berlaku tidak boleh negatif.');
        }

        return $issuedOn->startOfDay()->addDays($days);
    }

    public function formatTanggal(CarbonImmutable $date): string
    {
        $local = $date->setTimezone(self::TIMEZONE);

        return $local->day.' '.self::MONTHS[$local->month].' '.$local->year;
    }

    public function formatTanggalTabel(CarbonImmutable $date): string
    {
        $local = $date->setTimezone(self::TIMEZONE);

        return $local->day.' '.self::MONTHS_SHORT[$local->month].' '.$local->year;
    }

    public function formatJam(DateTimeInterface|string $time): string
    {
        $local = $time instanceof DateTimeInterface
            ? CarbonImmutable::instance($time)->setTimezone(self::TIMEZONE)
            : CarbonImmutable::parse($time, self::TIMEZONE)->setTimezone(self::TIMEZONE);

        return $local->format('H.i').' WIB';
    }

    public function agingBucket(CarbonImmutable $issuedOn, CarbonImmutable $todayWib): string
    {
        $issued = $issuedOn->setTimezone(self::TIMEZONE)->startOfDay();
        $today = $todayWib->setTimezone(self::TIMEZONE)->startOfDay();
        $days = (int) $issued->diffInDays($today, false);

        if ($days < 0) {
            return self::AGING_0_7;
        }

        if ($days <= 7) {
            return self::AGING_0_7;
        }

        if ($days <= 30) {
            return self::AGING_8_30;
        }

        return self::AGING_OVER_30;
    }
}
