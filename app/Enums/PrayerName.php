<?php

namespace App\Enums;

enum PrayerName: string
{
    case Subuh = 'subuh';
    case Zuhur = 'zuhur';
    case Ashar = 'ashar';
    case Magrib = 'magrib';
    case Isya = 'isya';

    /**
     * @return list<string>
     */
    public static function values(): array
    {
        return array_map(static fn (self $case): string => $case->value, self::cases());
    }
}
