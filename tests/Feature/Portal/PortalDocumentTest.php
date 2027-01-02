<?php

namespace Tests\Feature\Portal;

use App\Enums\DocumentStatus;
use App\Enums\DocumentType;
use App\Models\Client;
use App\Models\Document;
use App\Models\User;
use App\Services\Documents\FinalPdfStore;
use App\Services\Portal\PortalTokenService;
use App\Services\Units\UnitService;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\URL;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

class PortalDocumentTest extends TestCase
{
    use RefreshDatabase;

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    public function test_tombol_unduh_mengalihkan_ke_url_bertanda_tangan_tanpa_plain_token_dan_mengalirkan_pdf_privat(): void
    {
        $this->withoutVite();
        Carbon::setTestNow(CarbonImmutable::parse('2027-01-05 03:00:00', 'UTC'));
        Storage::fake('private');

        $client = Client::factory()->create();
        $unit = app(UnitService::class)->create(['client_id' => $client->id], 'admin@contoh.test', 'admin');
        $document = $this->document($client, 'INV-100/VC/I/2027', DocumentStatus::Terkirim);
        $bytes = "%PDF-1.4\n% portal test\n";
        $path = $this->seedPdf($document, $bytes);

        $issued = app(PortalTokenService::class)->issueForUnit($unit, 'admin@contoh.test');
        $plain = $issued['plain_token'];
        $token = $issued['token'];

        $show = $this->get('/s/'.$plain)->assertOk();
        $page = $show->viewData('page');
        $this->assertIsArray($page);
        $downloadUrl = $page['props']['portal']['documents'][0]['download_url'];
        $this->assertSame(
            route('portal.document.redirect', ['token' => $plain, 'document' => $document->id]),
            $downloadUrl,
        );

        $redirect = $this->get($downloadUrl);
        $redirect->assertStatus(302);
        $this->assertPortalHeaders($redirect);

        $location = (string) $redirect->headers->get('Location');
        $this->assertStringContainsString('/portal/berkas/'.$document->id, $location);
        $this->assertStringNotContainsString($plain, $location);
        $this->assertStringNotContainsString($token->token_hash, $location);

        $query = [];
        parse_str((string) parse_url($location, PHP_URL_QUERY), $query);
        $this->assertSame((string) $document->id, (string) ($query['document_id'] ?? ''));
        $this->assertSame((string) $token->id, (string) ($query['access_token_id'] ?? ''));
        $this->assertArrayHasKey('expires', $query);
        $this->assertArrayHasKey('signature', $query);
        $this->assertArrayNotHasKey('token', $query);

        $pdf = $this->get($location);
        $pdf->assertOk();
        $this->assertPortalHeaders($pdf);
        $this->assertSame('application/pdf', $pdf->headers->get('Content-Type'));
        $this->assertStringContainsString('inline;', (string) $pdf->headers->get('Content-Disposition'));
        $this->assertStringContainsString('INV-100-VC-I-2027.pdf', (string) $pdf->headers->get('Content-Disposition'));
        $this->assertSame('nosniff', $pdf->headers->get('X-Content-Type-Options'));
        $this->assertStringContainsString('private', (string) $pdf->headers->get('Cache-Control'));
        $this->assertStringContainsString('no-store', (string) $pdf->headers->get('Cache-Control'));
        $this->assertSame($bytes, $pdf->streamedContent());
        $this->assertSame($bytes, Storage::disk('private')->get($path));
        $this->assertStringNotContainsString($plain, $location);
    }

