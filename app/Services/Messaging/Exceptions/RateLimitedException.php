<?php

namespace App\Services\Messaging\Exceptions;

class RateLimitedException extends MessagingException
{
    public function __construct(
        public readonly int $retryAfter,
        string $message = 'Permintaan dibatasi Telegram.',
    ) {
        parent::__construct($message, 429);
    }
}
