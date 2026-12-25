<?php

namespace App\Services\Messaging\Exceptions;

class BotBlockedException extends MessagingException
{
    public function __construct(string $message = 'Bot diblokir atau pengguna belum memulai bot.')
    {
        parent::__construct($message, 403);
    }
}
