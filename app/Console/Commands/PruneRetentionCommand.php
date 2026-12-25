<?php

namespace App\Console\Commands;

use App\Services\Privacy\RetentionPruner;
use Illuminate\Console\Command;

class PruneRetentionCommand extends Command
{
    protected $signature = 'retention:prune';

    protected $description = 'Mengosongkan atau menghapus data pribadi sesuai masa retensi.';

    public function handle(RetentionPruner $pruner): int
    {
        $counts = $pruner->prune();

        $this->info('retention:prune selesai: '.json_encode($counts, JSON_THROW_ON_ERROR));

        return self::SUCCESS;
    }
}
