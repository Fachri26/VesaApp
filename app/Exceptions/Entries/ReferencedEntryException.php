<?php

namespace App\Exceptions\Entries;

use RuntimeException;

class ReferencedEntryException extends RuntimeException
{
    public function __construct(string $message = 'Entri dirujuk dokumen keuangan dan tidak dapat dihapus permanen.')
    {
        parent::__construct($message);
    }
}
