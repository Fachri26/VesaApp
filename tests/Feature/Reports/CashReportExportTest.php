<?php

namespace Tests\Feature\Reports;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use PhpOffice\PhpSpreadsheet\Cell\DataType;
use PhpOffice\PhpSpreadsheet\IOFactory;
use Tests\Feature\Payments\InteractsWithPayments;
use Tests\TestCase;

class CashReportExportTest extends TestCase
{
    use CashReportFixtures, InteractsWithPayments, RefreshDatabase;

    public function test_csv_desember_memuat_bom_header_nominal_polos_pembalik_negatif_dan_netralisasi_formula(): void
    {
        $fixture = $this->seedDecemberCash();

        $response = $this->actingAs($fixture['admin'])
            ->get('/rekap-kas/ekspor?bulan=2026-12&format=csv');

        $response->assertOk();
        $this->assertStringContainsString('text/csv', (string) $response->headers->get('Content-Type'));
        $this->assertStringContainsString(
            'attachment; filename="rekap-kas-2026-12.csv"',
            (string) $response->headers->get('Content-Disposition'),
        );
        $this->assertStringContainsString('private', (string) $response->headers->get('Cache-Control'));
        $this->assertStringContainsString('no-store', (string) $response->headers->get('Cache-Control'));

        $content = (string) $response->getContent();
        $this->assertStringStartsWith("\xEF\xBB\xBF", $content);

        $records = $this->parseCsv($content);
        $this->assertSame(['tanggal', 'jenis', 'keterangan', 'kategori_atau_metode', 'referensi', 'nominal'], $records[0]);
        $this->assertContains(['2026-12-18', 'masuk', 'Pembayaran invoice INV-001/VC/XII/2026 - Klien Kas', 'transfer', 'INV-001/VC/XII/2026', '200000'], $records);
        $this->assertContains(['2026-12-22', 'masuk', 'Pembalik pembayaran #'.$fixture['payments'][3]->id, 'tunai', 'P-'.$fixture['reversal'], '-50000'], $records);
        $this->assertContains(['2026-12-10', 'keluar', "'=SUM(A1) - Toko Kabel", 'Jaringan', (string) $fixture['expenses'][0]->code, '100000'], $records);
        $this->assertContains(['#Uang masuk', '675000'], $records);
        $this->assertContains(['#Uang keluar', '190000'], $records);
        $this->assertContains(['#Laba bersih kas', '485000'], $records);
        $this->assertStringNotContainsString('Rp ', $content);

        $audit = DB::table('audit_logs')->where('action', 'cash_report_exported')->latest('id')->first();
        $this->assertNotNull($audit);
        $changes = json_decode((string) $audit->changes, true);
        $this->assertSame('2026-12', $changes['bulan']);
        $this->assertSame('csv', $changes['format']);
        $this->assertSame(6, $changes['row_count']);
    }

