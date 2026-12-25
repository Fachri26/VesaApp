<?php

namespace Tests\Unit\Documents;

use App\Services\Documents\DocumentDates;
use Carbon\CarbonImmutable;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;

class DocumentDatesTest extends TestCase
{
    public function test_issued_on_default_tanggal_wib(): void
    {
        $dates = new DocumentDates;
        $now = CarbonImmutable::parse('2026-12-24 18:30:00', 'UTC');

        $issued = $dates->issuedOn($now);

        $this->assertSame('2026-12-25', $issued->format('Y-m-d'));
        $this->assertSame('Asia/Jakarta', $issued->timezoneName);
        $this->assertSame('00:00:00', $issued->format('H:i:s'));
    }

    public function test_due_date_memakai_default_klien_atau_pengaturan(): void
    {
        $dates = new DocumentDates;

        $issued = CarbonImmutable::parse('2026-12-21');
        $this->assertSame('2026-12-28', $dates->dueDate($issued, null, 7)->format('Y-m-d'));

        $issuedAkhirTahun = CarbonImmutable::parse('2026-12-28');
        $this->assertSame('2027-01-04', $dates->dueDate($issuedAkhirTahun, 7, 7)->format('Y-m-d'));

        $this->assertSame('2026-12-31', $dates->dueDate($issued, 10, 7)->format('Y-m-d'));
    }

    public function test_due_date_menolak_hari_negatif(): void
    {
        $this->expectException(InvalidArgumentException::class);

        (new DocumentDates)->dueDate(CarbonImmutable::parse('2026-12-21'), -1, 7);
    }

    public function test_valid_until_default_empat_belas_hari(): void
    {
        $dates = new DocumentDates;
        $issued = CarbonImmutable::parse('2026-12-24');

        $this->assertSame('2027-01-07', $dates->validUntil($issued)->format('Y-m-d'));
    }

    public function test_format_tanggal_dan_jam(): void
    {
        $dates = new DocumentDates;
        $date = CarbonImmutable::parse('2026-12-24');

        $this->assertSame('24 Desember 2026', $dates->formatTanggal($date));
        $this->assertSame('24 Des 2026', $dates->formatTanggalTabel($date));

        $this->assertSame('14.30 WIB', $dates->formatJam('2026-12-24 07:30:00 UTC'));
        $this->assertSame('14.30 WIB', $dates->formatJam(CarbonImmutable::parse('2026-12-24 07:30:00', 'UTC')));
        $this->assertSame('00.05 WIB', $dates->formatJam(CarbonImmutable::parse('2026-12-24 17:05:00', 'UTC')));
    }

    public function test_aging_bucket(): void
    {
        $dates = new DocumentDates;
        $today = CarbonImmutable::parse('2026-12-24', 'Asia/Jakarta');

        $this->assertSame('0-7', $dates->agingBucket($today->subDays(0), $today));
        $this->assertSame('0-7', $dates->agingBucket($today->subDays(7), $today));
        $this->assertSame('8-30', $dates->agingBucket($today->subDays(8), $today));
        $this->assertSame('8-30', $dates->agingBucket($today->subDays(30), $today));
        $this->assertSame('>30', $dates->agingBucket($today->subDays(31), $today));
        $this->assertSame('0-7', $dates->agingBucket($today->addDays(1), $today));
    }
}
