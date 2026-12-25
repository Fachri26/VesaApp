<?php

namespace App\Services\Parser\Text;

final readonly class MaskedConversation
{
    /**
     * @param  list<MaskedBubble>  $bubbles
     * @param  array<string, string>  $placeholders
     * @param  list<string>  $ambiguities
     */
    public function __construct(
        public bool $hasHeader,
        public array $bubbles,
        public string $aiText,
        public string $auditText,
        public array $placeholders,
        public array $ambiguities,
    ) {}

    /**
     * @return list<array{index: int, role: string, text: string}>
     */
    public function aiBubbles(): array
    {
        return array_map(
            static fn (MaskedBubble $bubble): array => [
                'index' => $bubble->index,
                'role' => $bubble->speakerRole,
                'text' => $bubble->text,
            ],
            $this->bubbles,
        );
    }
}
