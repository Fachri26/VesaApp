<?php

namespace App\Services\Parser\Ai;

use RuntimeException;

class AiInvalidOutputException extends RuntimeException
{
    /**
     * @param  list<string>  $errors
     */
    public function __construct(
        public readonly array $errors = [],
        string $message = 'Keluaran AI tidak valid.',
    ) {
        parent::__construct($message);
    }
}
