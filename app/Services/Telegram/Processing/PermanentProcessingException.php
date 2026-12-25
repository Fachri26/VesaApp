<?php

namespace App\Services\Telegram\Processing;

use RuntimeException;
use Throwable;

class PermanentProcessingException extends RuntimeException
{
    public function __construct(
        public readonly string $reasonCode,
        ?Throwable $previous = null,
    ) {
        parent::__construct($reasonCode, 0, $previous);
    }
}
