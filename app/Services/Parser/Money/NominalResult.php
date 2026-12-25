<?php

namespace App\Services\Parser\Money;

final readonly class NominalResult
{
    /**
     * @param  list<string>  $reasons
     */
    public function __construct(
        public ?int $amount,
        public bool $ambiguous,
        public bool $needsConfirmation,
        public array $reasons,
    ) {}

    public function withReason(string $reason): self
    {
        return $this->withReasons([$reason]);
    }

    /**
     * @param  list<string>  $reasons
     */
    public function withReasons(array $reasons): self
    {
        $merged = array_values(array_unique(array_merge($this->reasons, $reasons)));

        return new self(
            $this->amount,
            $this->ambiguous,
            $this->needsConfirmation || $merged !== [],
            $merged,
        );
    }
}
