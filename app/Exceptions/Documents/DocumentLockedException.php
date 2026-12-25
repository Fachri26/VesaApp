<?php

namespace App\Exceptions\Documents;

use RuntimeException;

class DocumentLockedException extends RuntimeException
{
    public function __construct(string $message = 'Dokumen terkunci.')
    {
        parent::__construct($message);
    }
}
