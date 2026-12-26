<?php

namespace App\Services\Schedules;

use App\Models\Schedule;
use Illuminate\Support\Collection;
use RuntimeException;

final class ScheduleConflictException extends RuntimeException
{
    /**
     * @param  Collection<int, Schedule>  $conflicts
     */
    public function __construct(
        public readonly Collection $conflicts,
        public readonly string $mode,
    ) {
        $codes = $conflicts
            ->map(static fn (Schedule $schedule): string => $schedule->code)
            ->implode(', ');

        parent::__construct(
            $mode === 'B'
                ? "Jadwal bentrok dengan {$codes}. Pilih jadwal yang dipertahankan atau ubah waktu jadwal baru."
                : "Jadwal bentrok dengan {$codes}. Konfirmasi untuk tetap menyimpan.",
        );
    }
}
