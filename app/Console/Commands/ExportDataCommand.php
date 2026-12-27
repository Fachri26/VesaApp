<?php

namespace App\Console\Commands;

use App\Services\Export\DataExportService;
use App\Services\Export\ExportException;
use Illuminate\Console\Command;

class ExportDataCommand extends Command
{
    protected $signature = 'data:export {--actor=system : Aktor yang dicatat di audit}';

    protected $description = 'Membuat arsip ekspor seluruh data terenkripsi di disk privat.';

    public function handle(DataExportService $exports): int
    {
        $actor = (string) ($this->option('actor') ?: 'system');
        $trigger = $actor === 'system' ? 'terjadwal' : 'manual';

        try {
            $result = $exports->run($actor, $trigger);
        } catch (ExportException $exception) {
            $this->error('Ekspor data gagal: '.$exception->getMessage());

            return self::FAILURE;
        }

        $this->info(sprintf(
            'Ekspor data selesai: %s (%s byte, sha256 %s)',
            $result->id,
            number_format($result->size, 0, '.', ''),
            $result->sha256,
        ));

        return self::SUCCESS;
    }
}
