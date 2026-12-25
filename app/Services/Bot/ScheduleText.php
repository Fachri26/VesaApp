<?php

namespace App\Services\Bot;

use App\Models\Schedule;
use App\Support\Wib;
use Carbon\CarbonImmutable;

final class ScheduleText
{
    public const HARI = [
        0 => 'Minggu',
        1 => 'Senin',
        2 => 'Selasa',
        3 => 'Rabu',
        4 => 'Kamis',
        5 => 'Jumat',
        6 => 'Sabtu',
    ];

    public const BULAN = [
        1 => 'Januari',
        2 => 'Februari',
        3 => 'Maret',
        4 => 'April',
        5 => 'Mei',
        6 => 'Juni',
        7 => 'Juli',
        8 => 'Agustus',
        9 => 'September',
        10 => 'Oktober',
        11 => 'November',
        12 => 'Desember',
    ];

    public static function dateLong(CarbonImmutable $date): string
    {
        $wib = $date->setTimezone(Wib::TIMEZONE);

        return self::HARI[$wib->dayOfWeek].', '.$wib->day.' '.self::BULAN[$wib->month].' '.$wib->year;
    }

    public static function dateShort(CarbonImmutable $date): string
    {
        $wib = $date->setTimezone(Wib::TIMEZONE);

        return $wib->day.' '.self::BULAN[$wib->month].' '.$wib->year;
    }

    public static function jobLabel(string $jobType): string
    {
        return match ($jobType) {
            'laptop_komputer' => 'Laptop/komputer',
            'cctv' => 'CCTV',
            'listrik_jaringan' => 'Listrik/jaringan',
            default => 'Lainnya',
        };
    }

    public static function timeLabel(Schedule $schedule): string
    {
        if ($schedule->starts_at === null) {
            return 'waktu belum pasti';
        }

        $start = Wib::fromUtc($schedule->starts_at);

        if ($schedule->time_exact) {
            return 'pukul '.$start->format('H.i').' WIB';
        }

        if ($schedule->window_end !== null) {
            $end = Wib::fromUtc($schedule->window_end);
            $label = match (true) {
                $start->hour >= 7 && $start->hour < 11 => 'pagi',
                $start->hour >= 11 && $start->hour < 15 => 'siang',
                $start->hour >= 15 && $start->hour < 18 => 'sore',
                $start->hour >= 18 && $start->hour < 21 => 'malam',
                default => 'jendela',
            };

            return $label.' '.$start->format('H.i').'–'.$end->format('H.i').' WIB';
        }

        return 'pukul '.$start->format('H.i').' WIB';
    }

    public static function row(Schedule $schedule): string
    {
        $parts = [
            self::timeLabel($schedule),
            (string) ($schedule->client?->name ?? 'Klien'),
        ];

        if (is_string($schedule->location) && trim($schedule->location) !== '') {
            $parts[] = trim($schedule->location);
        }

        $parts[] = self::jobLabel($schedule->job_type->value);
        $parts[] = $schedule->code;

        $line = '- '.implode(' · ', $parts);

        if (in_array($schedule->status->value, ['tentatif', 'menunggu_konfirmasi'], true)) {
            $line .= ' (belum pasti)';
        }

        return $line;
    }

    public static function summary(Schedule $schedule): string
    {
        $date = $schedule->starts_at !== null ? self::dateLong(Wib::fromUtc($schedule->starts_at)) : 'waktu belum sepakat';
        $client = (string) ($schedule->client?->name ?? 'Klien');
        $summary = "{$schedule->code} · {$date} · ".self::timeLabel($schedule)." · {$client}";

        if (is_string($schedule->location) && trim($schedule->location) !== '') {
            $summary .= ' · '.trim($schedule->location);
        }

        return $summary;
    }
}
