<?php

namespace App\Exceptions\Replay;

use RuntimeException;
use Throwable;

class ReplayUnavailableException extends RuntimeException
{
    public function __construct(
        string $message = 'pesan asli sudah dihapus; ubah manual',
        ?Throwable $previous = null,
    ) {
        parent::__construct($message, 0, $previous);
    }
}
