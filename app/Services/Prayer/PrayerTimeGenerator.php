<?php

namespace App\Services\Prayer;

use App\Enums\PrayerName;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

final class PrayerTimeGenerator
{
    public const LATITUDE = -6.2088;

    public const LONGITUDE = 106.8456;

    public const TIMEZONE_HOURS = 7.0;

    public const FAJR_ANGLE = 20.0;

    public const ISHA_ANGLE = 18.0;

    public const ASR_FACTOR = 1.0;

    public const IHTIYATI_MINUTES = 2;

    public const SUN_ALTITUDE = -0.833;

    /**
     * @return array<string, CarbonImmutable> nama salat => waktu UTC
     */
    public function calculate(string $date): array
    {
        if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $date) !== 1) {
            throw new InvalidArgumentException('Format tanggal harus YYYY-MM-DD.');
        }

        [$year, $month, $day] = array_map('intval', explode('-', $date));

        if (! checkdate($month, $day, $year)) {
            throw new InvalidArgumentException('Tanggal tidak valid.');
        }

        $julian = $this->julianDate($year, $month, $day) - self::LONGITUDE / (15 * 24);
        [$declination, $equation] = $this->sunPosition($julian);

        $dhuhr = 12 + self::TIMEZONE_HOURS - self::LONGITUDE / 15 - $equation;

        $fajrHour = $dhuhr - $this->hourAngle(-self::FAJR_ANGLE, $declination) / 15;
        $sunsetHour = $dhuhr + $this->hourAngle(self::SUN_ALTITUDE, $declination) / 15;
        $asrAltitude = rad2deg(atan(1 / (self::ASR_FACTOR + tan(deg2rad(abs(self::LATITUDE - $declination))))));
        $asrHour = $dhuhr + $this->hourAngle($asrAltitude, $declination) / 15;
        $ishaHour = $dhuhr + $this->hourAngle(-self::ISHA_ANGLE, $declination) / 15;

        $times = [
            PrayerName::Subuh->value => $fajrHour,
            PrayerName::Zuhur->value => $dhuhr,
            PrayerName::Ashar->value => $asrHour,
            PrayerName::Magrib->value => $sunsetHour,
            PrayerName::Isya->value => $ishaHour,
        ];

        $result = [];

        foreach ($times as $name => $hour) {
            $result[$name] = $this->toUtc($date, $hour + self::IHTIYATI_MINUTES / 60);
        }

        return $result;
    }

    /**
     * @return array<string, string> nama salat => jam WIB (H:i)
     */
    public function localTimes(string $date): array
    {
        return array_map(
            static fn (CarbonImmutable $utc): string => $utc->setTimezone('Asia/Jakarta')->format('H:i'),
            $this->calculate($date),
        );
    }

    public function generate(int $year): int
    {
        if ($year < 1900 || $year > 2200) {
            throw new InvalidArgumentException('Tahun di luar jangkauan yang didukung.');
        }

        $start = CarbonImmutable::create($year, 1, 1, 0, 0, 0, 'UTC');
        $end = CarbonImmutable::create($year, 12, 31, 0, 0, 0, 'UTC');
        $rows = [];

        for ($date = $start; $date->lessThanOrEqualTo($end); $date = $date->addDay()) {
            $dateString = $date->format('Y-m-d');

            foreach ($this->calculate($dateString) as $name => $at) {
                $rows[] = [
                    'date' => $dateString,
                    'name' => $name,
                    'at' => $at->format('Y-m-d H:i:sP'),
                ];
            }
        }

        $count = count($rows);

        foreach (array_chunk($rows, 500) as $chunk) {
            DB::table('prayer_times')->upsert($chunk, ['date', 'name'], ['at']);
        }

        return $count;
    }

    private function toUtc(string $date, float $localHour): CarbonImmutable
    {
        $totalMinutes = (int) ceil($localHour * 60 - 1e-9);
        $hours = intdiv($totalMinutes, 60);
        $minutes = $totalMinutes % 60;

        return CarbonImmutable::createFromFormat(
            'Y-m-d H:i',
            sprintf('%s %02d:%02d', $date, $hours, $minutes),
            'Asia/Jakarta',
        )->setTimezone('UTC');
    }

    private function hourAngle(float $altitude, float $declination): float
    {
        $lat = deg2rad(self::LATITUDE);
        $dec = deg2rad($declination);
        $alt = deg2rad($altitude);
        $cosH = (sin($alt) - sin($lat) * sin($dec)) / (cos($lat) * cos($dec));
        $cosH = max(-1.0, min(1.0, $cosH));

        return rad2deg(acos($cosH));
    }

    /**
     * @return array{0: float, 1: float} [declination derajat, equation of time jam]
     */
    private function sunPosition(float $julian): array
    {
        $d = $julian - 2451545.0;
        $g = deg2rad(fmod(357.529 + 0.98560028 * $d, 360.0));
        $q = fmod(280.459 + 0.98564736 * $d, 360.0);
        $l = fmod($q + 1.915 * sin($g) + 0.020 * sin(2 * $g), 360.0);
        $e = 23.439 - 0.00000036 * $d;

        $rightAscension = rad2deg(atan2(cos(deg2rad($e)) * sin(deg2rad($l)), cos(deg2rad($l)))) / 15;
        $rightAscension = fmod($rightAscension + 24, 24);
        $declination = rad2deg(asin(sin(deg2rad($e)) * sin(deg2rad($l))));
        $equation = $q / 15 - $rightAscension;

        while ($equation > 12) {
            $equation -= 24;
        }

        while ($equation < -12) {
            $equation += 24;
        }

        return [$declination, $equation];
    }

    private function julianDate(int $year, int $month, int $day): float
    {
        if ($month <= 2) {
            $year--;
            $month += 12;
        }

        $a = intdiv($year, 100);
        $b = 2 - $a + intdiv($a, 4);

        return floor(365.25 * ($year + 4716)) + floor(30.6001 * ($month + 1)) + $day + $b - 1524.5;
    }
}
