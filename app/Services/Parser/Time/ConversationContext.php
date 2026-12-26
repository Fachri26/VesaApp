<?php

namespace App\Services\Parser\Time;

use App\Services\Parser\Decision\SimilarityDetector;
use App\Services\Parser\Header\ParsedConversation;
use Carbon\CarbonImmutable;

final readonly class ConversationContext
{
    /**
     * @param  array<int, string>  $bubbleDatesWib  indeks bubble => tanggal Y-m-d WIB
     * @param  array<int, string>  $bubbleRoles  indeks bubble => peran pembicara
     */
    public function __construct(
        public array $bubbleDatesWib,
        public CarbonImmutable $receivedAtWib,
        public CarbonImmutable $todayWib,
        public bool $hasHeader = true,
        public array $bubbleRoles = [],
        public ?SimilarityDetector $similarityDetector = null,
        public ?string $messageContentHash = null,
    ) {}

    public static function fromConversation(
        ParsedConversation $conversation,
        CarbonImmutable $receivedAt,
        ?SimilarityDetector $similarityDetector = null,
        ?string $messageContentHash = null,
    ): self {
        $receivedAtWib = $receivedAt->setTimezone('Asia/Jakarta');
        $bubbleDates = [];
        $bubbleRoles = [];

        foreach ($conversation->bubbles as $bubble) {
            $bubbleDates[$bubble->index] = $bubble->sentAt->setTimezone('Asia/Jakarta')->format('Y-m-d');
            $bubbleRoles[$bubble->index] = $bubble->speakerRole;
        }

        return new self(
            $bubbleDates,
            $receivedAtWib,
            $receivedAtWib->startOfDay(),
            $conversation->hasHeader,
            $bubbleRoles,
            $similarityDetector,
            $messageContentHash,
        );
    }
}
