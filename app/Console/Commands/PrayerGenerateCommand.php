<?php

namespace App\Console\Commands;

use App\Services\Prayer\PrayerTimeGenerator;
use Carbon\CarbonImmutable;
use Illuminate\Console\Command;

class PrayerGenerateCommand extends Command
{
    protected $signature = 'prayer:generate {year? : Tahun Masehi yang akan diisi}';

    protected $description = 'Mengisi tabel waktu salat Jakarta untuk satu tahun secara offline.';

    public function handle(PrayerTimeGenerator $generator): int
    {
        $argument = $this->argument('year');

        if ($argument !== null) {
            if (preg_match('/^\d{4}$/', (string) $argument) !== 1) {
                $this->error('Tahun harus berupa empat digit.');

                return self::FAILURE;
            }

            $years = [(int) $argument];
        } else {
            $current = (int) CarbonImmutable::now('Asia/Jakarta')->format('Y');
            $years = [$current, $current + 1];
        }

        foreach ($years as $year) {
            $count = $generator->generate($year);
            $this->info("prayer:generate {$year} selesai: {$count} baris.");
        }

        return self::SUCCESS;
    }
}
