<?php

namespace App\Jobs;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;

/**
 * Kerangka job pemrosesan satu baris pesan_masuk.
 *
 * Orkestrasi lease, parsing, penyimpanan, dan outbox diimplementasikan di T-013.
 */
class ProcessIncomingMessage implements ShouldQueue
{
    use Dispatchable;
    use InteractsWithQueue;
    use Queueable;
    use SerializesModels;

    public function __construct(
        public readonly int $messageId,
    ) {}

    public function handle(): void
    {
        //
    }
}
