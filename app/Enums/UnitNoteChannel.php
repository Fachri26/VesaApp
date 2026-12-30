<?php

namespace App\Enums;

enum UnitNoteChannel: string
{
    case Telegram = 'telegram';
    case Whatsapp = 'whatsapp';
    case TatapMuka = 'tatap_muka';
    case Telepon = 'telepon';
    case Lainnya = 'lainnya';

    /**
     * @return list<string>
     */
    public static function values(): array
    {
        return array_map(static fn (self $case): string => $case->value, self::cases());
    }
}
