<?php

namespace App\Services\Conflicts\Handlers;

use App\Enums\ConflictKind;
use App\Enums\EntryType;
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

        if ($option !== 'B') {
            throw new InvalidArgumentException('Opsi tidak dikenal untuk kasus K7.');
        }

        $proposed = is_array($case->proposed) ? $case->proposed : [];

        if (($proposed['replay_handled'] ?? false) === true) {
            $case->proposed = $proposed;

            return;
        }

        $entryType = $case->entry_type;
        $entryId = (int) ($case->entry_id ?? 0);
        $proposed['replay_handled'] = true;
        $proposed['result_action'] = in_array($entryType, [EntryType::Schedule, EntryType::Expense], true) && $entryId > 0
            ? 'perlu_pratinjau'
            : 'tidak_ada_entri';
        $case->proposed = $proposed;
    }
}
