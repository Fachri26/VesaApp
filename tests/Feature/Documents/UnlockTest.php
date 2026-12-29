<?php

namespace Tests\Feature\Documents;

use App\Enums\ConflictKind;
use App\Enums\DocumentStatus;
use App\Exceptions\Documents\DocumentLockedException;
use App\Models\Client;
use App\Models\Contact;
use App\Models\Document;
use App\Models\User;
use App\Services\Conflicts\ConflictCaseService;
use App\Services\Documents\DocumentDraftService;
use App\Services\Documents\DocumentFinalizer;
use App\Services\Documents\DocumentUnlockService;
use App\Services\Documents\Pdf\DocumentPdfRenderer;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Storage;
use RuntimeException;
use Tests\TestCase;

class UnlockTest extends TestCase
{
    use DatabaseMigrations;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        Storage::fake('private');
        $this->bindRenderer();
    }

    public function test_buka_kunci_sunting_item_finalkan_ulang_membuat_versi_baru_dengan_nomor_sama(): void
    {
        $admin = $this->admin();
        [$client, $contact] = $this->clientWithContact('Klinik Sehat');
        $invoice = $this->createInvoiceDraft($admin, $client, $contact);

        $this->actingAs($admin)->post("/dokumen/{$invoice->id}/finalkan")
            ->assertRedirect("/dokumen/{$invoice->id}");

        $invoice->refresh();
        $this->assertSame('001/VC/XII/2026', $invoice->number);
        $this->assertSame('Terkirim', $invoice->status?->value);
        $this->assertSame(2, $invoice->version);

        $oldPath = "documents/final/{$invoice->id}/v2.pdf";
        $oldBytes = Storage::disk('private')->get($oldPath);
        $this->assertIsString($oldBytes);

        // Tanpa buka kunci: sunting lewat aplikasi dan UPDATE nominal langsung ditolak.
        $lockedItems = $this->itemsPayload($invoice);
        $this->actingAs($admin)
            ->from("/dokumen/{$invoice->id}/ubah")
            ->put("/dokumen/{$invoice->id}", $this->updatePayload($invoice, $lockedItems, ['version' => 2]))
            ->assertRedirect("/dokumen/{$invoice->id}/ubah")
            ->assertSessionHasErrors('document');

        $this->assertSame(575_000, (int) $invoice->fresh()?->total);

        try {
            DB::transaction(function () use ($invoice): void {
                DB::table('documents')->where('id', $invoice->id)->update(['total' => 500_000]);
            });
            $this->fail('UPDATE nominal tanpa buka kunci seharusnya ditolak trigger.');
        } catch (QueryException $exception) {
            $this->assertStringContainsString('DOCUMENT_LOCKED', $exception->getMessage());
        }

        $this->assertSame(575_000, (int) $invoice->fresh()?->total);

        $this->actingAs($admin)
            ->get("/dokumen/{$invoice->id}")
            ->assertOk()
            ->assertInertia(function ($page) use ($invoice) {
                $props = $page->toArray()['props'];
                $this->assertTrue($props['document']['locked']);
                $this->assertFalse($props['document']['can_edit']);
                $this->assertTrue($props['document']['can_unlock']);
                $this->assertTrue($props['document']['can_replace']);
                $this->assertSame("/dokumen/{$invoice->id}/versi/2/pdf", $props['versions'][0]['download_url']);
                $this->assertNull($props['versions'][1]['download_url']);
            });

        $reason = 'Koreksi harga jasa setelah pengecekan ulang';
        $unlock = $this->actingAs($admin)->post("/dokumen/{$invoice->id}/buka-kunci", ['reason' => $reason]);
        $unlock->assertRedirect("/dokumen/{$invoice->id}");
        $unlock->assertSessionHas('status', 'Kunci dokumen dibuka.');

        $invoice->refresh();
        $this->assertNotNull($invoice->unlocked_at);
        $this->assertSame('admin@contoh.test', $invoice->unlocked_by);
        $this->assertSame(3, $invoice->version);
        $this->assertSame('Terkirim', $invoice->status?->value);
        $this->assertSame('001/VC/XII/2026', $invoice->number);
        $this->assertSame(1, DB::table('document_snapshots')->where('document_id', $invoice->id)->count());

        $unlockedAudit = DB::table('audit_logs')
            ->where('entry_type', 'document')
            ->where('entry_id', $invoice->id)
            ->where('action', 'unlocked')
            ->first();
        $this->assertNotNull($unlockedAudit);
        $unlockedChanges = json_decode((string) $unlockedAudit->changes, true, 512, JSON_THROW_ON_ERROR);
        $this->assertSame($reason, $unlockedChanges['reason']);
        $this->assertSame('admin@contoh.test', $unlockedChanges['unlocked_by']);
        $this->assertSame(3, $unlockedChanges['version']);
        $this->assertTrue(DB::table('entry_versions')
            ->where('entry_type', 'document')
            ->where('entry_id', $invoice->id)
            ->where('version', 3)
            ->exists());

        $this->actingAs($admin)
            ->get("/dokumen/{$invoice->id}")
            ->assertOk()
            ->assertInertia(function ($page) use ($invoice) {
                $props = $page->toArray()['props'];
                $this->assertFalse($props['document']['locked']);
                $this->assertTrue($props['document']['is_unlocked']);
                $this->assertTrue($props['document']['can_edit']);
                $this->assertTrue($props['document']['can_finalize']);
                $this->assertFalse($props['document']['can_unlock']);
                $this->assertFalse($props['document']['can_replace']);
                $this->assertSame('admin@contoh.test', $props['document']['unlocked_by']);
                $this->assertNotNull($props['document']['unlocked_at']);
                $this->assertSame(3, $props['versions'][0]['version']);
                $this->assertSame('Kunci dibuka', $props['versions'][0]['label']);
                $this->assertNull($props['versions'][0]['download_url']);
                $this->assertSame(2, $props['versions'][1]['version']);
                $this->assertSame('Difinalkan', $props['versions'][1]['label']);
                $this->assertSame("/dokumen/{$invoice->id}/versi/2/pdf", $props['versions'][1]['download_url']);
            });

        $items = $this->itemsPayload($invoice);
        $items[0]['unit_price'] = '325000';

        $update = $this->actingAs($admin)
            ->put("/dokumen/{$invoice->id}", $this->updatePayload($invoice, $items, ['version' => 3]));
        $update->assertRedirect("/dokumen/{$invoice->id}/ubah");
        $update->assertSessionHas('status', 'Perubahan dokumen tersimpan. Finalkan ulang untuk mengunci kembali.');

        $invoice->refresh();
        $this->assertSame(4, $invoice->version);
        $this->assertSame(675_000, (int) $invoice->total);
        $this->assertSame('Terkirim', $invoice->status?->value);
        $this->assertSame('001/VC/XII/2026', $invoice->number);
        $this->assertNotNull($invoice->unlocked_at);
        $this->assertSame(1, DB::table('document_snapshots')->where('document_id', $invoice->id)->count());
        $this->assertTrue(DB::table('entry_versions')
            ->where('entry_type', 'document')
            ->where('entry_id', $invoice->id)
            ->where('version', 4)
            ->exists());
        $updatedAudit = DB::table('audit_logs')
            ->where('entry_type', 'document')
            ->where('entry_id', $invoice->id)
            ->where('action', 'document.updated')
            ->first();
        $this->assertNotNull($updatedAudit);
        $updatedChanges = json_decode((string) $updatedAudit->changes, true, 512, JSON_THROW_ON_ERROR);
        $this->assertSame(675_000, $updatedChanges['total']['to']);

        $refinalize = $this->actingAs($admin)->post("/dokumen/{$invoice->id}/finalkan");
        $refinalize->assertRedirect("/dokumen/{$invoice->id}");
        $refinalize->assertSessionHas('status', 'Dokumen berhasil difinalkan.');

        $invoice->refresh();
        $this->assertSame(5, $invoice->version);
        $this->assertSame('Terkirim', $invoice->status?->value);
        $this->assertSame('001/VC/XII/2026', $invoice->number);
        $this->assertNull($invoice->unlocked_at);
        $this->assertNull($invoice->unlocked_by);

        $snapshots = DB::table('document_snapshots')->where('document_id', $invoice->id)->orderBy('version')->get();
        $this->assertCount(2, $snapshots);
        $this->assertSame([2, 5], $snapshots->pluck('version')->map(static fn ($v): int => (int) $v)->all());
        $newPath = "documents/final/{$invoice->id}/v5.pdf";
        $this->assertSame($newPath, $snapshots->last()->pdf_path);
        $this->assertSame($oldPath, $snapshots->first()->pdf_path);

        $newData = json_decode((string) $snapshots->last()->data, true, 512, JSON_THROW_ON_ERROR);
        $this->assertSame('001/VC/XII/2026', $newData['document']['number']);
        $this->assertSame('Terkirim', $newData['document']['status']);
        $this->assertSame(675_000, $newData['totals']['total']);
        $this->assertSame(325_000, $newData['items'][0]['unit_price']);

        $newBytes = Storage::disk('private')->get($newPath);
        $this->assertIsString($newBytes);
        $this->assertNotSame($oldBytes, $newBytes);
        $this->assertSame($oldBytes, Storage::disk('private')->get($oldPath));

        $this->assertSame(1, DB::table('audit_logs')->where('entry_type', 'document')->where('entry_id', $invoice->id)->where('action', 'finalized')->count());
        $refinalized = DB::table('audit_logs')
            ->where('entry_type', 'document')
            ->where('entry_id', $invoice->id)
            ->where('action', 'refinalized')
            ->first();
        $this->assertNotNull($refinalized);
        $refChanges = json_decode((string) $refinalized->changes, true, 512, JSON_THROW_ON_ERROR);
        $this->assertSame('001/VC/XII/2026', $refChanges['number']);
        $this->assertSame(5, $refChanges['version']);
        $this->assertSame('Terkirim', $refChanges['status']['from']);
        $this->assertSame('Terkirim', $refChanges['status']['to']);
        $this->assertArrayHasKey('totals', $refChanges['diff']);
        $this->assertArrayHasKey('document', $refChanges['diff']);

        $latestPdf = $this->actingAs($admin)->get("/dokumen/{$invoice->id}/pdf");
        $latestPdf->assertOk();
        $this->assertSame($newBytes, $latestPdf->streamedContent());

        $oldVersionPdf = $this->actingAs($admin)->get("/dokumen/{$invoice->id}/versi/2/pdf");
        $oldVersionPdf->assertOk();
        $this->assertSame('application/pdf', $oldVersionPdf->headers->get('Content-Type'));
        $cacheControl = (string) $oldVersionPdf->headers->get('Cache-Control');
        $this->assertStringContainsString('private', $cacheControl);
        $this->assertStringContainsString('no-store', $cacheControl);
        $this->assertSame($oldBytes, $oldVersionPdf->streamedContent());

        $newVersionPdf = $this->actingAs($admin)->get("/dokumen/{$invoice->id}/versi/5/pdf");
        $newVersionPdf->assertOk();
        $this->assertSame($newBytes, $newVersionPdf->streamedContent());

        $this->actingAs($admin)->get("/dokumen/{$invoice->id}/versi/1/pdf")->assertNotFound();

        $this->actingAs($admin)
            ->get("/dokumen/{$invoice->id}")
            ->assertOk()
            ->assertInertia(function ($page) use ($invoice) {
                $props = $page->toArray()['props'];
                $this->assertSame('admin@contoh.test', $props['document']['finalized_by']);
                $this->assertNotNull($props['document']['finalized_at']);
                $versions = collect($props['versions'])->keyBy('version');

                $this->assertSame('Difinalkan ulang', $versions[5]['label']);
                $this->assertSame("/dokumen/{$invoice->id}/versi/5/pdf", $versions[5]['download_url']);
                $this->assertSame('Draft diperbarui', $versions[4]['label']);
                $this->assertNull($versions[4]['download_url']);
                $this->assertSame('Kunci dibuka', $versions[3]['label']);
                $this->assertNull($versions[3]['download_url']);
                $this->assertSame('Difinalkan', $versions[2]['label']);
                $this->assertSame("/dokumen/{$invoice->id}/versi/2/pdf", $versions[2]['download_url']);
                $this->assertSame('Draft dibuat', $versions[1]['label']);
                $this->assertNull($versions[1]['download_url']);
            });
    }

    public function test_buka_kunci_tanpa_alasan_oleh_non_admin_dan_kedua_kali_ditolak(): void
    {
        $admin = $this->admin();
        $admin2 = $this->admin('admin2@contoh.test');
        $developer = $this->developer();
        [$client, $contact] = $this->clientWithContact('Klinik Sehat');
        $invoice = $this->createInvoiceDraft($admin, $client, $contact);

        $this->actingAs($admin)
            ->from("/dokumen/{$invoice->id}")
            ->post("/dokumen/{$invoice->id}/buka-kunci", ['reason' => 'Alasan cukup panjang untuk draft'])
            ->assertRedirect("/dokumen/{$invoice->id}")
            ->assertSessionHasErrors('document');

        $invoice->refresh();
        $this->assertSame(1, $invoice->version);
        $this->assertNull($invoice->unlocked_at);

        $this->actingAs($admin)->post("/dokumen/{$invoice->id}/finalkan")
            ->assertRedirect("/dokumen/{$invoice->id}");

        $invoice->refresh();
        $this->assertSame(2, $invoice->version);

        $this->actingAs($developer)
            ->post("/dokumen/{$invoice->id}/buka-kunci", ['reason' => 'Alasan cukup panjang untuk mencoba'])
            ->assertForbidden();

        $this->actingAs($admin)
            ->from("/dokumen/{$invoice->id}")
            ->post("/dokumen/{$invoice->id}/buka-kunci", ['reason' => ''])
            ->assertRedirect("/dokumen/{$invoice->id}")
            ->assertSessionHasErrors('reason');

        $this->actingAs($admin)
            ->from("/dokumen/{$invoice->id}")
            ->post("/dokumen/{$invoice->id}/buka-kunci", ['reason' => 'pendek'])
            ->assertRedirect("/dokumen/{$invoice->id}")
            ->assertSessionHasErrors('reason');

        $this->actingAs($admin)
            ->followingRedirects()
            ->from("/dokumen/{$invoice->id}")
            ->post("/dokumen/{$invoice->id}/buka-kunci", ['reason' => 'pendek'])
            ->assertOk()
            ->assertInertia(fn ($page) => $page->where('errors.reason', 'Alasan minimal 10 karakter.'));

        $invoice->refresh();
        $this->assertSame(2, $invoice->version);
        $this->assertNull($invoice->unlocked_at);
        $this->assertSame(0, DB::table('audit_logs')->where('action', 'unlocked')->count());

        $this->actingAs($admin)
            ->post("/dokumen/{$invoice->id}/buka-kunci", ['reason' => 'Koreksi nominal setelah pengecekan lapangan'])
            ->assertRedirect("/dokumen/{$invoice->id}");

        $invoice->refresh();
        $this->assertSame(3, $invoice->version);
        $this->assertSame('admin@contoh.test', $invoice->unlocked_by);
        $unlockedAt = $invoice->unlocked_at;

        $this->actingAs($admin2)
            ->from("/dokumen/{$invoice->id}")
            ->post("/dokumen/{$invoice->id}/buka-kunci", ['reason' => 'Admin kedua juga ingin membuka kunci'])
            ->assertRedirect("/dokumen/{$invoice->id}")
            ->assertSessionHasErrors('document');

        $invoice->refresh();
        $this->assertSame(3, $invoice->version);
        $this->assertSame('admin@contoh.test', $invoice->unlocked_by);
        $this->assertEquals($unlockedAt, $invoice->unlocked_at);
        $this->assertSame(1, DB::table('audit_logs')->where('action', 'unlocked')->count());

        $this->actingAs($developer)
            ->post("/dokumen/{$invoice->id}/ganti-baru", ['reason' => 'Alasan cukup panjang untuk mencoba'])
            ->assertForbidden();

        $this->actingAs($admin)
            ->from("/dokumen/{$invoice->id}")
            ->post("/dokumen/{$invoice->id}/ganti-baru", ['reason' => 'Mencoba mengganti saat kunci terbuka'])
            ->assertRedirect("/dokumen/{$invoice->id}")
            ->assertSessionHasErrors('document');

        $this->assertSame('Terkirim', $invoice->fresh()?->status?->value);
        $this->assertSame(1, Document::query()->count());

        $this->actingAs($developer)
            ->get("/dokumen/{$invoice->id}/versi/2/pdf")
            ->assertForbidden();
        $this->actingAs($developer)
            ->get("/dokumen/{$invoice->id}/pdf")
            ->assertForbidden();
    }

    public function test_finalkan_ulang_gagal_di_render_meninggalkan_dokumen_terbuka_dan_pdf_lama_utuh(): void
    {
        $admin = $this->admin();
        [$client, $contact] = $this->clientWithContact('Klinik Sehat');
        $invoice = $this->createInvoiceDraft($admin, $client, $contact);

        app(DocumentFinalizer::class)
            ->finalize((int) $invoice->id, 'admin@contoh.test');

        $oldPath = "documents/final/{$invoice->id}/v2.pdf";
        $oldBytes = Storage::disk('private')->get($oldPath);
        $this->assertIsString($oldBytes);

        $this->actingAs($admin)
            ->post("/dokumen/{$invoice->id}/buka-kunci", ['reason' => 'Koreksi item sebelum finalkan ulang'])
            ->assertRedirect("/dokumen/{$invoice->id}");

        $invoice->refresh();
        $items = $this->itemsPayload($invoice);
        $items[1]['description'] = 'RAM 16GB';
        $items[1]['unit_price'] = '450000';

        $this->actingAs($admin)
            ->put("/dokumen/{$invoice->id}", $this->updatePayload($invoice, $items, ['version' => 3]))
            ->assertRedirect("/dokumen/{$invoice->id}/ubah");

        $invoice->refresh();
        $this->assertSame(4, $invoice->version);
        $this->assertSame(675_000, (int) $invoice->total);

        $this->bindRenderer(static function (): void {
            throw new RuntimeException('rahasia teknis renderer');
        });

        $failed = $this->actingAs($admin)
            ->from("/dokumen/{$invoice->id}")
            ->post("/dokumen/{$invoice->id}/finalkan");
        $failed->assertStatus(302);
        $failed->assertSessionHasErrors('document');

        $message = (string) session('errors')->first('document');
        $this->assertSame('Dokumen gagal difinalkan. Silakan coba lagi.', $message);
        $this->assertStringNotContainsString('rahasia teknis', $message);

        $invoice->refresh();
        $this->assertNotNull($invoice->unlocked_at);
        $this->assertSame('admin@contoh.test', $invoice->unlocked_by);
        $this->assertSame(4, $invoice->version);
        $this->assertSame('Terkirim', $invoice->status?->value);
        $this->assertSame('001/VC/XII/2026', $invoice->number);
        $this->assertSame(1, DB::table('document_snapshots')->where('document_id', $invoice->id)->count());
        $this->assertSame([$oldPath], Storage::disk('private')->allFiles("documents/final/{$invoice->id}"));
        $this->assertSame($oldBytes, Storage::disk('private')->get($oldPath));
        $this->assertSame(0, DB::table('audit_logs')->where('action', 'refinalized')->count());
        $this->assertSame(1, DB::table('audit_logs')->where('action', 'finalized')->count());

        Route::getRoutes()->getByName('documents.finalize')?->flushController();
        $this->bindRenderer();
        $recovered = $this->actingAs($admin)->post("/dokumen/{$invoice->id}/finalkan");
        $recovered->assertRedirect("/dokumen/{$invoice->id}");
        $recovered->assertSessionHas('status', 'Dokumen berhasil difinalkan.');

        $invoice->refresh();
        $this->assertNull($invoice->unlocked_at);
        $this->assertSame(5, $invoice->version);
        $this->assertSame(2, DB::table('document_snapshots')->where('document_id', $invoice->id)->count());
        $this->assertSame(1, DB::table('audit_logs')->where('action', 'refinalized')->count());
        $this->assertSame($oldBytes, Storage::disk('private')->get($oldPath));
        $this->assertNotSame($oldBytes, Storage::disk('private')->get("documents/final/{$invoice->id}/v5.pdf"));
    }

    public function test_status_invoice_lunas_dihitung_ulang_saat_total_naik_setelah_buka_kunci(): void
    {
        $admin = $this->admin();
        [$client, $contact] = $this->clientWithContact('Klinik Sehat');
        $invoice = $this->createInvoiceDraft($admin, $client, $contact);
        $this->recordPayment((int) $invoice->id, 575_000, '2026-12-12', 'transfer');

        $this->actingAs($admin)->post("/dokumen/{$invoice->id}/finalkan")
            ->assertRedirect("/dokumen/{$invoice->id}");

        $invoice->refresh();
        $this->assertSame('Lunas', $invoice->status?->value);
        $this->assertSame(2, $invoice->version);
        $oldPath = "documents/final/{$invoice->id}/v2.pdf";
        $oldBytes = Storage::disk('private')->get($oldPath);

        $this->actingAs($admin)
            ->post("/dokumen/{$invoice->id}/buka-kunci", ['reason' => 'Harga jasa naik setelah pekerjaan tambahan'])
            ->assertRedirect("/dokumen/{$invoice->id}");

        $invoice->refresh();
        $this->assertSame(3, $invoice->version);
        $this->assertSame('Lunas', $invoice->status?->value);

        $items = $this->itemsPayload($invoice);
        $items[0]['unit_price'] = '325000';

        $this->actingAs($admin)
            ->put("/dokumen/{$invoice->id}", $this->updatePayload($invoice, $items, ['version' => 3]))
            ->assertRedirect("/dokumen/{$invoice->id}/ubah");

        $invoice->refresh();
        $this->assertSame(4, $invoice->version);
        $this->assertSame(675_000, (int) $invoice->total);
        $this->assertSame('Lunas', $invoice->status?->value);

        $this->actingAs($admin)->post("/dokumen/{$invoice->id}/finalkan")
            ->assertRedirect("/dokumen/{$invoice->id}");

        $invoice->refresh();
        $this->assertSame(5, $invoice->version);
        $this->assertSame('Dibayar sebagian', $invoice->status?->value);
        $this->assertNull($invoice->unlocked_at);
        $this->assertSame('001/VC/XII/2026', $invoice->number);

        $snapshot = DB::table('document_snapshots')->where('document_id', $invoice->id)->where('version', 5)->first();
        $this->assertNotNull($snapshot);
        $data = json_decode((string) $snapshot->data, true, 512, JSON_THROW_ON_ERROR);
        $this->assertSame('Dibayar sebagian', $data['document']['status']);
        $this->assertSame(675_000, $data['totals']['total']);
        $this->assertSame(575_000, $data['payment_summary']['net']);
        $this->assertSame(100_000, $data['payment_summary']['remaining']);

        $refinalized = DB::table('audit_logs')
            ->where('entry_type', 'document')
            ->where('entry_id', $invoice->id)
            ->where('action', 'refinalized')
            ->first();
        $this->assertNotNull($refinalized);
        $changes = json_decode((string) $refinalized->changes, true, 512, JSON_THROW_ON_ERROR);
        $this->assertSame('Lunas', $changes['status']['from']);
        $this->assertSame('Dibayar sebagian', $changes['status']['to']);

        $this->assertSame($oldBytes, Storage::disk('private')->get($oldPath));
        $this->assertNotSame($oldBytes, Storage::disk('private')->get("documents/final/{$invoice->id}/v5.pdf"));
    }

    public function test_ganti_dengan_dokumen_baru_invoice_net_nol_dan_ditolak_bila_ada_pembayaran(): void
    {
        $admin = $this->admin();
        [$client, $contact] = $this->clientWithContact('Klinik Sehat');
        $invoice = $this->createInvoiceDraft($admin, $client, $contact);

        $this->actingAs($admin)->post("/dokumen/{$invoice->id}/finalkan")
            ->assertRedirect("/dokumen/{$invoice->id}");

        $invoice->refresh();
        $this->assertSame('001/VC/XII/2026', $invoice->number);
        $this->assertSame(2, $invoice->version);

        $this->actingAs($admin)
            ->get("/dokumen/{$invoice->id}")
            ->assertOk()
            ->assertInertia(function ($page) {
                $props = $page->toArray()['props'];
                $this->assertTrue($props['document']['can_replace']);
            });

        $reason = 'Salah rincian pekerjaan, buat dokumen baru';
        $replace = $this->actingAs($admin)->post("/dokumen/{$invoice->id}/ganti-baru", ['reason' => $reason]);
        $new = Document::query()->where('id', '!=', $invoice->id)->firstOrFail();
        $replace->assertRedirect("/dokumen/{$new->id}/ubah");
        $replace->assertSessionHas('status', 'Dokumen baru dibuat sebagai Draft. Dokumen lama ditandai Dibatalkan.');

        $invoice->refresh();
        $this->assertSame('Dibatalkan', $invoice->status?->value);
        $this->assertSame('001/VC/XII/2026', $invoice->number);
        $this->assertSame(3, $invoice->version);
        $this->assertNull($invoice->unlocked_at);

        $statusAudit = DB::table('audit_logs')
            ->where('entry_type', 'document')
            ->where('entry_id', $invoice->id)
            ->where('action', 'status_changed')
            ->first();
        $this->assertNotNull($statusAudit);
        $statusChanges = json_decode((string) $statusAudit->changes, true, 512, JSON_THROW_ON_ERROR);
        $this->assertSame('Terkirim', $statusChanges['from']);
        $this->assertSame('Dibatalkan', $statusChanges['to']);
        $this->assertSame($reason, $statusChanges['reason']);

        $replacedAudit = DB::table('audit_logs')
            ->where('entry_type', 'document')
            ->where('entry_id', $invoice->id)
            ->where('action', 'document.replaced')
            ->first();
        $this->assertNotNull($replacedAudit);
        $replacedChanges = json_decode((string) $replacedAudit->changes, true, 512, JSON_THROW_ON_ERROR);
        $this->assertSame((int) $new->id, $replacedChanges['new_document_id']);
        $this->assertSame('Terkirim', $replacedChanges['from_status']);
        $this->assertSame('Dibatalkan', $replacedChanges['to_status']);
        $this->assertSame($reason, $replacedChanges['reason']);

        $this->assertSame('Draft', $new->status?->value);
        $this->assertNull($new->number);
        $this->assertSame('invoice', $new->type?->value);
        $this->assertSame((int) $invoice->client_id, (int) $new->client_id);
        $this->assertSame(575_000, (int) $new->total);
        $this->assertSame(25_000, (int) $new->discount);
        $this->assertSame('Servis komputer dan jaringan', $new->subject);
        $this->assertSame('Bayar paling lambat 7 hari.', $new->notes);
        $this->assertSame(1, $new->version);

        $oldItems = DB::table('document_items')->where('document_id', $invoice->id)->orderBy('position')->pluck('description')->all();
        $newItems = DB::table('document_items')->where('document_id', $new->id)->orderBy('position')->pluck('description')->all();
        $this->assertSame($oldItems, $newItems);
        $this->assertSame(3, count($newItems));
        $this->assertSame(1, DB::table('entry_versions')->where('entry_type', 'document')->where('entry_id', $new->id)->where('version', 1)->count());
        $this->assertSame(1, DB::table('audit_logs')->where('entry_type', 'document')->where('entry_id', $new->id)->where('action', 'document.created')->count());

        $this->actingAs($admin)
            ->get("/dokumen/{$new->id}")
            ->assertOk()
            ->assertInertia(function ($page) {
                $props = $page->toArray()['props'];
                $this->assertTrue($props['document']['is_draft']);
                $this->assertSame('002/VC/XII/2026', $props['next_number']);
            });

        $this->actingAs($admin)->post("/dokumen/{$new->id}/finalkan")
            ->assertRedirect("/dokumen/{$new->id}");
        $this->assertSame('002/VC/XII/2026', $new->fresh()?->number);
        $this->assertSame('001/VC/XII/2026', $invoice->fresh()?->number);

        $paid = $this->createInvoiceDraft($admin, $client, $contact);
        $this->recordPayment((int) $paid->id, 200_000, '2026-12-12', 'transfer');
        $this->actingAs($admin)->post("/dokumen/{$paid->id}/finalkan")
            ->assertRedirect("/dokumen/{$paid->id}");
        $paid->refresh();
        $this->assertSame('Dibayar sebagian', $paid->status?->value);

        $this->actingAs($admin)
            ->get("/dokumen/{$paid->id}")
            ->assertOk()
            ->assertInertia(function ($page) {
                $props = $page->toArray()['props'];
                $this->assertFalse($props['document']['can_replace']);
            });

        $countBefore = Document::query()->count();
        $this->actingAs($admin)
            ->from("/dokumen/{$paid->id}")
            ->post("/dokumen/{$paid->id}/ganti-baru", ['reason' => 'Ingin mengganti padahal sudah ada pembayaran'])
            ->assertRedirect("/dokumen/{$paid->id}")
            ->assertSessionHasErrors('document');

        $this->assertSame($countBefore, Document::query()->count());
        $this->assertSame('Dibayar sebagian', $paid->fresh()?->status?->value);
        $this->assertSame(2, $paid->fresh()?->version);
    }

    public function test_ganti_dengan_dokumen_baru_quote_menjadi_ditolak_dan_receipt_menjadi_dibatalkan(): void
    {
        $admin = $this->admin();
        [$client, $contact] = $this->clientWithContact('Klinik Sehat');

        $quote = $this->createQuoteDraft($admin, $client, $contact);
        $this->actingAs($admin)->post("/dokumen/{$quote->id}/finalkan")
            ->assertRedirect("/dokumen/{$quote->id}");
        $quote->refresh();
        $this->assertSame('SP-001/VC/XII/2026', $quote->number);
        $this->assertSame('Terkirim', $quote->status?->value);

        $reason = 'Penawaran perlu dibuat ulang dari awal';
        $replaceQuote = $this->actingAs($admin)->post("/dokumen/{$quote->id}/ganti-baru", ['reason' => $reason]);
        $newQuote = Document::query()->where('id', '!=', $quote->id)->where('type', 'quote')->firstOrFail();
        $replaceQuote->assertRedirect("/dokumen/{$newQuote->id}/ubah");

        $quote->refresh();
        $this->assertSame('Ditolak', $quote->status?->value);
        $this->assertSame('SP-001/VC/XII/2026', $quote->number);
        $this->assertSame(3, $quote->version);
        $this->assertSame('Draft', $newQuote->status?->value);
        $this->assertNull($newQuote->number);
        $this->assertSame(500_000, (int) $newQuote->total);
        $this->assertSame(1, DB::table('document_items')->where('document_id', $newQuote->id)->count());

        $quoteStatusAudit = DB::table('audit_logs')
            ->where('entry_type', 'document')
            ->where('entry_id', $quote->id)
            ->where('action', 'status_changed')
            ->first();
        $this->assertNotNull($quoteStatusAudit);
        $quoteChanges = json_decode((string) $quoteStatusAudit->changes, true, 512, JSON_THROW_ON_ERROR);
        $this->assertSame('Terkirim', $quoteChanges['from']);
        $this->assertSame('Ditolak', $quoteChanges['to']);
        $this->assertSame($reason, $quoteChanges['reason']);

        $this->actingAs($admin)->post("/dokumen/{$newQuote->id}/finalkan")
            ->assertRedirect("/dokumen/{$newQuote->id}");
        $this->assertSame('SP-002/VC/XII/2026', $newQuote->fresh()?->number);

        $receipt = app(DocumentDraftService::class)->create([
            'type' => 'receipt',
            'client_id' => $client->id,
            'contact_id' => $contact->id,
            'schedule_id' => null,
            'subject' => 'Kwitansi servis',
            'job_location' => 'Jl. Melati 1',
            'issued_on' => '2026-12-10',
            'due_on' => null,
            'work_completed_on' => null,
            'valid_until' => '2027-01-25',
            'estimated_days' => null,
            'payment_terms' => null,
            'warranty' => null,
            'notes' => null,
            'discount' => 0,
            'items' => [
                ['type' => 'jasa', 'description' => 'Servis laptop', 'qty' => '1', 'unit' => 'unit', 'unit_price' => '300000'],
            ],
        ], $admin);

        $this->actingAs($admin)->post("/dokumen/{$receipt->id}/finalkan")
            ->assertRedirect("/dokumen/{$receipt->id}");
        $receipt->refresh();
        $this->assertSame('KW-001/VC/XII/2026', $receipt->number);
        $this->assertSame('Terbit', $receipt->status?->value);

        $replaceReceipt = $this->actingAs($admin)->post("/dokumen/{$receipt->id}/ganti-baru", [
            'reason' => 'Kwitansi salah nama klien, terbitkan ulang',
        ]);
        $newReceipt = Document::query()->where('id', '!=', $receipt->id)->where('type', 'receipt')->firstOrFail();
        $replaceReceipt->assertRedirect("/dokumen/{$newReceipt->id}/ubah");

        $receipt->refresh();
        $this->assertSame('Dibatalkan', $receipt->status?->value);
        $this->assertSame('KW-001/VC/XII/2026', $receipt->number);
        $this->assertSame('Draft', $newReceipt->status?->value);
        $this->assertNull($newReceipt->number);
        $this->assertSame(300_000, (int) $newReceipt->total);

        $this->actingAs($admin)->post("/dokumen/{$newReceipt->id}/finalkan")
            ->assertRedirect("/dokumen/{$newReceipt->id}");
        $this->assertSame('KW-002/VC/XII/2026', $newReceipt->fresh()?->number);
    }

    public function test_konflik_k11_opsi_a_buka_kunci_dan_opsi_b_ganti_dokumen_baru(): void
    {
        $admin = $this->admin();
        [$client, $contact] = $this->clientWithContact('Klinik Sehat');
        $invoiceA = $this->createInvoiceDraft($admin, $client, $contact);
        $invoiceB = $this->createInvoiceDraft($admin, $client, $contact);

        $this->actingAs($admin)->post("/dokumen/{$invoiceA->id}/finalkan");
        $this->actingAs($admin)->post("/dokumen/{$invoiceB->id}/finalkan");

        $service = app(ConflictCaseService::class);
        $this->assertSame('A', $service->defaultOption(ConflictKind::K11));
        $this->assertSame(
            ['A' => 'Buka kunci dokumen dengan alasan', 'B' => 'Ganti dengan dokumen baru dan batalkan yang lama'],
            $service->options(ConflictKind::K11),
        );

        $caseA = $service->open(ConflictKind::K11, 'document', (int) $invoiceA->id, [
            'document_id' => (int) $invoiceA->id,
            'reason' => 'Koreksi nominal setelah pengecekan lapangan',
        ]);

        $this->actingAs($admin)
            ->post("/perlu-ditinjau/bentrok/{$caseA->id}/selesaikan", ['option' => 'A'])
            ->assertRedirect()
            ->assertSessionHas('status', 'Kasus bentrok diselesaikan.');

        $this->assertSame('A', $caseA->fresh()?->chosen_option);
        $this->assertNotNull($caseA->fresh()?->resolved_at);

        $invoiceA->refresh();
        $this->assertNotNull($invoiceA->unlocked_at);
        $this->assertSame('admin@contoh.test', $invoiceA->unlocked_by);
        $this->assertSame(3, $invoiceA->version);

        $caseB = $service->open(ConflictKind::K11, 'document', (int) $invoiceB->id, [
            'document_id' => (int) $invoiceB->id,
            'reason' => 'Salah klien, terbitkan dokumen baru',
        ]);

        $this->actingAs($admin)
            ->post("/perlu-ditinjau/bentrok/{$caseB->id}/selesaikan", ['option' => 'B'])
            ->assertRedirect()
            ->assertSessionHas('status', 'Kasus bentrok diselesaikan.');

        $this->assertSame('B', $caseB->fresh()?->chosen_option);
        $invoiceB->refresh();
        $this->assertSame('Dibatalkan', $invoiceB->status?->value);
        $this->assertSame(3, $invoiceB->version);

        $newDraft = Document::query()
            ->where('id', '!=', $invoiceB->id)
            ->where('type', 'invoice')
            ->where('status', 'Draft')
            ->latest('id')
            ->first();
        $this->assertNotNull($newDraft);
        $this->assertNull($newDraft->number);
        $this->assertSame(575_000, (int) $newDraft->total);
        $this->assertSame(1, DB::table('audit_logs')->where('entry_type', 'document')->where('entry_id', $invoiceB->id)->where('action', 'document.replaced')->count());
    }

    public function test_menyunting_dokumen_terbuka_sambil_admin_lain_menyimpan_atau_memfinalkan_ditolak_karena_versi(): void
    {
        $admin = $this->admin();
        $admin2 = $this->admin('admin2@contoh.test');
        [$client, $contact] = $this->clientWithContact('Klinik Sehat');
        $invoice = $this->createInvoiceDraft($admin, $client, $contact);

        $this->actingAs($admin)->post("/dokumen/{$invoice->id}/finalkan");
        $this->actingAs($admin)
            ->post("/dokumen/{$invoice->id}/buka-kunci", ['reason' => 'Koreksi item setelah dibuka kuncinya'])
            ->assertRedirect("/dokumen/{$invoice->id}");

        $invoice->refresh();
        $this->assertSame(3, $invoice->version);

        $staleItems = $this->itemsPayload($invoice);
        $staleItems[0]['unit_price'] = '325000';
        $stalePayload = $this->updatePayload($invoice, $staleItems, ['version' => 3]);

        $this->actingAs($admin2)
            ->put("/dokumen/{$invoice->id}", $this->updatePayload($invoice, $staleItems, ['version' => 3]))
            ->assertRedirect("/dokumen/{$invoice->id}/ubah");

        $invoice->refresh();
        $this->assertSame(4, $invoice->version);
        $this->assertSame(675_000, (int) $invoice->total);

        $this->actingAs($admin)
            ->put("/dokumen/{$invoice->id}", $stalePayload)
            ->assertStatus(409)
            ->assertSessionHasErrors('version');

        $invoice->refresh();
        $this->assertSame(4, $invoice->version);
        $this->assertSame(675_000, (int) $invoice->total);

        $this->actingAs($admin2)->post("/dokumen/{$invoice->id}/finalkan")
            ->assertRedirect("/dokumen/{$invoice->id}");

        $invoice->refresh();
        $this->assertSame(5, $invoice->version);
        $this->assertNull($invoice->unlocked_at);

        $lockedItems = $this->itemsPayload($invoice);
        $lockedItems[0]['unit_price'] = '400000';

        $this->actingAs($admin)
            ->from("/dokumen/{$invoice->id}/ubah")
            ->put("/dokumen/{$invoice->id}", $this->updatePayload($invoice, $lockedItems, ['version' => 4]))
            ->assertRedirect("/dokumen/{$invoice->id}/ubah")
            ->assertSessionHasErrors('document');

        $invoice->refresh();
        $this->assertSame(5, $invoice->version);
        $this->assertSame(675_000, (int) $invoice->total);
    }

    public function test_service_unlock_dan_save_unlocked_draft_menjaga_kontrak_domain(): void
    {
        $admin = $this->admin();
        [$client, $contact] = $this->clientWithContact('Klinik Sehat');
        $invoice = $this->createInvoiceDraft($admin, $client, $contact);

        $this->actingAs($admin)->post("/dokumen/{$invoice->id}/finalkan");
        $invoice->refresh();

        $service = app(DocumentUnlockService::class);

        try {
            $service->saveUnlockedDraft($invoice, [], $admin);
            $this->fail('saveUnlockedDraft seharusnya menolak dokumen terkunci.');
        } catch (DocumentLockedException $exception) {
            $this->assertStringContainsString('belum dibuka kuncinya', $exception->getMessage());
        }

        $unlocked = $service->unlock($invoice, 'Koreksi isi melalui layanan domain', $admin);
        $this->assertNotNull($unlocked->unlocked_at);
        $this->assertSame(3, $unlocked->version);

        $items = $this->itemsPayload($unlocked);
        $items[0]['unit_price'] = '325000';
        $saved = $service->saveUnlockedDraft(
            $unlocked,
            $this->updatePayload($unlocked, $items, ['version' => 3]),
            $admin,
        );

        $this->assertSame(4, $saved->version);
        $this->assertSame(675_000, (int) $saved->total);
        $this->assertNotNull($saved->unlocked_at);
        $this->assertSame(DocumentStatus::Terkirim, $saved->status);
    }

    /**
     * @param  (callable(): void)|null  $fail
     */
    private function bindRenderer(?callable $fail = null): void
    {
        $this->app->instance(DocumentPdfRenderer::class, new class($fail) implements DocumentPdfRenderer
        {
            public function __construct(private readonly mixed $fail) {}

            public function render(array $payload): string
            {
                if ($this->fail !== null) {
                    ($this->fail)();
                }

                return "%PDF-1.4\n% ".hash('sha256', json_encode($payload, JSON_THROW_ON_ERROR))."\n";
            }
        });
    }

    /**
     * @return array{0: Client, 1: Contact}
     */
    private function clientWithContact(string $name): array
    {
        $client = Client::factory()->create(['name' => $name]);
        $contact = Contact::factory()->create(['name' => 'Budi']);
        $client->contacts()->attach($contact);

        return [$client, $contact];
    }

    private function createInvoiceDraft(User $admin, Client $client, Contact $contact, array $overrides = []): Document
    {
        $this->actingAs($admin)->post('/dokumen', $this->invoicePayload($client, $contact, $overrides))->assertRedirect();

        return Document::query()->latest('id')->firstOrFail();
    }

    private function createQuoteDraft(User $admin, Client $client, Contact $contact): Document
    {
        $payload = array_merge($this->invoicePayload($client, $contact), [
            'type' => 'quote',
            'due_on' => null,
            'work_completed_on' => null,
            'valid_until' => '2027-01-25',
            'discount' => '0',
            'items' => [
                ['type' => 'jasa', 'description' => 'Instalasi jaringan', 'qty' => '1', 'unit' => 'paket', 'unit_price' => '500000'],
            ],
        ]);

        $this->actingAs($admin)->post('/dokumen', $payload)->assertRedirect();

        return Document::query()->latest('id')->firstOrFail();
    }

    /**
     * @return array<string, mixed>
     */
    private function invoicePayload(Client $client, Contact $contact, array $overrides = []): array
    {
        return array_merge([
            'type' => 'invoice',
            'client_id' => $client->id,
            'contact_id' => $contact->id,
            'schedule_id' => null,
            'subject' => 'Servis komputer dan jaringan',
            'job_location' => 'Jl. Melati 1',
            'issued_on' => '2026-12-10',
            'due_on' => '2026-12-17',
            'work_completed_on' => '2026-12-09',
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

    /**
     * @return list<array<string, mixed>>
     */
    private function itemsPayload(Document $document): array
    {
        return DB::table('document_items')
            ->where('document_id', $document->id)
            ->orderBy('position')
            ->orderBy('id')
            ->get()
            ->map(static fn ($row): array => [
                'id' => (int) $row->id,
                'type' => (string) $row->type,
                'description' => (string) $row->description,
                'qty' => (string) $row->qty,
                'unit' => $row->unit !== null ? (string) $row->unit : null,
                'unit_price' => (string) ((int) $row->unit_price),
            ])
            ->all();
    }

    /**
     * @param  list<array<string, mixed>>|null  $items
     * @param  array<string, mixed>  $overrides
     * @return array<string, mixed>
     */
    private function updatePayload(Document $document, ?array $items = null, array $overrides = []): array
    {
        $type = $document->type?->value ?? (string) $document->type;

        return array_merge([
            'type' => $type,
            'client_id' => (int) $document->client_id,
            'contact_id' => $document->contact_id !== null ? (int) $document->contact_id : null,
            'schedule_id' => $document->schedule_id !== null ? (int) $document->schedule_id : null,
            'subject' => $document->subject,
            'job_location' => $document->job_location,
            'issued_on' => $document->issued_on?->toDateString(),
            'due_on' => $document->due_on?->toDateString(),
            'work_completed_on' => $document->work_completed_on?->toDateString(),
            'valid_until' => $document->valid_until?->toDateString(),
            'estimated_days' => $document->estimated_days,
            'payment_terms' => $document->payment_terms,
            'warranty' => $document->warranty,
            'notes' => $document->notes,
            'discount' => (string) ((int) $document->discount),
            'version' => (int) $document->version,
            'items' => $items ?? $this->itemsPayload($document),
        ], $overrides);
    }

    private function recordPayment(int $invoiceId, int $amount, string $paidOn, string $method): void
    {
        DB::table('payments')->insert([
            'invoice_id' => $invoiceId,
            'reversal_of_id' => null,
            'paid_on' => $paidOn,
            'amount' => $amount,
            'method' => $method,
            'category' => null,
            'notes' => null,
            'is_overpayment' => false,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    private function admin(string $email = 'admin@contoh.test'): User
    {
        return User::query()->create([
            'name' => 'Admin Uji',
            'email' => $email,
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
