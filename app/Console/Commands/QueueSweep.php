<?php

namespace App\Console\Commands;

use App\Jobs\ProcessIncomingMessage;
use Carbon\CarbonImmutable;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

class QueueSweep extends Command
{
    protected $signature = 'queue:sweep';

    protected $description = 'Mengembalikan lease kedaluwarsa, menggagalkan baris habis percobaan, dan men-dispatch pesan yang sudah jatuh tempo.';

    public function handle(): int
    {
        $maxAttempts = max(1, (int) config('vesa.queue.max_attempts', 3));
        $now = CarbonImmutable::now('UTC')->startOfSecond();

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

        $failed += DB::table('pesan_masuk')
            ->where('status', 'menunggu')
            ->where('available_at', '<=', $now)
            ->where('attempts', '>=', $maxAttempts)
            ->update([
                'status' => 'gagal',
                'lease_until' => null,
                'last_error' => DB::raw("COALESCE(last_error, 'max_attempts')"),
            ]);

        $dueIds = DB::table('pesan_masuk as p')
            ->where('p.status', 'menunggu')
            ->where('p.available_at', '<=', $now)
            ->where('p.attempts', '<', $maxAttempts)
            ->where('p.update_type', '!=', 'callback_query')
            ->whereNotExists(function ($query): void {
                $query->select(DB::raw(1))
                    ->from('pending_confirmations as c')
                    ->whereColumn('c.pesan_masuk_id', 'p.id')
                    ->where('c.state', 'menunggu');
            })
            ->orderBy('p.available_at')
            ->orderBy('p.id')
            ->pluck('p.id');

        foreach ($dueIds as $id) {
            ProcessIncomingMessage::dispatch((int) $id);
        }

        $dispatched = $dueIds->count();

        $this->info("queue:sweep mengembalikan {$requeued} baris, menggagalkan {$failed} baris, dan men-dispatch {$dispatched} pesan.");

        return self::SUCCESS;
    }
}
