<?php

namespace App\Services\Parser\Time;

use App\Services\Parser\Header\ParsedConversation;
use Carbon\CarbonImmutable;

final readonly class ConversationContext
{
    /**
     * @param  array<int, string>  $bubbleDatesWib  indeks bubble => tanggal Y-m-d WIB
     */
    public function __construct(
        public array $bubbleDatesWib,
        public CarbonImmutable $receivedAtWib,
        public CarbonImmutable $todayWib,
    ) {}

    public static function fromConversation(ParsedConversation $conversation, CarbonImmutable $receivedAt): self
    {
        $receivedAtWib = $receivedAt->setTimezone('Asia/Jakarta');
        $bubbleDates = [];

        foreach ($conversation->bubbles as $bubble) {
            $bubbleDates[$bubble->index] = $bubble->sentAt->setTimezone('Asia/Jakarta')->format('Y-m-d');
        }

        return new self(
            $bubbleDates,
            $receivedAtWib,
            $receivedAtWib->startOfDay(),
        );
    }
}
