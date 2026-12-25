<?php

namespace App\Services\Telegram\Pipeline;

use App\Models\IncomingMessage;
use App\Services\Telegram\Processing\PermanentProcessingException;
use App\Services\Telegram\Processing\TemporaryProcessingException;

interface MessagePipeline
{
    /**
     * Dipanggil di dalam transaksi DB yang sama dengan penandaan selesai.
     *
     * @throws TemporaryProcessingException
     * @throws PermanentProcessingException
     */
    public function process(IncomingMessage $message): void;
}
