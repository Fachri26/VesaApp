<?php

namespace App\Services\Parser\Ai;

use App\Services\Parser\Text\MaskedConversation;
use Carbon\CarbonImmutable;

final readonly class AiParseRequest
{
    /**
     * @param  list<string>  $clientPlaceholders
     * @param  list<string>  $categories
     */
    public function __construct(
        public MaskedConversation $conversation,
        public CarbonImmutable $todayWib,
        public array $clientPlaceholders = [],
        public array $categories = [],
    ) {}

    public function todayWibString(): string
    {
        return $this->todayWib->setTimezone('Asia/Jakarta')->format('Y-m-d');
    }

    public function bubbleCount(): int
    {
        return count($this->conversation->bubbles);
    }
}
