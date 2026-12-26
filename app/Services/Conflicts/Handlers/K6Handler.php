<?php

namespace App\Services\Conflicts\Handlers;

use App\Enums\ConflictKind;
use App\Models\ConflictCase;
use App\Services\Conflicts\ConflictHandler;
use App\Services\Conflicts\ConflictOption;
use App\Services\Expenses\ExpenseDraft;
use App\Services\Expenses\ExpenseWriter;
use InvalidArgumentException;

class K6Handler implements ConflictHandler
{
    public function __construct(
        private readonly ExpenseWriter $expenses,
    ) {}

    public function kind(): string
    {
        return ConflictKind::K6->value;
    }

    /**
     * @return array<string, string>
     */
    public function options(): array
    {
        return [
            ConflictOption::K6_SIMPAN => 'Simpan lagi',
            ConflictOption::K6_ABAIKAN => 'Abaikan',
            ConflictOption::K6_TOLAK => 'Tolak otomatis',
        ];
    }

    public function defaultOption(): string
    {
        return ConflictOption::K6_SIMPAN;
    }

    public function apply(ConflictCase $case, string $option, string $actor): void
    {
        if (! in_array($option, [
            ConflictOption::K6_SIMPAN,
            ConflictOption::K6_ABAIKAN,
            ConflictOption::K6_TOLAK,
        ], true)) {
            throw new InvalidArgumentException('Opsi tidak dikenal untuk kasus K6.');
        }

        $proposed = is_array($case->proposed) ? $case->proposed : [];

        if ($option !== ConflictOption::K6_SIMPAN) {
            $proposed['result_action'] = $option === ConflictOption::K6_TOLAK ? 'tolak' : 'abaikan';
            $case->proposed = $proposed;

            return;
        }

        if (is_numeric($proposed['saved_new_entry_id'] ?? null) && (int) $proposed['saved_new_entry_id'] > 0) {
            $proposed['result_action'] = 'simpan';
            $case->proposed = $proposed;

            return;
        }

        $draft = is_array($proposed['new'] ?? null) ? $proposed['new'] : [];

        if ($draft === []) {
            throw new InvalidArgumentException('Data pengeluaran pada kasus K6 tidak lengkap.');
        }

        $status = ($draft['payment_status'] ?? null) === 'belum' ? 'belum_dibayar' : 'sudah_dibayar';
        $source = preg_match('/^\d+$/', $actor) === 1 ? 'bot' : 'admin';
        $parseResultId = $case->parse_result_id !== null ? (int) $case->parse_result_id : null;

        $created = $this->expenses->createFromBot(
            ExpenseDraft::fromArray($draft),
            $status,
            $source,
            $parseResultId,
            $actor,
        );

        $proposed['result_action'] = 'simpan';
        $proposed['saved_new_entry_id'] = (int) $created->getKey();
        $proposed['result_entry_id'] = (int) $created->getKey();
        $proposed['result_code'] = (string) $created->getAttribute('code');
        $case->proposed = $proposed;
    }
}