    public function test_url_bertanda_tangan_kedaluwarsa_ditolak_403_dan_tanda_tangan_diubah_ditolak(): void
    {
        $this->withoutVite();
        Carbon::setTestNow(CarbonImmutable::parse('2027-01-05 03:00:00', 'UTC'));
        Storage::fake('private');

        $client = Client::factory()->create();
        $unit = app(UnitService::class)->create(['client_id' => $client->id], 'admin@contoh.test', 'admin');
        $document = $this->document($client, 'INV-101/VC/I/2027', DocumentStatus::Terkirim);
        $this->seedPdf($document, "%PDF-1.4\n% expired test\n");
        $issued = app(PortalTokenService::class)->issueForUnit($unit, 'admin@contoh.test');
        $plain = $issued['plain_token'];

        $redirect = $this->get('/portal/'.$plain.'/dokumen/'.$document->id);
        $redirect->assertStatus(302);
        $location = (string) $redirect->headers->get('Location');

        $tampered = (string) preg_replace('/([?&]signature=)[^&]+/', '$1tampered', $location);
        $this->assertNotSame($location, $tampered);
        $tamperedResponse = $this->get($tampered);
        $tamperedResponse->assertStatus(403);
        $this->assertPortalHeaders($tamperedResponse);

        Carbon::setTestNow(CarbonImmutable::parse('2027-01-05 03:06:00', 'UTC'));
        $expired = $this->get($location);
        $expired->assertStatus(403);
        $this->assertPortalHeaders($expired);
    }

    public function test_token_dicabut_atau_kedaluwarsa_setelah_url_ditandatangani_tetap_ditolak_404(): void
    {
        $this->withoutVite();
        Carbon::setTestNow(CarbonImmutable::parse('2027-01-05 03:00:00', 'UTC'));
        Storage::fake('private');

        $client = Client::factory()->create();
        $unit = app(UnitService::class)->create(['client_id' => $client->id], 'admin@contoh.test', 'admin');
        $document = $this->document($client, 'INV-102/VC/I/2027', DocumentStatus::Terkirim);
        $this->seedPdf($document, "%PDF-1.4\n% revoked test\n");
        $service = app(PortalTokenService::class);

        $issued = $service->issueForUnit($unit, 'admin@contoh.test');
        $redirect = $this->get('/portal/'.$issued['plain_token'].'/dokumen/'.$document->id);
        $redirect->assertStatus(302);
        $location = (string) $redirect->headers->get('Location');

        $service->revoke($issued['token'], 'admin@contoh.test');
        $revoked = $this->get($location);
        $revoked->assertStatus(404);
        $this->assertSame('Dokumen tidak ditemukan.', $revoked->getContent());
        $this->assertPortalHeaders($revoked);

        $shortLived = $service->issueForUnit(
            $unit,
            'admin@contoh.test',
            CarbonImmutable::parse('2027-01-05 03:02:00', 'UTC'),
        );
        $redirect = $this->get('/portal/'.$shortLived['plain_token'].'/dokumen/'.$document->id);
        $redirect->assertStatus(302);
        $shortLocation = (string) $redirect->headers->get('Location');

        Carbon::setTestNow(CarbonImmutable::parse('2027-01-05 03:03:00', 'UTC'));
        $expired = $this->get($shortLocation);
        $expired->assertStatus(404);
        $this->assertSame('Dokumen tidak ditemukan.', $expired->getContent());
        $this->assertPortalHeaders($expired);
    }

    public function test_token_klien_a_tidak_dapat_membuka_dokumen_klien_b(): void
    {
        $this->withoutVite();
        Carbon::setTestNow(CarbonImmutable::parse('2027-01-05 03:00:00', 'UTC'));
        Storage::fake('private');

        $clientA = Client::factory()->create();
        $clientB = Client::factory()->create();
        $unitA = app(UnitService::class)->create(['client_id' => $clientA->id], 'admin@contoh.test', 'admin');
        $documentB = $this->document($clientB, 'INV-200/VC/I/2027', DocumentStatus::Terkirim);
        $this->seedPdf($documentB, "%PDF-1.4\n% client B\n");

        $issued = app(PortalTokenService::class)->issueForUnit($unitA, 'admin@contoh.test');
        $plain = $issued['plain_token'];
        $token = $issued['token'];

        $redirect = $this->get('/portal/'.$plain.'/dokumen/'.$documentB->id);
        $redirect->assertStatus(404);
        $this->assertSame('Dokumen tidak ditemukan.', $redirect->getContent());
        $this->assertPortalHeaders($redirect);

        $signed = URL::temporarySignedRoute('portal.document.file', now()->addMinutes(5), [
            'document' => $documentB->id,
            'access_token_id' => $token->id,
            'document_id' => $documentB->id,
        ]);
        $file = $this->get($signed);
        $file->assertStatus(404);
        $this->assertSame('Dokumen tidak ditemukan.', $file->getContent());
        $this->assertPortalHeaders($file);

        $show = $this->get('/s/'.$plain)->assertOk();
        $page = $show->viewData('page');
        $this->assertIsArray($page);
        $this->assertSame([], $page['props']['portal']['documents']);
    }

