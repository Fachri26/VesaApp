<?php

namespace Tests\Unit\Parser\Time;

use App\Services\Parser\Time\AiWhen;
use App\Services\Parser\Time\ConversationContext;
use App\Services\Parser\Time\DateTimeResolver;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class DateTimeResolverTest extends TestCase
{
    use RefreshDatabase;

    private DateTimeResolver $resolver;

    protected function setUp(): void
    {
        parent::setUp();

        $this->resolver = new DateTimeResolver;
    }

    public function test_rabu_after_ashar_from_tuesday_base_resolves_to_next_day_utc(): void
    {
        $this->insertTime('2026-12-23', 'ashar', '2026-12-23 08:22:00+00');
        $ctx = $this->context('2026-12-22 09:00:00', [0 => '2026-12-22']);

        $result = $this->resolver->resolve(
            new AiWhen('Rabu', 0, penandaSalat: 'ashar', keterangan: 'habis'),
            $ctx,
        );

        $this->assertTrue($result->isResolved());
        $this->assertSame('2026-12-23 08:52:00', $result->startsAt?->format('Y-m-d H:i:s'));
        $this->assertSame('UTC', $result->startsAt?->timezoneName);
        $this->assertSame('2026-12-23', $result->tanggalWib->format('Y-m-d'));
        $this->assertSame('Rabu, 23 Desember 2026', $result->tanggalLengkapWib());
        $this->assertTrue($result->timeExact);
        $this->assertFalse($result->tentative);
        $this->assertNull($result->windowEnd);
        $this->assertSame(60, $result->durationMin);
        $this->assertSame([], $result->ambiguities);
    }

    public function test_unqualified_hours_one_to_six_become_afternoon(): void
    {
        $ctx = $this->context('2026-12-22 09:00:00', [0 => '2026-12-22']);

        for ($hour = 1; $hour <= 6; $hour++) {
            $result = $this->resolver->resolve(
                new AiWhen('besok', 0, waktuTeks: 'jam '.$hour),
                $ctx,
            );

            $this->assertTrue($result->isResolved(), 'jam '.$hour);
            $this->assertSame(
                sprintf('2026-12-23 %02d:00', $hour + 12),
                $result->startsAt?->setTimezone('Asia/Jakarta')->format('Y-m-d H:i'),
                'jam '.$hour,
            );
        }
    }

    public function test_half_past_two_is_one_thirty_afternoon_and_other_hour_rules(): void
    {
        $ctx = $this->context('2026-12-22 09:00:00', [0 => '2026-12-22']);

        $halfTwo = $this->resolver->resolve(new AiWhen('besok', 0, waktuTeks: 'setengah 2'), $ctx);
        $this->assertSame('2026-12-23 13:30', $halfTwo->startsAt?->setTimezone('Asia/Jakarta')->format('Y-m-d H:i'));

        $halfSeven = $this->resolver->resolve(new AiWhen('besok', 0, waktuTeks: 'setengah 7'), $ctx);
        $this->assertSame('2026-12-23 18:30', $halfSeven->startsAt?->setTimezone('Asia/Jakarta')->format('Y-m-d H:i'));

        $jamSatu = $this->resolver->resolve(new AiWhen('besok', 0, waktuTeks: 'jam satu'), $ctx);
        $this->assertSame('2026-12-23 13:00', $jamSatu->startsAt?->setTimezone('Asia/Jakarta')->format('Y-m-d H:i'));

        $jamSatuAn = $this->resolver->resolve(new AiWhen('besok', 0, waktuTeks: 'jam 1an'), $ctx);
        $this->assertSame('2026-12-23 13:00', $jamSatuAn->startsAt?->setTimezone('Asia/Jakarta')->format('Y-m-d H:i'));

        $jamTujuhMalam = $this->resolver->resolve(new AiWhen('besok', 0, waktuTeks: 'jam 7 malam'), $ctx);
        $this->assertSame('2026-12-23 19:00', $jamTujuhMalam->startsAt?->setTimezone('Asia/Jakarta')->format('Y-m-d H:i'));

        $jamTujuhPagi = $this->resolver->resolve(new AiWhen('besok', 0, waktuTeks: 'jam 7 pagi'), $ctx);
        $this->assertSame('2026-12-23 07:00', $jamTujuhPagi->startsAt?->setTimezone('Asia/Jakarta')->format('Y-m-d H:i'));

        $jamSembilanMalam = $this->resolver->resolve(new AiWhen('besok', 0, waktuTeks: 'jam 9 malam'), $ctx);
        $this->assertSame('2026-12-23 21:00', $jamSembilanMalam->startsAt?->setTimezone('Asia/Jakarta')->format('Y-m-d H:i'));

        $jamTigaSore = $this->resolver->resolve(new AiWhen('besok', 0, waktuTeks: 'jam 3 sore'), $ctx);
        $this->assertSame('2026-12-23 15:00', $jamTigaSore->startsAt?->setTimezone('Asia/Jakarta')->format('Y-m-d H:i'));

        $jamDuaBelas = $this->resolver->resolve(new AiWhen('besok', 0, waktuTeks: 'jam 12'), $ctx);
        $this->assertSame('2026-12-23 12:00', $jamDuaBelas->startsAt?->setTimezone('Asia/Jakarta')->format('Y-m-d H:i'));
    }

    public function test_ambiguous_times_and_boundaries_do_not_guess(): void
    {
        $ctx = $this->context('2026-12-22 09:00:00', [0 => '2026-12-22']);

        $jamTujuh = $this->resolver->resolve(new AiWhen('besok', 0, waktuTeks: 'jam 7'), $ctx);
        $this->assertNull($jamTujuh->startsAt);
        $this->assertTrue($jamTujuh->hasAmbiguity(DateTimeResolver::REASON_JAM_PAGI_ATAU_MALAM));

        $jamLimaBelas = $this->resolver->resolve(new AiWhen('besok', 0, waktuTeks: 'jam 15'), $ctx);
        $this->assertNull($jamLimaBelas->startsAt);
        $this->assertTrue($jamLimaBelas->hasAmbiguity(DateTimeResolver::REASON_DI_LUAR_JAM_KUNJUNGAN));

        $sebelum = $this->resolver->resolve(new AiWhen('besok', 0, waktuTeks: 'sebelum jam 10'), $ctx);
        $this->assertNull($sebelum->startsAt);
        $this->assertTrue($sebelum->hasAmbiguity(DateTimeResolver::REASON_BATAS_BUKAN_JAM));

        $palingLambat = $this->resolver->resolve(new AiWhen('besok', 0, waktuTeks: 'paling lambat jam 10'), $ctx);
        $this->assertNull($palingLambat->startsAt);
        $this->assertTrue($palingLambat->hasAmbiguity(DateTimeResolver::REASON_BATAS_BUKAN_JAM));

        $tengahMalam = $this->resolver->resolve(new AiWhen('besok', 0, waktuTeks: 'jam 12 malam'), $ctx);
        $this->assertNull($tengahMalam->startsAt);
        $this->assertTrue($tengahMalam->hasAmbiguity(DateTimeResolver::REASON_DI_LUAR_JAM_KUNJUNGAN));

        $jamSepuluhMalam = $this->resolver->resolve(new AiWhen('besok', 0, waktuTeks: 'jam 10 malam'), $ctx);
        $this->assertNull($jamSepuluhMalam->startsAt);
        $this->assertTrue($jamSepuluhMalam->hasAmbiguity(DateTimeResolver::REASON_DI_LUAR_JAM_KUNJUNGAN));
    }

    public function test_siang_without_hour_is_tentative_window_from_settings(): void
    {
        $ctx = $this->context('2026-12-22 09:00:00', [0 => '2026-12-22']);

        $result = $this->resolver->resolve(new AiWhen('besok', 0, waktuTeks: 'siang'), $ctx);

        $this->assertTrue($result->isResolved());
        $this->assertFalse($result->timeExact);
        $this->assertTrue($result->tentative);
        $this->assertSame('2026-12-23 11:00', $result->startsAt?->setTimezone('Asia/Jakarta')->format('Y-m-d H:i'));
        $this->assertSame('2026-12-23 15:00', $result->windowEnd?->setTimezone('Asia/Jakarta')->format('Y-m-d H:i'));
        $this->assertSame('2026-12-23 04:00:00', $result->startsAt?->format('Y-m-d H:i:s'));
        $this->assertSame('2026-12-23 08:00:00', $result->windowEnd?->format('Y-m-d H:i:s'));
        $this->assertSame(240, $result->durationMin);
    }

    public function test_day_name_same_as_base_date_and_past_date_are_flagged(): void
    {
        $ctx = $this->context('2026-12-22 09:00:00', [0 => '2026-12-22']);

        $sameDay = $this->resolver->resolve(new AiWhen('Selasa', 0, waktuTeks: 'jam 3'), $ctx);
        $this->assertTrue($sameDay->hasAmbiguity(DateTimeResolver::REASON_HARI_INI_DISEBUT));
        $this->assertSame('2026-12-22', $sameDay->tanggalWib->format('Y-m-d'));

        $yesterday = $this->resolver->resolve(new AiWhen('kemarin', 0, waktuTeks: 'jam 3'), $ctx);
        $this->assertTrue($yesterday->tanggalLampau);
        $this->assertTrue($yesterday->hasAmbiguity(DateTimeResolver::REASON_TANGGAL_LAMPAU));
        $this->assertSame('2026-12-21', $yesterday->tanggalWib->format('Y-m-d'));
    }

    public function test_bubble_date_is_used_instead_of_received_at_and_late_night_besok_stays_next_day(): void
    {
        $ctx = $this->context('2026-12-24 09:00:00', [0 => '2026-12-22', 1 => '2026-12-23']);

        $fromBubble = $this->resolver->resolve(new AiWhen('besok', 0, waktuTeks: 'jam 3'), $ctx);
        $this->assertSame('2026-12-23', $fromBubble->tanggalWib->format('Y-m-d'));
        $this->assertTrue($fromBubble->tanggalLampau);

        $lateNight = $this->context('2026-12-24 23:50:00', []);
        $lateResult = $this->resolver->resolve(new AiWhen('besok', null, waktuTeks: 'jam 3'), $lateNight);
        $this->assertSame('2026-12-25', $lateResult->tanggalWib->format('Y-m-d'));
        $this->assertFalse($lateResult->tanggalLampau);
    }

    public function test_out_of_range_bubble_index_falls_back_to_received_at_with_flag(): void
    {
        $ctx = $this->context('2026-12-24 09:00:00', [0 => '2026-12-22']);

        $result = $this->resolver->resolve(new AiWhen('besok', 9, waktuTeks: 'jam 3'), $ctx);

        $this->assertTrue($result->hasAmbiguity(DateTimeResolver::REASON_ACUAN_TIDAK_JELAS));
        $this->assertSame('2026-12-25', $result->tanggalWib->format('Y-m-d'));
    }

    public function test_prayer_marker_without_keterangan_stays_ambiguous(): void
    {
        $this->insertTime('2026-12-23', 'ashar', '2026-12-23 08:22:00+00');
        $ctx = $this->context('2026-12-22 09:00:00', [0 => '2026-12-22']);

        $result = $this->resolver->resolve(
            new AiWhen('Rabu', 0, penandaSalat: 'ashar', keterangan: null),
            $ctx,
        );

        $this->assertNull($result->startsAt);
        $this->assertNotSame([], $result->ambiguities);
    }

    /**
     * @param  array<int, string>  $bubbleDates
     */
    private function context(string $receivedAtWib, array $bubbleDates): ConversationContext
    {
        $received = CarbonImmutable::parse($receivedAtWib, 'Asia/Jakarta');

        return new ConversationContext(
            $bubbleDates,
            $received,
            $received->startOfDay(),
        );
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
