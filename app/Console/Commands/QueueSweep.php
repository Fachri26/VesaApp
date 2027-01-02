<?php

namespace App\Console\Commands;

use App\Jobs\ProcessCallbackQuery;
use App\Jobs\ProcessIncomingMessage;
use App\Jobs\SendOutboundMessage;
use Carbon\CarbonImmutable;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

class QueueSweep extends Command
{
    protected $signature = 'queue:sweep';

    protected $description = 'Mengembalikan lease kedaluwarsa, menggagalkan baris habis percobaan, dan men-dispatch pesan serta outbound yang sudah jatuh tempo.';

    public function handle(): int
    {
        $maxAttempts = max(1, (int) config('vesa.queue.max_attempts', 3));
        $outboxMaxAttempts = max(1, (int) config('vesa.queue.outbox_max_attempts', 3));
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

        $due = DB::table('pesan_masuk as p')
            ->select(['p.id', 'p.update_type'])
            ->where('p.status', 'menunggu')
            ->where('p.available_at', '<=', $now)
            ->where('p.attempts', '<', $maxAttempts)
            ->whereNotExists(function ($query): void {
                $query->select(DB::raw(1))
                    ->from('pending_confirmations as c')
                    ->whereColumn('c.pesan_masuk_id', 'p.id')
                    ->where('c.state', 'menunggu');
            })
            ->orderBy('p.available_at')
            ->orderBy('p.id')
            ->get();

        foreach ($due as $row) {
            if ($row->update_type === 'callback_query') {
                ProcessCallbackQuery::dispatch((int) $row->id);
            } else {
                ProcessIncomingMessage::dispatch((int) $row->id);
            }
        }

        $outboxFailed = DB::table('outbound_messages')
            ->where('status', 'menunggu')
            ->where('available_at', '<=', $now)
            ->where('attempts', '>=', $outboxMaxAttempts)
            ->update([
                'status' => 'gagal',
                'last_error' => DB::raw("COALESCE(last_error, 'max_attempts')"),
                'updated_at' => $now,
            ]);

        $outboxDueIds = DB::table('outbound_messages')
            ->where('status', 'menunggu')
            ->where('available_at', '<=', $now)
            ->where('attempts', '<', $outboxMaxAttempts)
            ->orderBy('available_at')
            ->orderBy('id')
            ->pluck('id');

        foreach ($outboxDueIds as $id) {
            SendOutboundMessage::dispatch((int) $id);
        }

        $dispatched = $due->count();
        $outboxDispatched = $outboxDueIds->count();

        $this->info("queue:sweep mengembalikan {$requeued} baris, menggagalkan {$failed} baris, men-dispatch {$dispatched} pesan, menggagalkan {$outboxFailed} outbound, dan men-dispatch {$outboxDispatched} outbound.");

        return self::SUCCESS;
    }
}
