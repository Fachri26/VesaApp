<?php

namespace App\Services\Messaging\Exceptions;

class TelegramApiException extends MessagingException
{
    public function __construct(
        string $message = 'Panggilan Telegram API gagal.',
        public readonly int $telegramCode = 0,
    ) {
        parent::__construct($message, $telegramCode);
    }
}
