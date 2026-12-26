<?php

namespace Tests\Unit\Schedules;

use App\Enums\JobType;
use App\Enums\ScheduleStatus;
use App\Models\Schedule;
use App\Services\Schedules\ConflictDetector;
use App\Support\Wib;
use Carbon\CarbonImmutable;
use Tests\TestCase;

class ConflictDetectorTest extends TestCase
{
    public function test_jadwal_tumpang_tindih_bentrok_dan_bersebelahan_tidak(): void
    {
        $detector = new ConflictDetector;
        $schedule = $this->schedule('2026-12-17 10:00', '2026-12-17 11:00');

        $this->assertTrue($detector->overlaps($schedule, [
            'start' => Wib::toUtc(Wib::parse('2026-12-17 10:30')),
            'end' => Wib::toUtc(Wib::parse('2026-12-17 11:30')),
        ]));

        $this->assertFalse($detector->overlaps($schedule, [
            'start' => Wib::toUtc(Wib::parse('2026-12-17 11:00')),
            'end' => Wib::toUtc(Wib::parse('2026-12-17 12:00')),
        ]));
    }

    public function test_tentatif_pagi_memakai_jendela_waktu(): void
    {
        $detector = new ConflictDetector;
        $tentative = $this->schedule('2026-12-17 07:00', '2026-12-17 11:00', [
            'status' => ScheduleStatus::Tentatif,
            'time_exact' => false,
            'duration_min' => 60,
        ]);

        $this->assertTrue($detector->overlaps($tentative, [
            'start' => Wib::toUtc(Wib::parse('2026-12-17 10:00')),
            'end' => Wib::toUtc(Wib::parse('2026-12-17 11:00')),
        ]));

        $this->assertFalse($detector->overlaps($tentative, [
            'start' => Wib::toUtc(Wib::parse('2026-12-17 11:00')),
            'end' => Wib::toUtc(Wib::parse('2026-12-17 12:00')),
        ]));
    }

    public function test_menunggu_konfirmasi_juga_memakai_jendela_waktu(): void
    {
        $detector = new ConflictDetector;
        $waiting = $this->schedule('2026-12-17 07:00', '2026-12-17 11:00', [
            'status' => ScheduleStatus::MenungguKonfirmasi,
            'time_exact' => false,
        ]);

        $this->assertTrue($detector->overlaps($waiting, [
            'start' => Wib::toUtc(Wib::parse('2026-12-17 10:30')),
            'end' => Wib::toUtc(Wib::parse('2026-12-17 11:30')),
        ]));
    }

    public function test_jadwal_dibatalkan_soft_deleted_dan_belum_sepakat_diabaikan(): void
    {
        $detector = new ConflictDetector;
        $interval = [
            'start' => Wib::toUtc(Wib::parse('2026-12-17 10:00')),
            'end' => Wib::toUtc(Wib::parse('2026-12-17 11:00')),
        ];

        $cancelled = $this->schedule('2026-12-17 10:00', '2026-12-17 11:00', [
            'status' => ScheduleStatus::Dibatalkan,
        ]);
        $this->assertFalse($detector->overlaps($cancelled, $interval));

        $deleted = $this->schedule('2026-12-17 10:00', '2026-12-17 11:00');
        $deleted->deleted_at = CarbonImmutable::parse('2026-12-16 10:00', 'UTC');
        $this->assertFalse($detector->overlaps($deleted, $interval));

        $notAgreed = $this->schedule('2026-12-17 10:00', '2026-12-17 11:00', [
            'status' => ScheduleStatus::BelumSepakat,
            'starts_at' => null,
            'window_end' => null,
        ]);
        $this->assertFalse($detector->overlaps($notAgreed, $interval));
    }

    /**
     * @param  array<string, mixed>  $overrides
     */
    private function schedule(string $start, string $end, array $overrides = []): Schedule
    {
        $startsAt = Wib::toUtc(Wib::parse($start));
        $windowEnd = Wib::toUtc(Wib::parse($end));

        return new Schedule(array_merge([
            'client_id' => 1,
            'job_type' => JobType::LaptopKomputer->value,
            'starts_at' => $startsAt,
            'window_end' => $windowEnd,
            'duration_min' => 60,
            'time_exact' => true,
            'status' => ScheduleStatus::Terjadwal->value,
            'version' => 1,
        ], $overrides));
    }
}
