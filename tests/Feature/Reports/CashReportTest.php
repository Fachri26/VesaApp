<?php

namespace Tests\Feature\Reports;

use App\Models\Payment;
use App\Services\Reports\CashReportService;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\Feature\Payments\InteractsWithPayments;
use Tests\TestCase;

class CashReportTest extends TestCase
{
    use CashReportFixtures, InteractsWithPayments, RefreshDatabase;

    public function test_rekap_desember_2026_menghitung_kas_masuk_keluar_laba_dan_entri_belum_dihitung(): void
    {
        $fixture = $this->seedDecemberCash();
        $service = $this->app->make(CashReportService::class);

        $report = $service->month(2026, 12);

        $this->assertSame(675000, $report->income);
        $this->assertSame(190000, $report->expense);
        $this->assertSame(485000, $report->net);
        $this->assertCount(31, $report->daily);

        $this->assertSame(150000, $report->daily[4]['income']);
        $this->assertSame(675000, array_sum(array_column($report->daily, 'income')));
        $this->assertSame(190000, array_sum(array_column($report->daily, 'expense')));

        $this->assertSame(['Jaringan', 'Listrik'], array_column($report->categories, 'name'));
        $this->assertSame(100000, $report->categories[0]['total']);
        $this->assertSame('52.6', $report->categories[0]['percentage']);
        $this->assertSame(90000, $report->categories[1]['total']);
        $this->assertSame('47.4', $report->categories[1]['percentage']);
        $this->assertSame(190000, array_sum(array_column($report->categories, 'total')));

        $this->assertSame([
            'expense_waiting' => 1,
            'conflict_cases' => 1,
            'failed_messages' => 1,
            'total' => 3,
        ], $report->pending);

        $sources = [];
        foreach ($report->incomeSources as $source) {
            $sources[$source['key']] = $source['amount'];
        }
        $this->assertSame(575000, $sources['invoice']);
        $this->assertSame(100000, $sources['langsung']);

        $this->actingAs($fixture['admin'])
            ->get('/rekap-kas?bulan=2026-12')
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('CashReport/Index')
                ->where('bulan', '2026-12')
                ->where('report.income', '675000')
                ->where('report.expense', '190000')
                ->where('report.net', '485000')
                ->where('report.categories.0.total', '100000')
                ->where('report.categories.0.percentage', '52.6')
                ->where('report.pending.total', 3)
                ->where('report.pending.expense_waiting', 1)
                ->where('report.pending.conflict_cases', 1)
                ->where('report.pending.failed_messages', 1));
    }

    public function test_default_bulan_memakai_bulan_wib_berjalan(): void
    {
        $fixture = $this->seedDecemberCash();
        CarbonImmutable::setTestNow(CarbonImmutable::create(2026, 12, 27, 10, 0, 0, 'Asia/Jakarta'));

        try {
            $this->actingAs($fixture['admin'])
                ->get('/rekap-kas')
                ->assertOk()
                ->assertInertia(fn (Assert $page) => $page
                    ->component('CashReport/Index')
                    ->where('bulan', '2026-12')
                    ->where('report.income', '675000'));
        } finally {
            CarbonImmutable::setTestNow();
        }
    }

    public function test_pembalik_januari_tidak_mengubah_desember_dan_pengeluaran_soft_delete_keluar_dari_hitungan(): void
    {
        $fixture = $this->seedDecemberCash();

        // Pembalik kedua atas pembayaran November dicatat 3 Januari 2027.
        $november = Payment::factory()->create([
            'paid_on' => '2026-11-28',
            'amount' => 50000,
            'method' => 'tunai',
            'category' => 'penjualan_langsung',
        ]);
        $this->insertReversal($november, '2027-01-03');

        $service = $this->app->make(CashReportService::class);
        $december = $service->month(2026, 12);
        $january = $service->month(2027, 1);

        $this->assertSame(675000, $december->income);
        $this->assertSame(190000, $december->expense);
        $this->assertSame(485000, $december->net);

        $this->assertSame(-50000, $january->income);
        $this->assertSame(0, $january->expense);
        $this->assertSame(-50000, $january->net);
        $this->assertSame('-50000', $january->toArray()['net']);

        $fixture['expenses'][1]->delete();

        $afterDelete = $service->month(2026, 12);
        $this->assertSame(100000, $afterDelete->expense);
        $this->assertSame(575000, $afterDelete->net);
    }

    public function test_bulan_tanpa_data_menghasilkan_nol_dan_grafik_kosong(): void
    {
        $this->seedDecemberCash();
        $service = $this->app->make(CashReportService::class);
        $report = $service->month(2026, 2);

        $this->assertSame(0, $report->income);
        $this->assertSame(0, $report->expense);
        $this->assertSame(0, $report->net);
        $this->assertCount(28, $report->daily);
        $this->assertSame([], $report->categories);
        $this->assertSame(0, array_sum(array_column($report->daily, 'income')));
    }
}