    public function test_xlsx_memiliki_lembar_rekap_dan_rincian_dengan_sel_nominal_numerik(): void
    {
        $fixture = $this->seedDecemberCash();

        $response = $this->actingAs($fixture['admin'])
            ->get('/rekap-kas/ekspor?bulan=2026-12&format=xlsx');

        $response->assertOk();
        $this->assertStringContainsString(
            'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
            (string) $response->headers->get('Content-Type'),
        );
        $this->assertStringContainsString(
            'attachment; filename="rekap-kas-2026-12.xlsx"',
            (string) $response->headers->get('Content-Disposition'),
        );

        $path = tempnam(sys_get_temp_dir(), 'rekap-kas-');
        file_put_contents($path, (string) $response->getContent());

        try {
            $spreadsheet = IOFactory::load($path);
            $this->assertSame(['Rekap', 'Rincian'], $spreadsheet->getSheetNames());

            $rekap = $spreadsheet->getSheetByName('Rekap');
            $this->assertNotNull($rekap);
            $this->assertSame(675000, $rekap->getCell('B4')->getValue());
            $this->assertSame(190000, $rekap->getCell('B5')->getValue());
            $this->assertSame(485000, $rekap->getCell('B6')->getValue());
            $this->assertSame(DataType::TYPE_NUMERIC, $rekap->getCell('B4')->getDataType());

            $rincian = $spreadsheet->getSheetByName('Rincian');
            $this->assertNotNull($rincian);
            $this->assertSame(
                ['tanggal', 'jenis', 'keterangan', 'kategori_atau_metode', 'referensi', 'nominal'],
                $rincian->rangeToArray('A1:F1')[0],
            );
            $this->assertSame('A2', $rincian->getFreezePane());
            $this->assertNotNull($rincian->getAutoFilter()->getRange());

            $lastRow = $rincian->getHighestDataRow();
            $sumIncome = 0;
            $sumExpense = 0;
            for ($row = 2; $row <= $lastRow; $row++) {
                $cell = $rincian->getCell("F{$row}");
                $this->assertSame(DataType::TYPE_NUMERIC, $cell->getDataType());
                if ($rincian->getCell("B{$row}")->getValue() === 'masuk') {
                    $sumIncome += (int) $cell->getValue();
                } else {
                    $sumExpense += (int) $cell->getValue();
                }
            }
            $this->assertSame(675000, $sumIncome);
            $this->assertSame(190000, $sumExpense);
            $this->assertSame(485000, $sumIncome - $sumExpense);
            $this->assertStringStartsWith("'=", $this->formulaCellValue($rincian));

            $audit = DB::table('audit_logs')->where('action', 'cash_report_exported')->latest('id')->first();
            $this->assertNotNull($audit);
            $changes = json_decode((string) $audit->changes, true);
            $this->assertSame('xlsx', $changes['format']);
        } finally {
            @unlink($path);
        }
    }

    public function test_bulan_tidak_valid_ditolak_422_dan_bulan_kosong_csv_hanya_header_dan_ringkasan_nol(): void
    {
        $fixture = $this->seedDecemberCash();

        $this->actingAs($fixture['admin'])
            ->getJson('/rekap-kas?bulan=2026-13')
            ->assertStatus(422)
            ->assertJsonValidationErrors('bulan');

        $this->actingAs($fixture['admin'])
            ->getJson('/rekap-kas/ekspor?bulan=13-2026&format=csv')
            ->assertStatus(422)
            ->assertJsonValidationErrors('bulan');

        $response = $this->actingAs($fixture['admin'])
            ->get('/rekap-kas/ekspor?bulan=2026-02&format=csv');
        $response->assertOk();
        $content = (string) $response->getContent();
        $records = $this->parseCsv($content);
        $this->assertSame(['tanggal', 'jenis', 'keterangan', 'kategori_atau_metode', 'referensi', 'nominal'], $records[0]);
        $this->assertContains(['#Uang masuk', '0'], $records);
        $this->assertContains(['#Uang keluar', '0'], $records);
        $this->assertContains(['#Laba bersih kas', '0'], $records);
        $this->assertCount(6, $records);
    }

    /**
     * @return list<list<string|null>>
     */
    private function parseCsv(string $csv): array
    {
        $this->assertStringStartsWith("\xEF\xBB\xBF", $csv);
        $handle = fopen('php://temp', 'r+');
        $this->assertIsResource($handle);
        fwrite($handle, substr($csv, 3));
        rewind($handle);

        $rows = [];

        try {
            while (($row = fgetcsv($handle, 0, ';', '"', '')) !== false) {
                if ($row === [null]) {
                    continue;
                }

                $rows[] = $row;
            }
        } finally {
            fclose($handle);
        }

        return $rows;
    }

    private function formulaCellValue($rincian): string
    {
        $lastRow = $rincian->getHighestDataRow();
        for ($row = 2; $row <= $lastRow; $row++) {
            $value = (string) $rincian->getCell("C{$row}")->getValue();
            if (str_contains($value, 'SUM(A1)')) {
                return $value;
            }
        }

        return '';
    }
}
