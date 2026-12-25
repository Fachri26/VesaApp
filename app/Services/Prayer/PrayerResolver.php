<?php

namespace App\Services\Prayer;

use App\Enums\PrayerName;
use App\Services\Settings\Settings;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Throwable;

final class PrayerResolver
{
    private const KETERANGAN = ['sebelum', 'setelah', 'habis', 'sekitar'];

    public function __construct(
        private readonly PrayerTimeGenerator $generator = new PrayerTimeGenerator,
    ) {}

    public function resolve(PrayerName $nama, ?string $keterangan, CarbonImmutable $tanggalWib): PrayerResolution
    {
        $keterangan = $keterangan !== null ? trim($keterangan) : null;

        if ($keterangan === null || $keterangan === '') {
            return PrayerResolution::ambiguous($nama, $keterangan, 'keterangan_kosong');
        }

        if (! in_array($keterangan, self::KETERANGAN, true)) {
            return PrayerResolution::ambiguous($nama, $keterangan, 'keterangan_tidak_dikenal');
        }

        $date = $tanggalWib->setTimezone('Asia/Jakarta')->format('Y-m-d');
        $at = $this->lookup($date, $nama->value);

        if ($at === null) {
            $year = (int) substr($date, 0, 4);

            try {
                $this->generator->generate($year);
            } catch (Throwable) {
                return PrayerResolution::ambiguous($nama, $keterangan, 'tabel_salat_tidak_tersedia');
            }

            $at = $this->lookup($date, $nama->value);
        }

        if ($at === null) {
            return PrayerResolution::ambiguous($nama, $keterangan, 'tabel_salat_tidak_tersedia');
        }

        $offsets = Settings::get('prayer.offsets_min');
        $offset = is_array($offsets) && isset($offsets[$keterangan]) && is_int($offsets[$keterangan])
            ? $offsets[$keterangan]
            : 0;

        return new PrayerResolution(
            $nama,
            $keterangan,
            $at->setTimezone('UTC')->addMinutes($offset),
            false,
        );
    }

    private function lookup(string $date, string $name): ?CarbonImmutable
    {
        $value = DB::table('prayer_times')
            ->where('date', $date)
            ->where('name', $name)
            ->value('at');

        if ($value === null) {
            return null;
        }

        return CarbonImmutable::parse((string) $value, 'UTC')->setTimezone('UTC');
    }
}
