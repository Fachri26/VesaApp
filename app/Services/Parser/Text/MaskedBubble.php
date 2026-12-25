<?php

namespace App\Services\Parser\Text;

final readonly class MaskedBubble
{
    /**
     * @param  list<string>  $ambiguities
     */
    public function __construct(
        public int $index,
        public string $speakerRole,
        public string $speakerToken,
        public string $text,
        public string $auditText,
        public array $ambiguities = [],
    ) {}
}
