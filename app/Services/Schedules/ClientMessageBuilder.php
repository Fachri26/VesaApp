<?php

namespace App\Services\Schedules;

use App\Models\Schedule;
use App\Services\Bot\ScheduleText;
use App\Support\Wib;

final class ClientMessageBuilder
{
    public function mapsQuery(Schedule $schedule): ?string
    {
        $location = trim((string) ($schedule->location ?? ''));

        if ($location === '') {
            $location = trim((string) ($schedule->client?->address ?? ''));
        }

        return $location !== '' ? $location : null;
    }

    public function mapsUrl(Schedule $schedule): ?string
    {
        $query = $this->mapsQuery($schedule);

        if ($query === null) {
            return null;
        }

        return 'https://www.google.com/maps/search/?api=1&query='.rawurlencode($query);
    }

    public function whatsappMessage(Schedule $schedule): string
    {
        $clientName = (string) ($schedule->client?->name ?? 'Klien');
        $lines = ["Halo {$clientName}, berikut jadwal kunjungan kami:"];

        if ($schedule->starts_at !== null) {
            $date = Wib::fromUtc($schedule->starts_at);
            $lines[] = 'Tanggal: '.ScheduleText::dateLong($date);
        } else {
            $lines[] = 'Tanggal: belum sepakat';
        }

        $lines[] = 'Waktu: '.$this->timeLabel($schedule);
        $lines[] = 'Pekerjaan: '.ScheduleText::jobLabel($schedule->job_type->value);

        $address = $this->mapsQuery($schedule);

        if ($address !== null) {
            $lines[] = 'Alamat: '.$address;
        }

        $lines[] = 'Kode jadwal: '.$schedule->code;

        return implode("\n", $lines);
    }

    public function timeLabel(Schedule $schedule): string
    {
        if ($schedule->starts_at === null) {
            return 'belum pasti';
        }

        $start = Wib::fromUtc($schedule->starts_at);

        if ($schedule->time_exact) {
            return $start->format('H.i').' WIB';
        }

        if ($schedule->window_end !== null) {
            $end = Wib::fromUtc($schedule->window_end);

            return $start->format('H.i').' - '.$end->format('H.i').' WIB';
        }

        return $start->format('H.i').' WIB';
    }
}
