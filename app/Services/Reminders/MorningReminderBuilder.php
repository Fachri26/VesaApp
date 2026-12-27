<?php

namespace App\Services\Reminders;

use App\Enums\ScheduleStatus;
use App\Models\Schedule;
use App\Services\Bot\ScheduleText;
use App\Support\Wib;
use Carbon\CarbonImmutable;

final class MorningReminderBuilder
{
    public const EMPTY_MESSAGE = 'Tidak ada jadwal hari ini.';

    /**
     * @return string|null Null bila tidak ada jadwal yang perlu ditampilkan.
     */
    public function build(CarbonImmutable $day): ?string
    {
        $wibDay = $day->setTimezone(Wib::TIMEZONE)->startOfDay();
        $start = $wibDay->utc();
        $end = $start->addDay();

        $schedules = Schedule::query()
            ->with('client')
            ->whereNull('deleted_at')
            ->whereIn('status', [
                ScheduleStatus::Terjadwal->value,
                ScheduleStatus::Tentatif->value,
                ScheduleStatus::Selesai->value,
            ])
            ->whereNotNull('starts_at')
            ->where('starts_at', '>=', $start->format('Y-m-d H:i:sP'))
            ->where('starts_at', '<', $end->format('Y-m-d H:i:sP'))
            ->orderBy('starts_at')
            ->orderBy('id')
            ->get();

        if ($schedules->isEmpty()) {
            return null;
        }

        $lines = ['Jadwal hari ini '.ScheduleText::dateLong($wibDay).' (WIB):'];

        foreach ($schedules as $schedule) {
            $line = ScheduleText::row($schedule);

            if ($schedule->status === ScheduleStatus::Selesai) {
                $line .= ' (selesai)';
            }

            $lines[] = $line;
        }

        return implode("\n", $lines);
    }
}
