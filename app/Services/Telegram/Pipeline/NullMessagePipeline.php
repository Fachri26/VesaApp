<?php

namespace App\Services\Telegram\Pipeline;

use App\Models\IncomingMessage;

/**
 * Pipeline sementara sampai tahap parser AI dan penyimpanan entri dipasang.
 */
final class NullMessagePipeline implements MessagePipeline
{
    public function process(IncomingMessage $message): void
    {
        // Sengaja tidak menulis entri; T-014/T-015/T-020 mengganti binding ini.
    }
}
