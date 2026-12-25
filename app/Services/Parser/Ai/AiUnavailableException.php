<?php

namespace App\Services\Parser\Ai;

use RuntimeException;
use Throwable;

class AiUnavailableException extends RuntimeException
{
    public function __construct(
        string $message = 'Penyedia AI sedang tidak tersedia.',
        ?Throwable $previous = null,
    ) {
        parent::__construct($message, 0, $previous);
    }
}
