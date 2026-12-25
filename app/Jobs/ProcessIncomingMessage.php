<?php

namespace App\Jobs;

use App\Services\Telegram\MessageProcessor;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;

class ProcessIncomingMessage implements ShouldQueue
{
    use Dispatchable;
    use InteractsWithQueue;
    use Queueable;
    use SerializesModels;

    public int $tries = 1;

    public function __construct(
        public readonly int $messageId,
        public readonly bool $allowLong = false,
    ) {}

    public function handle(MessageProcessor $processor): void
    {
        $delay = max(1, (int) config('vesa.timeouts.ack_delay_seconds', 3));
        SendAckIfSlow::dispatch($this->messageId)->delay(now()->addSeconds($delay));

        $processor->process($this->messageId, $this->allowLong);
    }
}
