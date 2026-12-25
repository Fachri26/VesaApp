<?php

namespace App\Services\Parser\Header;

use RuntimeException;

class HeaderParseException extends RuntimeException
{
    public function __construct(
        public readonly int $lineIndex,
        string $reason = 'tanggal atau jam tidak valid',
    ) {
        parent::__construct('Baris ke-'.($lineIndex + 1).': '.$reason);
    }
}
