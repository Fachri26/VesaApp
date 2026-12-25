<?php

namespace App\Services\Parser\Decision;

use App\Services\Parser\Ai\AiParseResult;

final readonly class ParsedEntry
{
    /**
     * @param  list<array<string, mixed>>  $entries
     * @param  array<string, string>  $placeholderNames  placeholder => nama asli
     * @param  list<string>  $conversationAmbiguities
     */
    public function __construct(
        public array $entries,
        public array $placeholderNames = [],
        public array $conversationAmbiguities = [],
        public ?string $phone = null,
        public bool $exceedsMaxEntries = false,
    ) {}

    /**
     * @param  array<string, mixed>  $entry
     * @param  array<string, string>  $placeholderNames
     * @param  list<string>  $conversationAmbiguities
     */
    public static function single(
        array $entry,
        array $placeholderNames = [],
        array $conversationAmbiguities = [],
        ?string $phone = null,
    ): self {
        return new self([$entry], $placeholderNames, $conversationAmbiguities, $phone);
    }

    /**
     * @param  array<string, string>  $placeholderNames
     * @param  list<string>  $conversationAmbiguities
     */
    public static function fromAiParseResult(
        AiParseResult $result,
        array $placeholderNames = [],
        array $conversationAmbiguities = [],
        ?string $phone = null,
    ): self {
        return new self(
            $result->entries,
            $placeholderNames,
            $conversationAmbiguities,
            $phone,
            $result->exceedsMaxEntries,
        );
    }
}
