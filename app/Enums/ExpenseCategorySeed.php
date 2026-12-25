<?php

namespace App\Enums;

enum ExpenseCategorySeed: string
{
    case Sparepart = 'sparepart';
    case MaterialInstalasi = 'material instalasi';
    case Transport = 'transport';
    case Alat = 'alat';
    case Konsumsi = 'konsumsi';
    case Komunikasi = 'komunikasi';
    case LainLain = 'lain-lain';

    /**
     * @return list<string>
     */
    public static function names(): array
    {
        return array_map(static fn (self $case): string => $case->value, self::cases());
    }
}
