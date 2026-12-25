<?php

namespace App\Services\Conflicts;

use App\Models\ConflictCase;

interface ConflictHandler
{
    public function kind(): string;

    /**
     * Opsi yang sah untuk jenis kasus ini, dipetakan dari kode opsi ke label tampilan.
     *
     * @return array<string, string>
     */
    public function options(): array;

    public function defaultOption(): string;

    public function apply(ConflictCase $case, string $option, string $actor): void;
}
