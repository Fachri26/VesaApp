<?php

namespace App\Services\Conflicts\Handlers;

use App\Enums\ConflictKind;
use App\Models\ConflictCase;
use App\Services\Conflicts\ConflictHandler;
use InvalidArgumentException;

class K7Handler implements ConflictHandler
{
    public function kind(): string
    {
        return ConflictKind::K7->value;
    }

    /**
     * @return array<string, string>
     */
    public function options(): array
    {
        return [
            'A' => 'Abaikan dan beri tahu "Sudah tercatat"',
            'B' => 'Proses ulang sebagai versi baru dari entri lama',
            'C' => 'Tanya teknisi',
        ];
    }

    public function defaultOption(): string
    {
        return 'A';
    }

    public function apply(ConflictCase $case, string $option, string $actor): void
    {
        if ($option === 'A' || $option === 'C') {
            return;
        }

        if ($option === 'B') {
            throw new InvalidArgumentException('Opsi B belum tersedia sampai T-036 selesai.');
        }

        throw new InvalidArgumentException('Opsi tidak dikenal untuk kasus K7.');
    }
}
