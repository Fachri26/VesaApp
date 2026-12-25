<?php

namespace Tests\Unit\Prayer;

use App\Enums\PrayerName;
use App\Services\Prayer\PrayerResolver;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class PrayerResolverTest extends TestCase
{
    use RefreshDatabase;

    public function test_ashar_after_and_zuhur_before_apply_offsets_in_utc(): void
    {
        $this->insertTime('2026-12-24', 'ashar', '2026-12-24 08:22:00+00');
        $this->insertTime('2026-12-24', 'zuhur', '2026-12-24 04:56:00+00');

        $resolver = new PrayerResolver;
        $date = CarbonImmutable::parse('2026-12-24', 'Asia/Jakarta');

        $ashar = $resolver->resolve(PrayerName::Ashar, 'setelah', $date);
        $this->assertFalse($ashar->ambiguous);
        $this->assertSame('2026-12-24 08:52:00', $ashar->at?->format('Y-m-d H:i:s'));
        $this->assertSame('UTC', $ashar->at?->timezoneName);

        $zuhur = $resolver->resolve(PrayerName::Zuhur, 'sebelum', $date);
        $this->assertFalse($zuhur->ambiguous);
        $this->assertSame('2026-12-24 04:26:00', $zuhur->at?->format('Y-m-d H:i:s'));
    }

    public function test_prayer_marker_without_keterangan_is_ambiguous(): void
    {
        $this->insertTime('2026-12-24', 'ashar', '2026-12-24 08:22:00+00');

        $result = (new PrayerResolver)->resolve(
            PrayerName::Ashar,
            null,
            CarbonImmutable::parse('2026-12-24', 'Asia/Jakarta'),
        );

        $this->assertTrue($result->ambiguous);
        $this->assertNull($result->at);
        $this->assertContains('keterangan_kosong', $result->reasons);
    }

    public function test_unknown_keterangan_is_ambiguous(): void
    {
        $result = (new PrayerResolver)->resolve(
            PrayerName::Ashar,
            'nanti',
            CarbonImmutable::parse('2026-12-24', 'Asia/Jakarta'),
        );

        $this->assertTrue($result->ambiguous);
        $this->assertContains('keterangan_tidak_dikenal', $result->reasons);
    }

    public function test_missing_date_triggers_one_off_year_generation(): void
    {
        $result = (new PrayerResolver)->resolve(
            PrayerName::Magrib,
            'sekitar',
            CarbonImmutable::parse('2026-12-24', 'Asia/Jakarta'),
        );

        $this->assertFalse($result->ambiguous);
        $this->assertNotNull($result->at);
        $this->assertSame(1825, DB::table('prayer_times')->count());
        $this->assertSame('18:09', $result->at?->setTimezone('Asia/Jakarta')->format('H:i'));
    }

    public function test_year_outside_table_range_fails_safely(): void
    {
        $result = (new PrayerResolver)->resolve(
            PrayerName::Subuh,
            'setelah',
            CarbonImmutable::parse('1800-01-01', 'Asia/Jakarta'),
        );

        $this->assertTrue($result->ambiguous);
        $this->assertNull($result->at);
        $this->assertContains('tabel_salat_tidak_tersedia', $result->reasons);
    }

    public function test_offset_crossing_midnight_yields_correct_absolute_utc_timestamp(): void
    {
        $this->insertTime('2026-12-24', 'subuh', '2026-12-23 17:10:00+00');

        $result = (new PrayerResolver)->resolve(
            PrayerName::Subuh,
            'sebelum',
            CarbonImmutable::parse('2026-12-24', 'Asia/Jakarta'),
        );

        $this->assertFalse($result->ambiguous);
        $this->assertSame('2026-12-23 16:40:00', $result->at?->format('Y-m-d H:i:s'));
    }

    private function insertTime(string $date, string $name, string $atUtc): void
    {
        DB::table('prayer_times')->insert([
            'date' => $date,
            'name' => $name,
            'at' => $atUtc,
        ]);
    }
}
