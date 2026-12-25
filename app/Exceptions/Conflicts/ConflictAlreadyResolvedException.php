<?php

namespace App\Exceptions\Conflicts;

use RuntimeException;

class ConflictAlreadyResolvedException extends RuntimeException
{
    public function __construct(string $message = 'Kasus bentrok sudah diselesaikan.')
    {
        parent::__construct($message);
    }
}
