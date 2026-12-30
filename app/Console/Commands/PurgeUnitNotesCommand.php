<?php

namespace App\Console\Commands;

use App\Services\Units\UnitNoteService;
use Illuminate\Console\Command;

class PurgeUnitNotesCommand extends Command
{
    protected $signature = 'units:purge-notes';

    protected $description = 'Menghapus catatan unit yang sudah diambil lebih dari 7 hari lalu.';

    public function handle(UnitNoteService $notes): int
    {
        $results = $notes->purge(now('UTC'));
        $total = array_sum(array_column($results, 'purged_count'));

        $this->info("units:purge-notes selesai: {$total} catatan dari ".count($results).' unit dihapus.');

        return self::SUCCESS;
    }
}