    public function test_dokumen_bukan_final_atau_status_terlarang_ditolak_404(): void
    {
        $this->withoutVite();
        Carbon::setTestNow(CarbonImmutable::parse('2027-01-05 03:00:00', 'UTC'));
        Storage::fake('private');

        $client = Client::factory()->create();
        $unit = app(UnitService::class)->create(['client_id' => $client->id], 'admin@contoh.test', 'admin');
        $issued = app(PortalTokenService::class)->issueForUnit($unit, 'admin@contoh.test');
        $plain = $issued['plain_token'];
        $token = $issued['token'];

        $draft = $this->document($client, null, DocumentStatus::Draft);
        $this->seedPdf($draft, "%PDF-1.4\n% draft\n");
        $cancelled = $this->document($client, 'INV-300/VC/I/2027', DocumentStatus::Dibatalkan);
        $this->seedPdf($cancelled, "%PDF-1.4\n% cancelled\n");
        $rejected = $this->document($client, 'SP-300/VC/I/2027', DocumentStatus::Ditolak, DocumentType::Quote);
        $this->seedPdf($rejected, "%PDF-1.4\n% rejected\n");
        $expiredQuote = $this->document($client, 'SP-301/VC/I/2027', DocumentStatus::Kedaluwarsa, DocumentType::Quote);
        $this->seedPdf($expiredQuote, "%PDF-1.4\n% expired\n");

        foreach ([$draft, $cancelled, $rejected, $expiredQuote] as $document) {
            $redirect = $this->get('/portal/'.$plain.'/dokumen/'.$document->id);
            $redirect->assertStatus(404);
            $this->assertSame('Dokumen tidak ditemukan.', $redirect->getContent());

            $signed = URL::temporarySignedRoute('portal.document.file', now()->addMinutes(5), [
                'document' => $document->id,
                'access_token_id' => $token->id,
                'document_id' => $document->id,
            ]);
            $file = $this->get($signed);
            $file->assertStatus(404);
            $this->assertSame('Dokumen tidak ditemukan.', $file->getContent());
        }

        $show = $this->get('/s/'.$plain)->assertOk();
        $page = $show->viewData('page');
        $this->assertIsArray($page);
        $this->assertSame([], $page['props']['portal']['documents']);
    }

    public function test_snapshot_atau_berkas_pdf_hilang_dan_akses_langsung_berkas_privat_404(): void
    {
        $this->withoutVite();
        Carbon::setTestNow(CarbonImmutable::parse('2027-01-05 03:00:00', 'UTC'));
        Storage::fake('private');

        $client = Client::factory()->create();
        $unit = app(UnitService::class)->create(['client_id' => $client->id], 'admin@contoh.test', 'admin');
        $issued = app(PortalTokenService::class)->issueForUnit($unit, 'admin@contoh.test');
        $plain = $issued['plain_token'];
        $token = $issued['token'];

        $noSnapshot = $this->document($client, 'INV-400/VC/I/2027', DocumentStatus::Terkirim);
        $redirect = $this->get('/portal/'.$plain.'/dokumen/'.$noSnapshot->id);
        $redirect->assertStatus(302);
        $location = (string) $redirect->headers->get('Location');
        $missingSnapshot = $this->get($location);
        $missingSnapshot->assertStatus(404);
        $this->assertSame('Dokumen tidak ditemukan.', $missingSnapshot->getContent());

        $missingFile = $this->document($client, 'INV-401/VC/I/2027', DocumentStatus::Terkirim);
        $this->seedSnapshot($missingFile, 'documents/final/'.$missingFile->id.'/v1.pdf');
        $redirect = $this->get('/portal/'.$plain.'/dokumen/'.$missingFile->id);
        $redirect->assertStatus(302);
        $missing = $this->get((string) $redirect->headers->get('Location'));
        $missing->assertStatus(404);
        $this->assertSame('Dokumen tidak ditemukan.', $missing->getContent());

        $valid = $this->document($client, 'INV-402/VC/I/2027', DocumentStatus::Terkirim);
        $path = $this->seedPdf($valid, "%PDF-1.4\n% private path\n");
        $this->assertSame($path, 'documents/final/'.$valid->id.'/v1.pdf');

        $this->get('/storage/'.$path)->assertStatus(404);
        $this->get('/'.$path)->assertStatus(404);
        $this->get('/portal/berkas/'.$valid->id)->assertStatus(403);

        $queryMismatch = URL::temporarySignedRoute('portal.document.file', now()->addMinutes(5), [
            'document' => $valid->id,
            'access_token_id' => $token->id,
            'document_id' => $valid->id + 1,
        ]);
        $this->get($queryMismatch)->assertStatus(404);
    }

