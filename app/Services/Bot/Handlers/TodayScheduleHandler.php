<?php

namespace App\Services\Bot\Handlers;

use App\Models\IncomingMessage;
use App\Models\Schedule;
use App\Services\Bot\ScheduleText;
use App\Support\Wib;
use Carbon\CarbonImmutable;

class TodayScheduleHandler
{
    /**
     * @return array{text: string, buttons?: list<list<array{text: string, callback_data: string}>>}
     */
    public function handle(IncomingMessage $message): array
    {
        $day = Wib::today();

        return $this->render($day, 'hari ini');
    }

    /**
     * @return array{text: string, buttons?: list<list<array{text: string, callback_data: string}>>}
     */
    protected function render(CarbonImmutable $day, string $label): array
    {
        $start = $day->startOfDay()->utc();
        $end = $start->addDay();

        $schedules = Schedule::query()
            ->with('client')
            ->whereNull('deleted_at')
            ->where('status', '!=', 'dibatalkan')
            ->whereNotNull('starts_at')
            ->where('starts_at', '>=', $start->format('Y-m-d H:i:sP'))
            ->where('starts_at', '<', $end->format('Y-m-d H:i:sP'))
            ->orderBy('starts_at')
            ->get();

        $lines = ['Jadwal '.$label.' '.ScheduleText::dateLong($day).' (WIB):'];

        if ($schedules->isEmpty()) {
            $lines[] = 'Tidak ada jadwal untuk '.$label.'.';
        } else {
            foreach ($schedules as $schedule) {
                $lines[] = ScheduleText::row($schedule);
            }
        }

        $notAgreed = Schedule::query()
            ->with('client')
            ->whereNull('deleted_at')
            ->where('status', 'belum_sepakat')
            ->orderByDesc('id')
            ->get();

        if ($notAgreed->isNotEmpty()) {
            $lines[] = '';
            $lines[] = 'Belum sepakat:';

            foreach ($notAgreed as $schedule) {
                $lines[] = ScheduleText::row($schedule);
            }
        }

        return ['text' => implode("\n", $lines)];
    }
}
