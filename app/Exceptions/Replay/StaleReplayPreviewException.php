<?php

namespace App\Exceptions\Replay;

use RuntimeException;
use Throwable;

class StaleReplayPreviewException extends RuntimeException
{
    public function __construct(
        string $message = 'pratinjau proses ulang sudah tidak berlaku; ulangi pratinjau',
        ?Throwable $previous = null,
    ) {
        parent::__construct($message, 0, $previous);
    }
}