    public function test_dokumen_klien_ter_merge_ke_klien_subjek_dapat_diunduh(): void
    {
        $this->withoutVite();
        Carbon::setTestNow(CarbonImmutable::parse('2027-01-05 03:00:00', 'UTC'));
        Storage::fake('private');

        $root = Client::factory()->create();
        $merged = Client::factory()->create(['merged_into_id' => $root->id, 'archived_at' => now('UTC')]);
        $unit = app(UnitService::class)->create(['client_id' => $root->id], 'admin@contoh.test', 'admin');
        $document = $this->document($merged, 'INV-500/VC/I/2027', DocumentStatus::Lunas);
        $bytes = "%PDF-1.4\n% merged client\n";
        $this->seedPdf($document, $bytes);

        $issued = app(PortalTokenService::class)->issueForUnit($unit, 'admin@contoh.test');
        $redirect = $this->get('/portal/'.$issued['plain_token'].'/dokumen/'.$document->id);
        $redirect->assertStatus(302);

        $file = $this->get((string) $redirect->headers->get('Location'));
        $file->assertOk();
        $this->assertSame($bytes, $file->streamedContent());
    }

    private function document(
        Client $client,
        ?string $number,
        DocumentStatus $status,
        DocumentType $type = DocumentType::Invoice,
    ): Document {
        return Document::factory()->create([
            'client_id' => $client->id,
            'type' => $type->value,
            'number' => $number,
            'status' => $status->value,
            'issued_on' => '2027-01-05',
            'due_on' => $type === DocumentType::Invoice ? '2027-01-12' : null,
            'subject' => 'Servis laptop',
            'total' => 150000,
            'notes' => 'CATATAN-DOKUMEN-RAHASIA',
        ]);
    }

    private function seedPdf(Document $document, string $bytes): string
    {
        $path = app(FinalPdfStore::class)->store($document->id, 1, $bytes);
        $this->seedSnapshot($document, $path);

        return $path;
    }

    private function seedSnapshot(Document $document, string $path): void
    {
        DB::transaction(function () use ($document, $path): void {
            DB::statement(
                "SELECT public.fn_document_add_grant(?, 'finalisasi', 'uji', 'fixture', NULL)",
                [$document->id],
            );

            DB::table('document_snapshots')->insert([
                'document_id' => $document->id,
                'version' => 1,
                'data' => json_encode(['rahasia' => 'snapshots.data tidak boleh bocor'], JSON_THROW_ON_ERROR),
                'pdf_path' => $path,
            ]);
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

    private function assertPortalHeaders(TestResponse $response): void
    {
        $headers = $response->headers;
        $csp = (string) $headers->get('Content-Security-Policy');
        $this->assertStringContainsString("default-src 'self'", $csp);
        $this->assertStringContainsString("frame-ancestors 'none'", $csp);
        $this->assertSame('nosniff', $headers->get('X-Content-Type-Options'));
        $this->assertSame('DENY', $headers->get('X-Frame-Options'));
        $this->assertSame('no-referrer', $headers->get('Referrer-Policy'));
        $this->assertSame('noindex, nofollow', $headers->get('X-Robots-Tag'));
        $this->assertStringContainsString(
            'camera=()',
            (string) $headers->get('Permissions-Policy'),
        );
        $this->assertStringContainsString(
            'no-store',
            strtolower((string) $headers->get('Cache-Control')),
        );
    }
}
