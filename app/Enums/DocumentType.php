<?php

namespace App\Enums;

enum DocumentType: string
{
    case Invoice = 'invoice';
    case Quote = 'quote';
    case Receipt = 'receipt';

    /**
     * @return list<string>
     */
    public static function values(): array
    {
        return array_map(static fn (self $case): string => $case->value, self::cases());
    }
}
