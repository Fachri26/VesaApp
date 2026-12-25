<?php

namespace App\Services\Schedules;

use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

final class EntryCodeGenerator
{
    /**
     * @var array<string, string>
     */
    private const SEQUENCES = [
        'J' => 'schedule_code_seq',
        'P' => 'expense_code_seq',
    ];

    public function next(string $prefix): string
    {
        $normalized = strtoupper($prefix);

        if (! isset(self::SEQUENCES[$normalized])) {
            throw new InvalidArgumentException("Prefix kode entri tidak dikenal: {$prefix}.");
        }

        $value = DB::selectOne(
            'SELECT nextval(?::regclass) AS value',
            [self::SEQUENCES[$normalized]],
        )->value;

        return $normalized.'-'.$value;
    }
}
