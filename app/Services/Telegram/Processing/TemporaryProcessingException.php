<?php

namespace App\Services\Telegram\Processing;

use RuntimeException;
use Throwable;

class TemporaryProcessingException extends RuntimeException
{
    public function __construct(
        public readonly string $reasonCode,
        ?Throwable $previous = null,
    ) {
        parent::__construct($reasonCode, 0, $previous);
    }
}
