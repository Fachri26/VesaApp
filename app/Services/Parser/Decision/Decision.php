<?php

namespace App\Services\Parser\Decision;

final readonly class Decision
{
    public const OUTCOME_SIMPAN_LANGSUNG = 'simpan_langsung';

    public const OUTCOME_TANYA = 'tanya';

    public const OUTCOME_BELUM_SEPAKAT = 'belum_sepakat';

    public const OUTCOME_TIDAK_ADA = 'tidak_ada';

    /**
     * @param  array<string, mixed>|null  $entryDraft
     * @param  list<Question>  $questions
     * @param  list<string>  $reasons
     */
    public function __construct(
        public string $outcome,
        public ?array $entryDraft,
        public array $questions,
        public array $reasons,
        public ?string $message = null,
        public ?string $kind = null,
        public ?ConflictDetection $conflict = null,
    ) {}

    public function isDirectSave(): bool
    {
        return $this->outcome === self::OUTCOME_SIMPAN_LANGSUNG;
    }

    public function needsQuestion(): bool
    {
        return $this->outcome === self::OUTCOME_TANYA;
    }
}
