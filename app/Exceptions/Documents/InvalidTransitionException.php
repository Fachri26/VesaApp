<?php

namespace App\Exceptions\Documents;

use RuntimeException;

class InvalidTransitionException extends RuntimeException
{
    public function __construct(string $message = 'Transisi status tidak sah.')
    {
        parent::__construct($message);
    }
}
