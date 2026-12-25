<?php

namespace Tests\Feature\Reports;

use App\Models\Client;
use App\Models\Document;
use App\Models\Expense;
use App\Models\ExpenseCategory;
use App\Services\Documents\Pdf\DocumentPdfRenderer;
use App\Services\Reports\MarginReportService;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Tests\Feature\Payments\InteractsWithPayments;
use Tests\TestCase;

class MarginTest extends TestCase
{
    use InteractsWithPayments, RefreshDatabase;

    private object $renderer;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        Storage::fake('private');

        $this->renderer = new class implements DocumentPdfRenderer
        {
            /** @var list<array<string, mixed>> */
            public array $payloads = [];

            public function render(array $payload): string
            {
                $this->payloads[] = $payload;

                return "%PDF-1.4\n% uji ".count($this->payloads)."\n";
            }
        };

        $this->app->instance(DocumentPdfRenderer::class, $this->renderer);
    }

    public function test_margin_per_item_ringkasan_dokumen_dan_visibilitas_admin(): void
    {
        $admin = $this->admin();
        [$client, $contact] = $this->clientWithContact('Klinik Margin');
        $sparepart = ExpenseCategory::factory()->create(['name' => 'sparepart']);

        $first = $this->expense($sparepart, $client, 250000, 'RAM 8GB');
        $second = $this->expense($sparepart, $client, 50000, 'Jasa pasang RAM');
        $deleted = $this->expense($sparepart, $client, 100000, 'Batal dibeli');

        $this->actingAs($admin)
            ->post('/dokumen', $this->invoicePayload($client, $contact, [
                'issued_on' => '2026-12-10',
                'due_on' => '2026-12-17',
                'work_completed_on' => '2026-12-10',
                'discount' => '25000',
                'items' => [
                    [
                        'type' => 'sparepart',
                        'description' => 'RAM 8GB',
                        'qty' => '1',
                        'unit' => 'pcs',
                        'unit_price' => '400000',
                        'position' => 0,
                        'expense_ids' => [$first->id, $second->id, $deleted->id],
                    ],
                    [
                        'type' => 'jasa',
                        'description' => 'Instalasi',
                        'qty' => '1',
                        'unit' => 'unit',
                        'unit_price' => '200000',
                        'position' => 1,
                    ],
                ],
            ]))
            ->assertRedirect();

        $draft = Document::query()->firstOrFail();
        $itemIds = DB::table('document_items')
            ->where('document_id', $draft->id)
            ->orderBy('position')
            ->pluck('id')
            ->map(static fn ($id): int => (int) $id)
            ->all();

        $deleted->delete();
        $this->assertNotNull($deleted->fresh()?->deleted_at);
        $this->assertSame($itemIds[0], Expense::withTrashed()->findOrFail($deleted->id)->document_item_id);

        $service = app(MarginReportService::class);
        $margin = $service->forDocument((int) $draft->id);

        $this->assertSame(600000, $margin->subtotal);
        $this->assertSame(25000, $margin->discount);
        $this->assertSame(300000, $margin->totalModal);
        $this->assertSame(575000, $margin->dasar);
        $this->assertSame(275000, $margin->labaKotor);
        $this->assertSame('47.8', $margin->persen);

        $this->assertCount(2, $margin->items);
        $this->assertSame(400000, $margin->items[0]->revenue);
        $this->assertSame(300000, $margin->items[0]->cost);
        $this->assertSame(100000, $margin->items[0]->margin);
        $this->assertSame('25.0', $margin->items[0]->marginPercent);
        $this->assertTrue($margin->items[0]->hasCost);

        $this->assertSame(200000, $margin->items[1]->revenue);
        $this->assertSame(0, $margin->items[1]->cost);
        $this->assertSame(200000, $margin->items[1]->margin);
        $this->assertSame('100.0', $margin->items[1]->marginPercent);
        $this->assertFalse($margin->items[1]->hasCost);

        $this->actingAs($admin)
            ->get("/dokumen/{$draft->id}")
            ->assertOk()
            ->assertInertia(function ($page): void {
                $page->component('Documents/Show');
                $props = $page->toArray()['props'];

                $this->assertArrayHasKey('margin', $props);
                $this->assertSame(300000, $props['margin']['items'][0]['cost']);
                $this->assertSame(100000, $props['margin']['items'][0]['margin']);
                $this->assertSame('25.0', $props['margin']['items'][0]['margin_percent']);
                $this->assertTrue($props['margin']['items'][0]['has_cost']);
                $this->assertFalse($props['margin']['items'][1]['has_cost']);
                $this->assertSame(0, $props['margin']['items'][1]['cost']);
                $this->assertSame(300000, $props['margin']['total_modal']);
                $this->assertSame(575000, $props['margin']['dasar']);
                $this->assertSame(275000, $props['margin']['laba_kotor']);
                $this->assertSame('47.8', $props['margin']['persen']);
            });

        $this->actingAs($admin)
            ->get("/dokumen/{$draft->id}/pdf")
            ->assertOk();

        $this->assertNotEmpty($this->renderer->payloads);
        $previewPayload = $this->renderer->payloads[count($this->renderer->payloads) - 1];
        $this->assertNoInternalKeys($previewPayload);

        $this->actingAs($admin)
            ->get("/dokumen/{$draft->id}/ubah")
            ->assertOk()
            ->assertInertia(function ($page): void {
                $props = $page->toArray()['props'];
                $this->assertArrayNotHasKey('margin', $props);
                $this->assertNoInternalKeys($props);
            });

        $this->actingAs($admin)
            ->get('/dokumen?tab=invoice')
            ->assertOk()
            ->assertInertia(function ($page): void {
                $props = $page->toArray()['props'];
                $this->assertArrayNotHasKey('margin', $props);
                $this->assertNoInternalKeys($props);
            });

        $this->actingAs($admin)
            ->get('/dokumen/baru?type=invoice')
            ->assertOk()
            ->assertInertia(function ($page): void {
                $props = $page->toArray()['props'];
                $this->assertArrayNotHasKey('margin', $props);
                $this->assertNoInternalKeys($props);
            });

        $this->finalizeInvoice($draft, $admin);
        $this->assertSame('Terkirim', $draft->fresh()?->status?->value);

        $snapshot = DB::table('document_snapshots')
            ->where('document_id', $draft->id)
            ->orderByDesc('version')
            ->first();
        $this->assertNotNull($snapshot);
        $snapshotData = json_decode((string) $snapshot->data, true, 512, JSON_THROW_ON_ERROR);
        $this->assertNoInternalKeys($snapshotData);
        $this->assertStringNotContainsString('"expense_ids"', (string) $snapshot->data);

        $finalPayload = $this->renderer->payloads[count($this->renderer->payloads) - 1];
        $this->assertNoInternalKeys($finalPayload);
        $this->assertStringNotContainsString('"expense_ids"', json_encode($finalPayload, JSON_THROW_ON_ERROR));

        $this->actingAs($admin)
            ->get("/dokumen/{$draft->id}")
            ->assertOk()
            ->assertInertia(function ($page): void {
                $props = $page->toArray()['props'];
                $this->assertArrayHasKey('margin', $props);
                $this->assertSame(275000, $props['margin']['laba_kotor']);
            });

        $developer = $this->developer();

        $this->actingAs($developer)->get("/dokumen/{$draft->id}")->assertForbidden();
        $this->actingAs($developer)->get("/dokumen/{$draft->id}/pdf")->assertForbidden();
        $this->actingAs($developer)->get('/pengeluaran?tab=belum_ditagihkan')->assertForbidden();
        $this->actingAs($developer)
            ->post('/pengeluaran/tagihkan', ['type' => 'invoice', 'expense_ids' => [$first->id]])
            ->assertForbidden();
    }

    public function test_margin_periode_mengelompokkan_dokumen_dan_mengecualikan_draft_serta_di_luar_rentang(): void
    {
        $admin = $this->admin();
        [$client, $contact] = $this->clientWithContact('Klinik Periode');
        $sparepart = ExpenseCategory::factory()->create(['name' => 'sparepart']);

        $first = $this->expense($sparepart, $client, 250000, 'RAM 8GB');
        $second = $this->expense($sparepart, $client, 50000, 'Jasa pasang');
        $deleted = $this->expense($sparepart, $client, 100000, 'Dibatalkan');

        $this->actingAs($admin)
            ->post('/dokumen', $this->invoicePayload($client, $contact, [
                'issued_on' => '2026-12-10',
                'due_on' => '2026-12-17',
                'work_completed_on' => '2026-12-10',
                'discount' => '25000',
                'items' => [
                    [
                        'type' => 'sparepart',
                        'description' => 'RAM 8GB',
                        'qty' => '1',
                        'unit' => 'pcs',
                        'unit_price' => '400000',
                        'position' => 0,
                        'expense_ids' => [$first->id, $second->id, $deleted->id],
                    ],
                    [
                        'type' => 'jasa',
                        'description' => 'Instalasi',
                        'qty' => '1',
                        'unit' => 'unit',
                        'unit_price' => '200000',
                        'position' => 1,
                    ],
                ],
            ]))
            ->assertRedirect();

        $decemberInvoice = Document::query()->latest('id')->firstOrFail();
        $deleted->delete();
        $this->finalizeInvoice($decemberInvoice, $admin);

        $this->actingAs($admin)
            ->post('/dokumen', $this->invoicePayload($client, $contact, [
                'issued_on' => '2026-12-15',
                'due_on' => '2026-12-22',
                'work_completed_on' => '2026-12-15',
                'discount' => '0',
                'items' => [
                    [
                        'type' => 'jasa',
                        'description' => 'Draft desember',
                        'qty' => '1',
                        'unit' => 'unit',
                        'unit_price' => '100000',
                    ],
                ],
            ]))
            ->assertRedirect();
        $decemberDraft = Document::query()->latest('id')->firstOrFail();

        $this->actingAs($admin)
            ->post('/dokumen', $this->invoicePayload($client, $contact, [
                'issued_on' => '2026-11-30',
                'due_on' => '2026-12-07',
                'work_completed_on' => '2026-11-30',
                'discount' => '0',
                'items' => [
                    [
                        'type' => 'jasa',
                        'description' => 'Invoice november',
                        'qty' => '1',
                        'unit' => 'unit',
                        'unit_price' => '100000',
                    ],
                ],
            ]))
            ->assertRedirect();
        $novemberInvoice = Document::query()->latest('id')->firstOrFail();
        $this->finalizeInvoice($novemberInvoice, $admin);

        $this->actingAs($admin)
            ->post('/dokumen', $this->invoicePayload($client, $contact, [
                'type' => 'quote',
                'issued_on' => '2026-12-20',
                'due_on' => null,
                'work_completed_on' => null,
                'valid_until' => '2027-01-03',
                'discount' => '0',
                'items' => [
                    [
                        'type' => 'jasa',
                        'description' => 'Penawaran desember',
                        'qty' => '1',
                        'unit' => 'unit',
                        'unit_price' => '100000',
                    ],
                ],
            ]))
            ->assertRedirect();
        $decemberQuote = Document::query()->latest('id')->firstOrFail();
        $this->finalizeInvoice($decemberQuote, $admin);
        $this->assertSame('Terkirim', $decemberQuote->fresh()?->status?->value);

        $report = app(MarginReportService::class)->forPeriod(
            CarbonImmutable::parse('2026-12-01'),
            CarbonImmutable::parse('2026-12-31'),
        );

        $this->assertCount(2, $report['documents']);
        $this->assertSame([$decemberInvoice->id, $decemberQuote->id], array_column($report['documents'], 'document_id'));
        $this->assertSame(['invoice', 'quote'], array_column($report['documents'], 'type'));
        $this->assertNotContains($decemberDraft->id, array_column($report['documents'], 'document_id'));
        $this->assertNotContains($novemberInvoice->id, array_column($report['documents'], 'document_id'));

        $invoiceRow = $report['documents'][0];
        $this->assertSame(600000, $invoiceRow['subtotal']);
        $this->assertSame(25000, $invoiceRow['discount']);
        $this->assertSame(300000, $invoiceRow['total_modal']);
        $this->assertSame(575000, $invoiceRow['dasar']);
        $this->assertSame(275000, $invoiceRow['laba_kotor']);
        $this->assertSame('47.8', $invoiceRow['persen']);
        $this->assertSame('Klinik Periode', $invoiceRow['client_name']);

        $quoteRow = $report['documents'][1];
        $this->assertSame(100000, $quoteRow['subtotal']);
        $this->assertSame(0, $quoteRow['total_modal']);
        $this->assertSame(100000, $quoteRow['dasar']);
        $this->assertSame(100000, $quoteRow['laba_kotor']);
        $this->assertSame('100.0', $quoteRow['persen']);

        $this->assertSame(300000, $report['totals']['total_modal']);
        $this->assertSame(675000, $report['totals']['dasar']);
        $this->assertSame(375000, $report['totals']['laba_kotor']);
        $this->assertSame('55.6', $report['totals']['persen']);
    }

    public function test_pembulatan_qty_persen_null_dan_laba_kotor_negatif(): void
    {
        $admin = $this->admin();
        [$client, $contact] = $this->clientWithContact('Klinik Bulat');
        $sparepart = ExpenseCategory::factory()->create(['name' => 'sparepart']);

        $this->actingAs($admin)
            ->post('/dokumen', $this->invoicePayload($client, $contact, [
                'issued_on' => '2026-12-10',
                'due_on' => '2026-12-17',
                'work_completed_on' => '2026-12-10',
                'discount' => '0',
                'items' => [
                    [
                        'type' => 'jasa',
                        'description' => 'Titik pecahan',
                        'qty' => '1.5',
                        'unit' => 'titik',
                        'unit_price' => '33333',
                        'position' => 0,
                    ],
                    [
                        'type' => 'jasa',
                        'description' => 'Gratis',
                        'qty' => '1',
                        'unit' => 'unit',
                        'unit_price' => '0',
                        'position' => 1,
                    ],
                ],
            ]))
            ->assertRedirect();

        $rounded = Document::query()->latest('id')->firstOrFail();
        $margin = app(MarginReportService::class)->forDocument((int) $rounded->id);

        $this->assertSame(50000, $margin->items[0]->revenue);
        $this->assertSame(0, $margin->items[0]->cost);
        $this->assertSame(50000, $margin->items[0]->margin);
        $this->assertSame('100.0', $margin->items[0]->marginPercent);
        $this->assertFalse($margin->items[0]->hasCost);

        $this->assertSame(0, $margin->items[1]->revenue);
        $this->assertSame(0, $margin->items[1]->margin);
        $this->assertNull($margin->items[1]->marginPercent);
        $this->assertSame(50000, $margin->subtotal);
        $this->assertSame(50000, $margin->dasar);
        $this->assertSame(50000, $margin->labaKotor);
        $this->assertSame('100.0', $margin->persen);

        $expensive = $this->expense($sparepart, $client, 120000, 'Modul mahal');

        $this->actingAs($admin)
            ->post('/dokumen', $this->invoicePayload($client, $contact, [
                'issued_on' => '2026-12-11',
                'due_on' => '2026-12-18',
                'work_completed_on' => '2026-12-11',
                'discount' => '10000',
                'items' => [
                    [
                        'type' => 'sparepart',
                        'description' => 'Modul mahal',
                        'qty' => '1',
                        'unit' => 'pcs',
                        'unit_price' => '100000',
                        'position' => 0,
                        'expense_ids' => [$expensive->id],
                    ],
                ],
            ]))
            ->assertRedirect();

        $negative = Document::query()->latest('id')->firstOrFail();
        $loss = app(MarginReportService::class)->forDocument((int) $negative->id);

        $this->assertSame(100000, $loss->items[0]->revenue);
        $this->assertSame(120000, $loss->items[0]->cost);
        $this->assertSame(-20000, $loss->items[0]->margin);
        $this->assertSame('-20.0', $loss->items[0]->marginPercent);
        $this->assertSame(90000, $loss->dasar);
        $this->assertSame(120000, $loss->totalModal);
        $this->assertSame(-30000, $loss->labaKotor);
        $this->assertSame('-33.3', $loss->persen);
    }

    private function expense(ExpenseCategory $category, Client $client, int $amount, string $itemName): Expense
    {
        return Expense::factory()->create([
            'category_id' => $category->id,
            'client_id' => $client->id,
            'amount' => $amount,
            'item_name' => $itemName,
            'spent_on' => '2026-12-05',
        ]);
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    private function assertNoInternalKeys(array $payload): void
    {
        $forbidden = ['cost', 'margin', 'margin_percent', 'total_modal', 'laba_kotor', 'has_cost', 'dasar', 'persen'];

        $walk = function (array $node, string $path) use (&$walk, $forbidden): void {
            foreach ($node as $key => $value) {
                if (is_string($key)) {
                    $this->assertNotContains($key, $forbidden, "Kunci internal {$path}.{$key} tidak boleh ada.");
                }

                if (is_array($value)) {
                    $walk($value, $path.'.'.(string) $key);
                }
            }
        };

        $walk($payload, 'payload');
    }
}
