<?php

namespace Tests\Unit\Prayer;

use App\Services\Prayer\PrayerTimeGenerator;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class PrayerTimeGeneratorTest extends TestCase
{
    use RefreshDatabase;

    public function test_jakarta_times_match_kemenag_fixture_within_two_minutes(): void
    {
        $generator = new PrayerTimeGenerator;

        $fixtures = [
            '2026-12-24' => [
                'subuh' => '04:15',
                'zuhur' => '11:56',
                'ashar' => '15:22',
                'magrib' => '18:10',
                'isya' => '19:25',
            ],
            '2027-01-01' => [
                'subuh' => '04:19',
                'zuhur' => '11:59',
                'ashar' => '15:25',
                'magrib' => '18:13',
                'isya' => '19:29',
            ],
        ];

        foreach ($fixtures as $date => $expected) {
            $actual = $generator->localTimes($date);

            $this->assertSame(array_keys($expected), array_keys($actual), $date);

            foreach ($expected as $name => $time) {
                $diff = abs($this->minutes($actual[$name]) - $this->minutes($time));
                $this->assertLessThanOrEqual(2, $diff, "{$date} {$name}: {$actual[$name]} vs {$time}");
            }
        }
    }

    public function test_generate_fills_whole_year_and_is_idempotent(): void
    {
        $generator = new PrayerTimeGenerator;

        $this->assertSame(1825, $generator->generate(2026));
        $this->assertDatabaseCount('prayer_times', 1825);

        $this->assertSame(1825, $generator->generate(2026));
        $this->assertDatabaseCount('prayer_times', 1825);

        $row = DB::table('prayer_times')->where('date', '2026-12-24')->where('name', 'ashar')->first();
        $this->assertNotNull($row);
        $this->assertSame(
            '2026-12-24 08:22:00',
            CarbonImmutable::parse((string) $row->at)->setTimezone('UTC')->format('Y-m-d H:i:s'),
        );
    }

    public function test_command_generates_requested_year_and_is_scheduled_in_december(): void
    {
        $this->artisan('prayer:generate 2026')
            ->expectsOutputToContain('1825 baris')
            ->assertSuccessful();

        $this->assertDatabaseCount('prayer_times', 1825);

        $this->artisan('schedule:list')
            ->expectsOutputToContain('prayer:generate')
            ->assertSuccessful();
    }

    private function minutes(string $time): int
    {
        [$hour, $minute] = array_map('intval', explode(':', $time));

        return $hour * 60 + $minute;
    }
}
