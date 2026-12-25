<?php

namespace App\Services\Clients;

final readonly class MatchContext
{
    /**
     * @param  array<string, string>  $placeholderNames  token placeholder => nama asli
     */
    public function __construct(
        public array $placeholderNames = [],
        public ?string $phone = null,
    ) {}
}
