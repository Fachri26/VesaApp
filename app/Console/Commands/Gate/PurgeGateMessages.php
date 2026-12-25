<?php

namespace App\Console\Commands\Gate;

use Carbon\CarbonImmutable;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

class PurgeGateMessages extends Command
{
    protected $signature = 'gate:purge {--days= : Umur minimal raw_text sebelum dihapus (default dari config)}';

    protected $description = 'Menghapus raw_text pesan yang lebih tua dari batas retensi selama mode gate.';

    public function handle(): int
    {
        $daysOption = $this->option('days');
        $days = is_numeric($daysOption)
            ? max(0, (int) $daysOption)
            : (int) config('vesa.retention.raw_message_days', 7);

        $cutoff = CarbonImmutable::now('UTC')->subDays($days);

        $affected = DB::table('pesan_masuk')
            ->whereNotNull('raw_text')
            ->whereRaw('COALESCE(processed_at, received_at) < ?', [$cutoff])
            ->update(['raw_text' => null]);

        $this->info("gate:purge menghapus raw_text dari {$affected} baris.");

        return self::SUCCESS;
    }
}
