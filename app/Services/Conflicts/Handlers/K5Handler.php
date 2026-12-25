<?php

namespace App\Services\Conflicts\Handlers;

use App\Enums\ConflictKind;
use App\Exceptions\Clients\InvalidMergeException;
use App\Models\ConflictCase;
use App\Services\Clients\ClientMergeService;
use App\Services\Conflicts\ConflictHandler;
use InvalidArgumentException;

class K5Handler implements ConflictHandler
{
    public function __construct(
        private readonly ClientMergeService $merges,
    ) {}

    public function kind(): string
    {
        return ConflictKind::K5->value;
    }

    /**
     * @return array<string, string>
     */
    public function options(): array
    {
        return [
            'A' => 'Gabungkan klien duplikat ke klien utama',
            'B' => 'Tandai ragu tanpa menggabungkan',
            'C' => 'Tolak penggabungan',
        ];
    }

    public function defaultOption(): string
    {
        return 'A';
    }

    public function apply(ConflictCase $case, string $option, string $actor): void
    {
        if ($option !== 'A') {
            return;
        }

        $proposed = is_array($case->proposed) ? $case->proposed : [];
        $primaryId = (int) ($proposed['primary_id'] ?? 0);
        $duplicateId = (int) ($proposed['duplicate_id'] ?? 0);

        if ($primaryId < 1 || $duplicateId < 1) {
            throw new InvalidArgumentException('Data pasangan klien pada kasus K5 tidak lengkap.');
        }

        try {
            $this->merges->merge($primaryId, $duplicateId, $actor);
        } catch (InvalidMergeException $exception) {
            throw new InvalidArgumentException($exception->getMessage(), 0, $exception);
        }
    }
}
