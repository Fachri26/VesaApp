<?php

namespace App\Jobs;

use App\Services\Telegram\Guards\AckResponder;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;

class SendAckIfSlow implements ShouldQueue
{
    use Dispatchable;
    use InteractsWithQueue;
    use Queueable;
    use SerializesModels;

    public int $tries = 1;

    public function __construct(
        public readonly int $messageId,
    ) {}

    public function handle(AckResponder $responder): void
    {
        $responder->handle($this->messageId);
    }
}
