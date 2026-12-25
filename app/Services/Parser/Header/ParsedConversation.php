<?php

namespace App\Services\Parser\Header;

final readonly class ParsedConversation
{
    public const AMBIGUITY_DATE_ORDER = 'date_order';

    public const DATE_ORDER_DMY = 'dmy';

    public const DATE_ORDER_MDY = 'mdy';

    /**
     * @param  list<MessageBubble>  $bubbles
     * @param  list<string>  $ambiguities
     */
    public function __construct(
        public bool $hasHeader,
        public array $bubbles,
        public ?string $dateOrder,
        public array $ambiguities = [],
    ) {}
}
