<?php

namespace App\Support;

use Carbon\CarbonImmutable;
use DateTimeInterface;

final class Wib
{
    public const TIMEZONE = 'Asia/Jakarta';

    public static function now(): CarbonImmutable
    {
        return CarbonImmutable::now(self::TIMEZONE);
    }

    public static function today(): CarbonImmutable
    {
        return self::now()->startOfDay();
    }

    public static function parse(string $value): CarbonImmutable
    {
        return CarbonImmutable::parse($value, self::TIMEZONE);
    }

    public static function fromUtc(DateTimeInterface $utc): CarbonImmutable
    {
        return CarbonImmutable::instance($utc)->setTimezone(self::TIMEZONE);
    }

    public static function toUtc(DateTimeInterface $wib): CarbonImmutable
    {
        return CarbonImmutable::instance($wib)->setTimezone('UTC');
    }
}
