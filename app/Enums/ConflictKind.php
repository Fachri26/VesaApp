<?php

namespace App\Enums;

enum ConflictKind: string
{
    case K1 = 'K1';
    case K2 = 'K2';
    case K3 = 'K3';
    case K4 = 'K4';
    case K5 = 'K5';
    case K6 = 'K6';
    case K7 = 'K7';
    case K8 = 'K8';
    case K9 = 'K9';
    case K10 = 'K10';
    case K11 = 'K11';
    case K12 = 'K12';

    /**
     * K10 dan K12 adalah aturan tetap sehingga tidak dibuka sebagai kasus beropsi.
     */
    public function hasOptions(): bool
    {
        return $this !== self::K10 && $this !== self::K12;
    }

    /**
     * @return list<string>
     */
    public static function values(): array
    {
        return array_map(static fn (self $case): string => $case->value, self::cases());
    }
}
