<?php

namespace App\Console\Commands;

use Carbon\CarbonImmutable;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

class QueueSweep extends Command
{
    protected $signature = 'queue:sweep';

    protected $description = 'Mengembalikan lease pesan_masuk yang kedaluwarsa ke antrean atau menandainya gagal.';

    public function handle(): int
    {
        $maxAttempts = max(1, (int) config('vesa.queue.max_attempts', 3));
        $now = CarbonImmutable::now('UTC');

        $requeued = DB::table('pesan_masuk')
            ->where('status', 'diproses')
            ->where('lease_until', '<', $now)
            ->where('attempts', '<', $maxAttempts)
            ->update([
                'status' => 'menunggu',
                'lease_until' => null,
                'available_at' => $now,
            ]);

        $failed = DB::table('pesan_masuk')
            ->where('status', 'diproses')
            ->where('lease_until', '<', $now)
            ->where('attempts', '>=', $maxAttempts)
            ->update([
                'status' => 'gagal',
                'lease_until' => null,
                'last_error' => DB::raw("COALESCE(last_error, 'lease_expired')"),
            ]);

        $this->info("queue:sweep mengembalikan {$requeued} baris dan menggagalkan {$failed} baris.");

        return self::SUCCESS;
    }
}
