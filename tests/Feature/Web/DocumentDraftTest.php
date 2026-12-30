<?php

namespace Tests\Feature\Web;

use App\Enums\DocumentStatus;
use App\Enums\DocumentType;
use App\Models\Client;
use App\Models\Contact;
use App\Models\Document;
use App\Models\DocumentItem;
use App\Models\Schedule;
use App\Models\User;
use App\Services\Business\BusinessProfileService;
use App\Services\Documents\DocumentStateMachine;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class DocumentDraftTest extends TestCase
{
    use RefreshDatabase;

    public function test_admin_membuat_invoice_draft_tiga_item_dengan_total_server_dan_audit(): void
    {
        $this->withoutVite();
        $admin = $this->admin();
        [$client, $contact] = $this->clientWithContact('Klinik Sehat');

        $payload = $this->invoicePayload($client, $contact, [
            'total' => '1',
            'tax_percent' => '10',
            'items' => [
                ['type' => 'jasa', 'description' => 'Servis laptop', 'qty' => '1', 'unit' => 'unit', 'unit_price' => '225000'],
                ['type' => 'sparepart', 'description' => 'RAM 8GB', 'qty' => '1', 'unit' => 'pcs', 'unit_price' => '350000'],
                ['type' => 'jasa', 'description' => 'Konsultasi', 'qty' => '1', 'unit' => 'paket', 'unit_price' => '25000'],
            ],
        ]);

        $this->actingAs($admin)
            ->post('/dokumen', $payload)
            ->assertRedirect(route('documents.index', ['tab' => 'invoice']));

        $document = Document::query()->firstOrFail();
        $this->assertSame(DocumentType::Invoice, $document->type);
        $this->assertSame(DocumentStatus::Draft, $document->status);
        $this->assertNull($document->number);
        $this->assertSame(1, $document->version);
        $this->assertSame(25000, $document->discount);
        $this->assertSame(575000, $document->total);
        $this->assertSame('0', rtrim(rtrim((string) $document->tax_percent, '0'), '.') ?: '0');
        $this->assertSame('2026-12-25', $document->issued_on?->toDateString());
        $this->assertSame('2027-01-01', $document->due_on?->toDateString());
        $this->assertSame('2026-12-24', $document->work_completed_on?->toDateString());
        $this->assertNull($document->payment_terms);
        $this->assertNull($document->warranty);
        $this->assertSame('Bayar paling lambat 7 hari.', $document->notes);
        $this->assertSame($client->id, $document->client_id);
        $this->assertSame($contact->id, $document->contact_id);

        $this->assertSame(3, DocumentItem::query()->where('document_id', $document->id)->count());

        $this->assertSame(1, DB::table('entry_versions')->where('entry_type', 'document')->where('entry_id', $document->id)->count());
        $this->assertDatabaseHas('entry_versions', [
            'entry_type' => 'document',
            'entry_id' => $document->id,
            'version' => 1,
            'source' => 'admin',
        ]);

        $this->assertSame(1, DB::table('audit_logs')->where('entry_type', 'document')->where('entry_id', $document->id)->count());
        $this->assertDatabaseHas('audit_logs', [
            'actor' => 'admin@contoh.test',
            'action' => 'document.created',
            'entry_type' => 'document',
            'entry_id' => $document->id,
        ]);

        $this->actingAs($admin)
            ->get("/dokumen/{$document->id}/ubah")
            ->assertOk()
            ->assertInertia(function ($page) use ($document) {
                $page->component('Documents/Form');
                $props = $page->toArray()['props'];

                $this->assertSame($document->id, $props['document']['id']);
                $this->assertNull($props['document']['number']);
                $this->assertSame('Draft', $props['document']['display_number']);
                $this->assertSame('Draft', $props['document']['status']);
                $this->assertFalse($props['document']['locked']);
                $this->assertSame(1, $props['document']['version']);
                $this->assertSame(575000, $props['document']['total']);
                $this->assertSame(600000, $props['document']['totals']['subtotal']);
                $this->assertSame(25000, $props['document']['totals']['discount']);
                $this->assertSame(575000, $props['document']['totals']['total']);
                $this->assertCount(3, $props['document']['items']);
                $this->assertSame('1', $props['document']['items'][0]['qty']);
                $this->assertSame(225000, $props['document']['items'][0]['unit_price']);
            });

        $this->actingAs($admin)
            ->get('/dokumen')
            ->assertOk()
            ->assertInertia(function ($page) {
                $page->component('Documents/Index');
                $props = $page->toArray()['props'];

                $this->assertSame('invoice', $props['filters']['tab']);
                $this->assertSame(['penawaran' => 0, 'invoice' => 1, 'kwitansi' => 0], $props['counts']);
                $this->assertCount(1, $props['documents']['data']);
                $row = $props['documents']['data'][0];
                $this->assertNull($row['number']);
                $this->assertSame('Draft', $row['display_number']);
                $this->assertSame('Draft', $row['status']);
                $this->assertSame('Klinik Sehat', $row['client_name']);
                $this->assertSame(575000, $row['total']);
                $this->assertFalse($row['locked']);
                $this->assertArrayNotHasKey('items', $row);
            });
    }

    public function test_update_draft_menaikkan_versi_menolak_versi_lama_dan_hapus_draft(): void
    {
        $this->withoutVite();
        $admin = $this->admin();
        [$client, $contact] = $this->clientWithContact('Klinik Sehat');

        $this->actingAs($admin)
            ->post('/dokumen', $this->invoicePayload($client, $contact))
            ->assertRedirect();

        $document = Document::query()->firstOrFail();

        $updatePayload = $this->invoicePayload($client, $contact, [
            'version' => 1,
            'subject' => 'Perbaikan jaringan',
            'discount' => '0',
            'items' => [
                ['type' => 'jasa', 'description' => 'Perbaikan jaringan', 'qty' => '1', 'unit' => 'unit', 'unit_price' => '100000'],
                ['type' => 'material', 'description' => 'Kabel LAN', 'qty' => '2', 'unit' => 'meter', 'unit_price' => '15000'],
            ],
        ]);

        $this->actingAs($admin)
            ->put("/dokumen/{$document->id}", $updatePayload)
            ->assertRedirect(route('documents.index', ['tab' => 'invoice']));

        $document->refresh();
        $this->assertSame(2, $document->version);
        $this->assertSame('Perbaikan jaringan', $document->subject);
        $this->assertSame(130000, $document->total);
        $this->assertSame(2, DocumentItem::query()->where('document_id', $document->id)->count());
        $this->assertSame(2, DB::table('entry_versions')->where('entry_type', 'document')->where('entry_id', $document->id)->count());
        $this->assertDatabaseHas('entry_versions', [
            'entry_type' => 'document',
            'entry_id' => $document->id,
            'version' => 2,
            'source' => 'admin',
        ]);
        $this->assertSame(2, DB::table('audit_logs')->where('entry_type', 'document')->where('entry_id', $document->id)->count());
        $this->assertDatabaseHas('audit_logs', [
            'action' => 'document.updated',
            'entry_type' => 'document',
            'entry_id' => $document->id,
        ]);

        $stale = $this->invoicePayload($client, $contact, [
            'version' => 1,
            'subject' => 'Perubahan basi',
            'discount' => '0',
            'items' => [
                ['type' => 'jasa', 'description' => 'Tidak boleh tersimpan', 'qty' => '1', 'unit' => 'unit', 'unit_price' => '50000'],
            ],
        ]);

        $this->actingAs($admin)
            ->put("/dokumen/{$document->id}", $stale)
            ->assertStatus(409)
            ->assertSessionHasErrors('version');

        $document->refresh();
        $this->assertSame(2, $document->version);
        $this->assertSame('Perbaikan jaringan', $document->subject);
        $this->assertSame(130000, $document->total);
        $this->assertSame(2, DB::table('entry_versions')->where('entry_type', 'document')->where('entry_id', $document->id)->count());
        $this->assertSame(2, DB::table('audit_logs')->where('entry_type', 'document')->where('entry_id', $document->id)->count());

        $this->actingAs($admin)
            ->delete("/dokumen/{$document->id}")
            ->assertRedirect(route('documents.index', ['tab' => 'invoice']));

        $this->assertDatabaseMissing('documents', ['id' => $document->id]);
        $this->assertSame(0, DocumentItem::query()->where('document_id', $document->id)->count());
        $this->assertDatabaseHas('audit_logs', [
            'action' => 'document.deleted',
            'entry_type' => 'document',
            'entry_id' => $document->id,
        ]);
    }

    public function test_convert_penawaran_menjadi_invoice_menyalin_item_dan_menghitung_ulang(): void
    {
        $this->withoutVite();
        $admin = $this->admin();

        foreach (['Terkirim', 'Disetujui'] as $index => $status) {
            [$client, $contact] = $this->clientWithContact('Klien '.$status, ['default_due_days' => null]);
            $schedule = Schedule::factory()->create([
                'client_id' => $client->id,
                'contact_id' => $contact->id,
                'location' => 'Lokasi Penawaran',
                'completed_on' => '2026-12-20',
            ]);

            $quote = Document::factory()->quote()->create([
                'number' => null,
                'client_id' => $client->id,
                'contact_id' => $contact->id,
                'schedule_id' => $schedule->id,
                'subject' => 'Instalasi jaringan',
                'job_location' => 'Lokasi Penawaran',
                'issued_on' => '2026-12-20',
                'due_on' => null,
                'discount' => 10000,
                'tax_percent' => 0,
                'total' => 40000,
                'status' => 'Draft',
                'version' => 1,
                'work_completed_on' => null,
                'valid_until' => '2027-01-03',
                'estimated_days' => '2 hari',
                'payment_terms' => 'DP 50%',
                'warranty' => 'Garansi 30 hari',
                'notes' => 'Catatan penawaran',
            ]);

            DocumentItem::factory()->create([
                'document_id' => $quote->id,
                'type' => 'jasa',
                'description' => 'Instalasi kabel',
                'qty' => '1.5',
                'unit' => 'unit',
                'unit_price' => 20000,
                'position' => 0,
            ]);
            DocumentItem::factory()->create([
                'document_id' => $quote->id,
                'type' => 'material',
                'description' => 'Konektor RJ45',
                'qty' => '2',
                'unit' => 'pcs',
                'unit_price' => 5000,
                'position' => 1,
            ]);

            $number = $this->finalizeQuote($quote, 'SP-00'.($index + 1).'/VC/XII/2026');

            if ($status === 'Disetujui') {
                app(DocumentStateMachine::class)->transition($quote->id, 'Disetujui', 'admin@contoh.test', 'Klien setuju');
            }

            $quote->refresh();
            $quoteBefore = [
                'status' => $quote->status?->value,
                'number' => $quote->number,
                'version' => $quote->version,
                'total' => $quote->total,
                'discount' => $quote->discount,
            ];
            $quoteItemsBefore = DB::table('document_items')
                ->where('document_id', $quote->id)
                ->orderBy('position')
                ->get()
                ->map(static fn ($row): array => [
                    'type' => (string) $row->type,
                    'description' => (string) $row->description,
                    'qty' => (string) $row->qty,
                    'unit' => $row->unit,
                    'unit_price' => (string) $row->unit_price,
                    'position' => (int) $row->position,
                ])
                ->all();

            $expectedIssuedOn = CarbonImmutable::now('Asia/Jakarta')->startOfDay()->toDateString();
            $expectedDueOn = CarbonImmutable::now('Asia/Jakarta')->startOfDay()->addDays(7)->toDateString();

            $this->actingAs($admin)
                ->post("/dokumen/{$quote->id}/jadikan-invoice")
                ->assertRedirect();

            $invoice = Document::query()
                ->where('source_quote_id', $quote->id)
                ->firstOrFail();

            $this->assertSame(DocumentType::Invoice, $invoice->type);
            $this->assertSame(DocumentStatus::Draft, $invoice->status);
            $this->assertNull($invoice->number);
            $this->assertSame(1, $invoice->version);
            $this->assertSame($quote->id, $invoice->source_quote_id);
            $this->assertSame($client->id, $invoice->client_id);
            $this->assertSame($contact->id, $invoice->contact_id);
            $this->assertSame($schedule->id, $invoice->schedule_id);
            $this->assertSame('Instalasi jaringan', $invoice->subject);
            $this->assertSame('Lokasi Penawaran', $invoice->job_location);
            $this->assertSame('Catatan penawaran', $invoice->notes);
            $this->assertSame('DP 50%', $invoice->payment_terms);
            $this->assertSame('Garansi 30 hari', $invoice->warranty);
            $this->assertSame(10000, $invoice->discount);
            $this->assertSame(30000, $invoice->total);
            $this->assertSame($expectedIssuedOn, $invoice->issued_on?->toDateString());
            $this->assertSame($expectedDueOn, $invoice->due_on?->toDateString());
            $this->assertNull($invoice->valid_until);
            $this->assertNull($invoice->estimated_days);
            $this->assertNull($invoice->work_completed_on);

            $invoiceItems = DB::table('document_items')
                ->where('document_id', $invoice->id)
                ->orderBy('position')
                ->get()
                ->map(static fn ($row): array => [
                    'type' => (string) $row->type,
                    'description' => (string) $row->description,
                    'qty' => (string) $row->qty,
                    'unit' => $row->unit,
                    'unit_price' => (string) $row->unit_price,
                    'position' => (int) $row->position,
                ])
                ->all();

            $this->assertSame($quoteItemsBefore, $invoiceItems);

            $quote->refresh();
            $this->assertSame($quoteBefore['status'], $quote->status?->value);
            $this->assertSame($quoteBefore['number'], $quote->number);
            $this->assertSame($quoteBefore['version'], $quote->version);
            $this->assertSame($quoteBefore['total'], $quote->total);
            $this->assertSame($quoteBefore['discount'], $quote->discount);
            $this->assertSame($number, $quote->number);

            $quoteItemsAfter = DB::table('document_items')
                ->where('document_id', $quote->id)
                ->orderBy('position')
                ->get()
                ->map(static fn ($row): array => [
                    'type' => (string) $row->type,
                    'description' => (string) $row->description,
                    'qty' => (string) $row->qty,
                    'unit' => $row->unit,
                    'unit_price' => (string) $row->unit_price,
                    'position' => (int) $row->position,
                ])
                ->all();

            $this->assertSame($quoteItemsBefore, $quoteItemsAfter);

            $this->assertDatabaseHas('audit_logs', [
                'action' => 'quote_converted',
                'entry_type' => 'document',
                'entry_id' => $invoice->id,
            ]);
            $this->assertSame(1, DB::table('entry_versions')->where('entry_type', 'document')->where('entry_id', $invoice->id)->count());
        }
    }

    public function test_konversi_ditolak_untuk_dokumen_bukan_penawaran_atau_penawaran_tertutup(): void
    {
        $this->withoutVite();
        $admin = $this->admin();
        [$client, $contact] = $this->clientWithContact('Klien Uji');

        $invoice = Document::factory()->create([
            'client_id' => $client->id,
            'contact_id' => $contact->id,
            'issued_on' => '2026-12-25',
            'due_on' => '2027-01-01',
        ]);

        $this->actingAs($admin)
            ->post("/dokumen/{$invoice->id}/jadikan-invoice")
            ->assertSessionHasErrors('document');

        foreach (['Ditolak', 'Kedaluwarsa'] as $index => $target) {
            $quote = Document::factory()->quote()->create([
                'client_id' => $client->id,
                'contact_id' => $contact->id,
                'issued_on' => '2026-12-20',
                'valid_until' => '2027-01-03',
            ]);

            $this->finalizeQuote($quote, 'SP-00'.($index + 1).'/VC/XII/2026');
            app(DocumentStateMachine::class)->transition($quote->id, $target, 'admin@contoh.test', 'Alasan uji');

            $before = Document::query()->count();

            $this->actingAs($admin)
                ->post("/dokumen/{$quote->id}/jadikan-invoice")
                ->assertSessionHasErrors('document');

            $this->assertSame($before, Document::query()->count());
        }
    }

    public function test_validasi_dokumen_dan_akses_non_admin(): void
    {
        $this->withoutVite();
        $admin = $this->admin();
        [$client, $contact] = $this->clientWithContact('Klien Validasi');
        [$otherClient, $otherContact] = $this->clientWithContact('Klien Lain');
        $otherSchedule = Schedule::factory()->create(['client_id' => $otherClient->id]);
        $archived = Client::factory()->create(['archived_at' => now()]);
        $archivedContact = Contact::factory()->create();
        $archived->contacts()->attach($archivedContact);

        $base = $this->invoicePayload($client, $contact);

        $this->actingAs($admin)
            ->post('/dokumen', array_merge($base, ['items' => []]))
            ->assertSessionHasErrors('items');

        $this->actingAs($admin)
            ->post('/dokumen', array_merge($base, ['discount' => '700000']))
            ->assertSessionHasErrors('discount');

        $this->actingAs($admin)
            ->post('/dokumen', array_merge($base, ['work_completed_on' => '']))
            ->assertSessionHasErrors('work_completed_on');

        $this->actingAs($admin)
            ->post('/dokumen', array_merge($base, ['due_on' => '2026-12-24']))
            ->assertSessionHasErrors('due_on');

        $this->actingAs($admin)
            ->post('/dokumen', array_merge($base, [
                'type' => 'quote',
                'due_on' => null,
                'work_completed_on' => null,
                'valid_until' => '2026-12-24',
            ]))
            ->assertSessionHasErrors('valid_until');

        $this->actingAs($admin)
            ->post('/dokumen', array_merge($base, ['contact_id' => $otherContact->id]))
            ->assertSessionHasErrors('contact_id');

        $this->actingAs($admin)
            ->post('/dokumen', array_merge($base, ['schedule_id' => $otherSchedule->id]))
            ->assertSessionHasErrors('schedule_id');

        $this->actingAs($admin)
            ->post('/dokumen', array_merge($base, [
                'client_id' => $archived->id,
                'contact_id' => $archivedContact->id,
            ]))
            ->assertSessionHasErrors('client_id');

        $this->actingAs($admin)
            ->post('/dokumen', array_merge($base, [
                'items' => [
                    ['type' => 'jasa', 'description' => 'Qty nol', 'qty' => '0', 'unit' => 'unit', 'unit_price' => '1000'],
                ],
            ]))
            ->assertSessionHasErrors('items.0.qty');

        $this->actingAs($admin)
            ->post('/dokumen', array_merge($base, [
                'items' => [
                    ['type' => 'jasa', 'description' => 'Qty desimal', 'qty' => '1.2345', 'unit' => 'unit', 'unit_price' => '1000'],
                ],
            ]))
            ->assertSessionHasErrors('items.0.qty');

        $this->actingAs($admin)
            ->post('/dokumen', array_merge($base, [
                'items' => [
                    ['type' => 'jasa', 'description' => 'Harga negatif', 'qty' => '1', 'unit' => 'unit', 'unit_price' => '-1'],
                ],
            ]))
            ->assertSessionHasErrors('items.0.unit_price');

        $this->assertSame(0, Document::query()->count());

        $draft = Document::factory()->create([
            'client_id' => $client->id,
            'contact_id' => $contact->id,
            'issued_on' => '2026-12-25',
            'due_on' => '2027-01-01',
        ]);

        $developer = $this->developer();
        $this->actingAs($developer)->get('/dokumen')->assertForbidden();
        $this->actingAs($developer)->get('/dokumen/baru')->assertForbidden();
        $this->actingAs($developer)->post('/dokumen', $base)->assertForbidden();
        $this->actingAs($developer)->get("/dokumen/{$draft->id}/ubah")->assertForbidden();
        $this->actingAs($developer)->put("/dokumen/{$draft->id}", array_merge($base, ['version' => 1]))->assertForbidden();
        $this->actingAs($developer)->delete("/dokumen/{$draft->id}")->assertForbidden();
        $this->actingAs($developer)->post("/dokumen/{$draft->id}/jadikan-invoice")->assertForbidden();

        auth()->logout();
        $this->get('/dokumen')->assertRedirect();
    }

    public function test_default_tanggal_jatuh_tempo_masa_berlaku_dan_catatan_mengikuti_klien_pengaturan_dan_profil(): void
    {
        $this->withoutVite();
        $admin = $this->admin();
        [$client, $contact] = $this->clientWithContact('Klien Default', ['default_due_days' => 10]);
        [$clientTanpaDefault, $contactTanpaDefault] = $this->clientWithContact('Klien Tanpa Default', ['default_due_days' => null]);

        app(BusinessProfileService::class)->update([
            'default_payment_terms' => 'Transfer ke rekening usaha.',
            'default_warranty' => 'Garansi 14 hari.',
        ], 'admin@contoh.test');

        $today = CarbonImmutable::now('Asia/Jakarta')->startOfDay();
        $schedule = Schedule::factory()->create([
            'client_id' => $client->id,
            'completed_on' => $today->toDateString(),
        ]);

        $quotePayload = [
            'type' => 'quote',
            'client_id' => $client->id,
            'contact_id' => $contact->id,
            'schedule_id' => null,
            'subject' => 'Penawaran default',
            'job_location' => '',
            'issued_on' => '',
            'valid_until' => '',
            'estimated_days' => '3 hari',
            'discount' => '',
            'items' => [
                ['type' => 'jasa', 'description' => 'Servis', 'qty' => '1', 'unit' => 'unit', 'unit_price' => '100000'],
            ],
        ];

        $this->actingAs($admin)->post('/dokumen', $quotePayload)->assertRedirect();

        $quote = Document::query()->where('type', 'quote')->firstOrFail();
        $this->assertSame($today->toDateString(), $quote->issued_on?->toDateString());
        $this->assertSame($today->addDays(14)->toDateString(), $quote->valid_until?->toDateString());
        $this->assertNull($quote->due_on);
        $this->assertNull($quote->work_completed_on);
        $this->assertSame('Transfer ke rekening usaha.', $quote->payment_terms);
        $this->assertSame('Garansi 14 hari.', $quote->warranty);
        $this->assertSame('Transfer ke rekening usaha.', $quote->notes);

        $invoicePayload = [
            'type' => 'invoice',
            'client_id' => $client->id,
            'contact_id' => $contact->id,
            'schedule_id' => $schedule->id,
            'subject' => 'Invoice default klien',
            'issued_on' => '',
            'due_on' => '',
            'work_completed_on' => '',
            'discount' => '',
            'items' => [
                ['type' => 'jasa', 'description' => 'Perbaikan', 'qty' => '1', 'unit' => 'unit', 'unit_price' => '100000'],
            ],
        ];

        $this->actingAs($admin)->post('/dokumen', $invoicePayload)->assertRedirect();

        $invoice = Document::query()->where('type', 'invoice')->firstOrFail();
        $this->assertSame($today->toDateString(), $invoice->issued_on?->toDateString());
        $this->assertSame($today->addDays(10)->toDateString(), $invoice->due_on?->toDateString());
        $this->assertSame($today->toDateString(), $invoice->work_completed_on?->toDateString());
        $this->assertNull($invoice->valid_until);
        $this->assertNull($invoice->payment_terms);
        $this->assertNull($invoice->warranty);
        $this->assertSame('Transfer ke rekening usaha.', $invoice->notes);

        $this->actingAs($admin)->post('/dokumen', array_merge($invoicePayload, [
            'client_id' => $clientTanpaDefault->id,
            'contact_id' => $contactTanpaDefault->id,
            'schedule_id' => null,
            'work_completed_on' => $today->toDateString(),
        ]))->assertRedirect();

        $invoiceTanpaDefault = Document::query()
            ->where('type', 'invoice')
            ->where('client_id', $clientTanpaDefault->id)
            ->firstOrFail();
        $this->assertSame($today->addDays(7)->toDateString(), $invoiceTanpaDefault->due_on?->toDateString());

        $this->actingAs($admin)
            ->get('/dokumen/baru?type=invoice')
            ->assertOk()
            ->assertInertia(function ($page) use ($today) {
                $page->component('Documents/Form');
                $props = $page->toArray()['props'];

                $this->assertSame($today->toDateString(), $props['defaults']['issued_on']);
                $this->assertSame(7, $props['defaults']['due_days']);
                $this->assertSame(14, $props['defaults']['valid_days']);
                $this->assertSame('Transfer ke rekening usaha.', $props['defaults']['notes']);
                $this->assertSame('Garansi 14 hari.', $props['defaults']['warranty']);
                $this->assertSame(['unit', 'titik', 'pasang', 'paket', 'pcs'], $props['unitSuggestions']);
            });
    }

    public function test_daftar_dokumen_filter_tab_pencarian_dan_saran_item(): void
    {
        $this->withoutVite();
        $admin = $this->admin();
        [$clientA, $contactA] = $this->clientWithContact('Klinik Alfa');
        [$clientB, $contactB] = $this->clientWithContact('Klinik Beta');

        $invoiceA = Document::factory()->create([
            'type' => 'invoice',
            'client_id' => $clientA->id,
            'contact_id' => $contactA->id,
            'subject' => 'Servis AC',
            'issued_on' => '2026-12-20',
            'due_on' => '2026-12-27',
        ]);
        $invoiceB = Document::factory()->create([
            'type' => 'invoice',
            'client_id' => $clientB->id,
            'contact_id' => $contactB->id,
            'subject' => 'Instalasi jaringan',
            'issued_on' => '2026-12-24',
            'due_on' => '2026-12-31',
        ]);
        Document::factory()->quote()->create([
            'client_id' => $clientA->id,
            'contact_id' => $contactA->id,
            'subject' => 'Penawaran router',
            'issued_on' => '2026-12-21',
            'valid_until' => '2027-01-04',
        ]);

        for ($i = 1; $i <= 25; $i++) {
            DocumentItem::factory()->create([
                'document_id' => $invoiceA->id,
                'description' => sprintf('Uraian saran %02d', $i),
                'qty' => '1',
                'unit_price' => 1000,
                'position' => $i,
            ]);
        }

        $this->actingAs($admin)
            ->get('/dokumen?tab=invoice&search=servis')
            ->assertOk()
            ->assertInertia(function ($page) use ($invoiceA) {
                $page->component('Documents/Index');
                $props = $page->toArray()['props'];

                $this->assertSame('invoice', $props['filters']['tab']);
                $this->assertSame('servis', $props['filters']['search']);
                $this->assertSame(['penawaran' => 1, 'invoice' => 2, 'kwitansi' => 0], $props['counts']);
                $this->assertCount(1, $props['documents']['data']);
                $this->assertSame($invoiceA->id, $props['documents']['data'][0]['id']);
                $this->assertTrue($props['canCreate']);
            });

        $this->actingAs($admin)
            ->get('/dokumen?tab=invoice&search=alfa')
            ->assertOk()
            ->assertInertia(function ($page) use ($invoiceA) {
                $data = $page->toArray()['props']['documents']['data'];
                $this->assertCount(1, $data);
                $this->assertSame($invoiceA->id, $data[0]['id']);
            });

        $this->actingAs($admin)
            ->get('/dokumen?tab=invoice&from=2026-12-22&to=2026-12-31')
            ->assertOk()
            ->assertInertia(function ($page) use ($invoiceB) {
                $data = $page->toArray()['props']['documents']['data'];
                $this->assertCount(1, $data);
                $this->assertSame($invoiceB->id, $data[0]['id']);
            });

        $this->actingAs($admin)
            ->get('/dokumen?tab=invoice&status=Terkirim')
            ->assertOk()
            ->assertInertia(function ($page) {
                $props = $page->toArray()['props'];
                $this->assertSame('Terkirim', $props['filters']['status']);
                $this->assertCount(0, $props['documents']['data']);
            });

        $this->actingAs($admin)
            ->get('/dokumen?tab=invoice&status=Entah')
            ->assertOk()
            ->assertInertia(function ($page) {
                $props = $page->toArray()['props'];
                $this->assertSame('semua', $props['filters']['status']);
                $this->assertCount(2, $props['documents']['data']);
            });

        $this->actingAs($admin)
            ->get('/dokumen?tab=tidak-ada')
            ->assertOk()
            ->assertInertia(function ($page) {
                $this->assertSame('invoice', $page->toArray()['props']['filters']['tab']);
            });

        $this->actingAs($admin)
            ->get('/dokumen?tab=penawaran')
            ->assertOk()
            ->assertInertia(function ($page) {
                $props = $page->toArray()['props'];
                $this->assertSame(['Draft', 'Terkirim', 'Disetujui', 'Ditolak', 'Kedaluwarsa'], $props['statusOptions']);
                $this->assertCount(1, $props['documents']['data']);
                $this->assertSame('Penawaran router', $props['documents']['data'][0]['subject']);
            });

        $this->actingAs($admin)
            ->get('/dokumen?tab=kwitansi')
            ->assertOk()
            ->assertInertia(function ($page) {
                $props = $page->toArray()['props'];
                $this->assertCount(0, $props['documents']['data']);
                // T-050: tab kwitansi dapat membuat kwitansi langsung.
                $this->assertTrue($props['canCreate']);
            });

        $this->actingAs($admin)
            ->get('/dokumen/baru')
            ->assertOk()
            ->assertInertia(function ($page) {
                $suggestions = $page->toArray()['props']['itemSuggestions'];

                $this->assertCount(20, $suggestions);
                $this->assertSame(array_values(array_unique($suggestions)), $suggestions);
                $this->assertSame('Uraian saran 01', $suggestions[0]);
                $this->assertSame('Uraian saran 20', $suggestions[19]);
            });
    }

    /**
     * @return array{0: Client, 1: Contact}
     */
    private function clientWithContact(string $name, array $clientAttributes = []): array
    {
        $client = Client::factory()->create(array_merge(['name' => $name], $clientAttributes));
        $contact = Contact::factory()->create(['name' => 'Budi']);
        $client->contacts()->attach($contact);

        return [$client, $contact];
    }

    /**
     * @param  array<string, mixed>  $overrides
     * @return array<string, mixed>
     */
    private function invoicePayload(Client $client, Contact $contact, array $overrides = []): array
    {
        return array_merge([
            'type' => 'invoice',
            'client_id' => $client->id,
            'contact_id' => $contact->id,
            'schedule_id' => null,
            'subject' => 'Servis komputer',
            'job_location' => 'Jl. Melati 1',
            'issued_on' => '2026-12-25',
            'due_on' => '2027-01-01',
            'work_completed_on' => '2026-12-24',
            'valid_until' => null,
            'estimated_days' => null,
            'payment_terms' => null,
            'warranty' => null,
            'notes' => 'Bayar paling lambat 7 hari.',
            'discount' => '25000',
            'items' => [
                ['type' => 'jasa', 'description' => 'Servis laptop', 'qty' => '1', 'unit' => 'unit', 'unit_price' => '225000'],
                ['type' => 'sparepart', 'description' => 'RAM 8GB', 'qty' => '1', 'unit' => 'pcs', 'unit_price' => '350000'],
                ['type' => 'jasa', 'description' => 'Konsultasi', 'qty' => '1', 'unit' => 'paket', 'unit_price' => '25000'],
            ],
        ], $overrides);
    }

    private function finalizeQuote(Document $quote, string $number): string
    {
        return DB::transaction(function () use ($quote, $number): string {
            $allocated = (string) DB::selectOne(
                'SELECT public.fn_document_allocate_number(?, ?) AS number',
                [$quote->id, 'admin@contoh.test'],
            )->number;

            $this->assertSame($number, $allocated);

            DB::select(
                'SELECT public.fn_document_finalize(?, ?, CAST(? AS jsonb), ?, ?)',
                [$quote->id, $allocated, json_encode(['snapshot' => true], JSON_THROW_ON_ERROR), null, 'admin@contoh.test'],
            );

            return $allocated;
        });
    }

    private function admin(): User
    {
        return User::query()->create([
            'name' => 'Admin Uji',
            'email' => 'admin@contoh.test',
            'role' => 'admin',
        ]);
    }

    private function developer(): User
    {
        return User::query()->create([
            'name' => 'Developer Uji',
            'email' => 'developer@contoh.test',
            'role' => 'developer',
        ]);
    }
}
