<?php

namespace Tests\Feature\Reports;

use App\Enums\ExpenseStatus;
use App\Models\Client;
use App\Models\Document;
use App\Models\Expense;
use App\Models\ExpenseCategory;
use App\Models\Payment;
use App\Models\Schedule;
use App\Models\User;
use App\Services\Reports\ReceivableRow;
use App\Services\Reports\ReceivableService;
use App\Support\Wib;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

class ReceivableTest extends TestCase
{
    use RefreshDatabase;

    protected function tearDown(): void
    {
        CarbonImmutable::setTestNow();
        parent::tearDown();
    }

    public function test_piutang_desember_menghitung_sisa_umur_kelompok_dan_mengecualikan_lunas_draft_dibatalkan(): void
    {
        $this->freeze();

        $admin = $this->admin();
        $client = Client::factory()->create(['name' => 'Klinik Sehat']);

        $invoiceA = Document::factory()->terkirim()->create([
            'client_id' => $client->id,
            'number' => 'INV-A',
            'total' => 575000,
            'issued_on' => '2026-12-18',
            'due_on' => '2026-12-25',
        ]);
        Payment::factory()->forInvoice($invoiceA)->create(['amount' => 200000, 'paid_on' => '2026-12-19']);
        Payment::factory()->forInvoice($invoiceA)->create(['amount' => 375000, 'paid_on' => '2026-12-20']);
        DB::table('documents')->where('id', $invoiceA->id)->update([
            'status' => 'Lunas',
            'version' => DB::raw('version + 1'),
            'updated_at' => now('UTC'),
        ]);

        $invoiceB = Document::factory()->terkirim()->create([
            'client_id' => $client->id,
            'number' => 'INV-B',
            'total' => 500000,
            'issued_on' => '2026-12-16',
            'due_on' => '2026-12-23',
        ]);

        $invoiceC = Document::factory()->terkirim()->create([
            'client_id' => $client->id,
            'number' => 'INV-C',
            'status' => 'Dibayar sebagian',
            'total' => 500000,
            'issued_on' => '2026-12-23',
            'due_on' => '2026-12-30',
        ]);
        Payment::factory()->forInvoice($invoiceC)->create(['amount' => 300000, 'paid_on' => '2026-12-24']);

        Document::factory()->create([
            'client_id' => $client->id,
            'status' => 'Draft',
            'total' => 400000,
            'issued_on' => '2026-12-20',
            'due_on' => '2026-12-27',
        ]);
        Document::factory()->terkirim()->create([
            'client_id' => $client->id,
            'number' => 'INV-D',
            'status' => 'Dibatalkan',
            'total' => 400000,
            'issued_on' => '2026-12-20',
            'due_on' => '2026-12-27',
        ]);

        $service = $this->app->make(ReceivableService::class);
        $rows = collect($service->invoices()->items())->keyBy('number');

        $this->assertCount(2, $rows);
        $this->assertArrayNotHasKey('INV-A', $rows->all());
        $this->assertArrayNotHasKey('INV-D', $rows->all());

        $rowB = $rows['INV-B'];
        $this->assertSame('8-30', $rowB->bucket);
        $this->assertSame(500000, $rowB->remaining);
        $this->assertSame(0, $rowB->paid);
        $this->assertSame(8, $rowB->ageDays);
        $this->assertSame(1, $rowB->daysOverdue);
        $this->assertSame('Terkirim', $rowB->status);

        $rowC = $rows['INV-C'];
        $this->assertSame('0-7', $rowC->bucket);
        $this->assertSame(200000, $rowC->remaining);
        $this->assertSame(300000, $rowC->paid);
        $this->assertSame(1, $rowC->ageDays);
        $this->assertSame(0, $rowC->daysOverdue);

        $this->assertSame([
            'total' => 700000,
            'count' => 2,
            'overdue_total' => 500000,
            'overdue_count' => 1,
        ], $service->summary());

        $this->assertSame([
            '0-7' => ['total' => 200000, 'count' => 1],
            '8-30' => ['total' => 500000, 'count' => 1],
            '>30' => ['total' => 0, 'count' => 0],
        ], $service->agingBuckets());

        $overdue = $service->overdue();
        $this->assertCount(1, $overdue);
        $this->assertSame('INV-B', $overdue[0]->number);
        $this->assertSame(500000, $overdue[0]->remaining);

        $this->actingAs($admin)
            ->get('/piutang')
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('Receivables/Index')
                ->where('summary.total', '700000')
                ->where('summary.count', 2)
                ->where('summary.overdue_total', '500000')
                ->where('summary.overdue_count', 1)
                ->where('summary.buckets.0-7.total', '200000')
                ->where('summary.buckets.8-30.total', '500000')
                ->where('summary.buckets.>30.total', '0')
                ->where('rows.total', 2)
                ->where('rows.data.0.number', 'INV-B')
                ->where('rows.data.0.remaining', '500000')
                ->where('rows.data.0.age_days', 8)
                ->where('rows.data.0.bucket', '8-30')
                ->where('rows.data.1.number', 'INV-C')
                ->where('rows.data.1.remaining', '200000'));
    }

    public function test_batas_umur_tujuh_tiga_puluh_dan_tiga_puluh_satu_hari(): void
    {
        $this->freeze();

        $client = Client::factory()->create(['name' => 'Batas Umur']);
        $cases = [
            'INV-7' => ['issued_on' => '2026-12-17', 'due_on' => '2026-12-24', 'total' => 100000],
            'INV-8' => ['issued_on' => '2026-12-16', 'due_on' => '2026-12-23', 'total' => 200000],
            'INV-30' => ['issued_on' => '2026-11-24', 'due_on' => '2026-12-01', 'total' => 300000],
            'INV-31' => ['issued_on' => '2026-11-23', 'due_on' => '2026-11-30', 'total' => 400000],
        ];

        foreach ($cases as $number => $data) {
            Document::factory()->terkirim()->create([
                'client_id' => $client->id,
                'number' => $number,
                'total' => $data['total'],
                'issued_on' => $data['issued_on'],
                'due_on' => $data['due_on'],
            ]);
        }

        $service = $this->app->make(ReceivableService::class);
        $rows = collect($service->invoices()->items())->keyBy('number');

        $this->assertSame(7, $rows['INV-7']->ageDays);
        $this->assertSame('0-7', $rows['INV-7']->bucket);
        $this->assertSame(8, $rows['INV-8']->ageDays);
        $this->assertSame('8-30', $rows['INV-8']->bucket);
        $this->assertSame(30, $rows['INV-30']->ageDays);
        $this->assertSame('8-30', $rows['INV-30']->bucket);
        $this->assertSame(31, $rows['INV-31']->ageDays);
        $this->assertSame('>30', $rows['INV-31']->bucket);

        $this->assertSame([
            '0-7' => ['total' => 100000, 'count' => 1],
            '8-30' => ['total' => 500000, 'count' => 2],
            '>30' => ['total' => 400000, 'count' => 1],
        ], $service->agingBuckets());
    }

    public function test_tanggal_invoice_di_masa_depan_dianggap_kelompok_nol_sampai_tujuh(): void
    {
        $this->freeze();

        $client = Client::factory()->create(['name' => 'Masa Depan']);
        Document::factory()->terkirim()->create([
            'client_id' => $client->id,
            'number' => 'INV-FUTURE',
            'total' => 150000,
            'issued_on' => '2026-12-26',
            'due_on' => '2027-01-02',
        ]);

        $row = $this->app->make(ReceivableService::class)->invoices()->items()[0];

        $this->assertSame(-2, $row->ageDays);
        $this->assertSame('0-7', $row->bucket);
    }

    public function test_tab_piutang_klien_ter_merge_menampilkan_invoice_terkunci_duplikat(): void
    {
        $this->freeze();

        $admin = $this->admin();
        $primary = Client::factory()->create(['name' => 'Klien Utama']);
        $duplicate = Client::factory()->create([
            'name' => 'Klien Duplikat',
            'merged_into_id' => $primary->id,
            'archived_at' => now('UTC'),
        ]);

        Document::factory()->terkirim()->create([
            'client_id' => $primary->id,
            'number' => 'INV-UTAMA',
            'total' => 100000,
            'issued_on' => '2026-12-20',
            'due_on' => '2026-12-27',
        ]);
        Document::factory()->terkirim()->create([
            'client_id' => $duplicate->id,
            'number' => 'INV-DUP',
            'total' => 250000,
            'issued_on' => '2026-12-19',
            'due_on' => '2026-12-26',
        ]);

        $service = $this->app->make(ReceivableService::class);
        $rows = collect($service->forClient((int) $primary->id))->keyBy('number');

        $this->assertCount(2, $rows);
        $this->assertArrayHasKey('INV-DUP', $rows->all());
        $this->assertSame(250000, $rows['INV-DUP']->remaining);

        $this->actingAs($admin)
            ->get("/klien/{$primary->id}")
            ->assertOk()
            ->assertInertia(function (Assert $page): void {
                $page->component('Clients/Show');
                $props = $page->toArray()['props'];

                $this->assertCount(2, $props['receivables']);
                $numbers = array_column($props['receivables'], 'number');
                $this->assertContains('INV-DUP', $numbers);
            });
    }

    public function test_beranda_menampilkan_perlu_ditinjau_jadwal_lewat_jatuh_tempo_dan_utang_pemasok(): void
    {
        $this->freeze();

        $admin = $this->admin();
        $client = Client::factory()->create(['name' => 'Klinik Sehat']);
        $category = ExpenseCategory::factory()->create(['name' => 'Material']);

        Document::factory()->terkirim()->create([
            'client_id' => $client->id,
            'number' => 'INV-B',
            'total' => 500000,
            'issued_on' => '2026-12-16',
            'due_on' => '2026-12-23',
        ]);

        $paidExpense = Expense::factory()->create([
            'category_id' => $category->id,
            'amount' => 90000,
            'paid_on' => '2026-12-10',
            'status' => ExpenseStatus::SudahDibayar->value,
        ]);
        Expense::factory()->belumDibayar()->create([
            'category_id' => $category->id,
            'amount' => 60000,
            'supplier' => 'Toko Kabel',
            'spent_on' => '2026-12-04',
        ]);
        Expense::factory()->belumDibayar()->create([
            'category_id' => $category->id,
            'amount' => 40000,
            'supplier' => 'CV Mitra',
            'spent_on' => '2026-12-05',
        ]);
        $deletedDebt = Expense::factory()->belumDibayar()->create([
            'category_id' => $category->id,
            'amount' => 50000,
            'supplier' => 'Toko Terhapus',
            'spent_on' => '2026-12-06',
        ]);
        $deletedDebt->delete();

        DB::table('conflict_cases')->insert([
            'kind' => 'K6',
            'entry_type' => 'expense',
            'entry_id' => $paidExpense->id,
            'chosen_option' => null,
            'created_at' => now('UTC'),
        ]);

        $first = Schedule::factory()->create([
            'client_id' => $client->id,
            'starts_at' => Wib::toUtc(Wib::parse('2026-12-24 08:00')),
            'status' => 'terjadwal',
        ]);
        $second = Schedule::factory()->create([
            'client_id' => $client->id,
            'starts_at' => Wib::toUtc(Wib::parse('2026-12-24 13:30')),
            'status' => 'terjadwal',
        ]);
        Schedule::factory()->create([
            'client_id' => $client->id,
            'starts_at' => Wib::toUtc(Wib::parse('2026-12-25 08:00')),
            'status' => 'terjadwal',
        ]);

        $this->actingAs($admin)
            ->get('/beranda')
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('Beranda')
                ->where('pending.total', 1)
                ->where('overdue.0.number', 'INV-B')
                ->where('overdue.0.remaining', '500000')
                ->where('overdue.0.days_overdue', 1)
                ->where('overdue_summary.total', '500000')
                ->where('overdue_summary.count', 1)
                ->where('overdue_summary.max_days_overdue', 1)
                ->where('supplier_debt.total', '100000')
                ->where('supplier_debt.count', 2)
                ->where('schedules.0.id', $first->id)
                ->where('schedules.1.id', $second->id)
                ->has('schedules', 2));
    }

    public function test_filter_kelompok_status_klien_pencarian_dan_paginasi(): void
    {
        $this->freeze();

        $clientA = Client::factory()->create(['name' => 'Klinik Sehat']);
        $clientB = Client::factory()->create(['name' => 'Toko Jaya']);

        Document::factory()->terkirim()->create([
            'client_id' => $clientA->id,
            'number' => 'INV-A1',
            'subject' => 'Servis jaringan',
            'total' => 500000,
            'issued_on' => '2026-12-16',
            'due_on' => '2026-12-23',
        ]);
        Document::factory()->terkirim()->create([
            'client_id' => $clientB->id,
            'number' => 'INV-B1',
            'subject' => 'Diskon 50%',
            'status' => 'Menunggu Cair',
            'total' => 300000,
            'issued_on' => '2026-12-23',
            'due_on' => '2026-12-30',
        ]);

        $service = $this->app->make(ReceivableService::class);

        $bucket = $service->invoices(null, ['bucket' => '8-30']);
        $this->assertSame(['INV-A1'], array_map(static fn (ReceivableRow $row): ?string => $row->number, $bucket->items()));

        $status = $service->invoices(null, ['status' => 'Menunggu Cair']);
        $this->assertSame(['INV-B1'], array_map(static fn (ReceivableRow $row): ?string => $row->number, $status->items()));

        $byClient = $service->invoices(null, ['client_id' => $clientA->id]);
        $this->assertSame(['INV-A1'], array_map(static fn (ReceivableRow $row): ?string => $row->number, $byClient->items()));

        $byName = $service->invoices(null, ['search' => 'klinik']);
        $this->assertSame(['INV-A1'], array_map(static fn (ReceivableRow $row): ?string => $row->number, $byName->items()));

        $bySubject = $service->invoices(null, ['search' => 'cctv']);
        $this->assertSame([], $bySubject->items());

        $literalPercent = $service->invoices(null, ['search' => '%']);
        $this->assertSame(['INV-B1'], array_map(static fn (ReceivableRow $row): ?string => $row->number, $literalPercent->items()));

        $page1 = $service->invoices(null, ['per_page' => 1, 'page' => 1]);
        $page2 = $service->invoices(null, ['per_page' => 1, 'page' => 2]);
        $this->assertSame(2, $page1->total());
        $this->assertSame('INV-A1', $page1->items()[0]->number);
        $this->assertSame('INV-B1', $page2->items()[0]->number);

        $this->actingAs($this->admin())
            ->get('/piutang?bucket=8-30&search=klinik')
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('Receivables/Index')
                ->where('filters.bucket', '8-30')
                ->where('filters.search', 'klinik')
                ->where('rows.total', 1)
                ->where('rows.data.0.number', 'INV-A1'));
    }

    private function freeze(): void
    {
        CarbonImmutable::setTestNow(CarbonImmutable::create(2026, 12, 24, 10, 0, 0, 'Asia/Jakarta'));
    }

    private function admin(): User
    {
        return User::query()->create([
            'name' => 'Admin Uji',
            'email' => 'admin@contoh.test',
            'role' => 'admin',
        ]);
    }
}
