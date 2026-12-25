<?php

namespace Tests\Feature\Documents;

use App\Models\Client;
use App\Models\Contact;
use App\Models\Document;
use App\Models\User;
use App\Services\Documents\DocumentFinalizer;
use App\Services\Documents\DocumentStateMachine;
use App\Services\Documents\Pdf\DocumentPdfRenderer;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use RuntimeException;
use Tests\TestCase;

class FinalizeTest extends TestCase
{
    use DatabaseMigrations;

    /**
     * @var list<string>
     */
    private array $tempDirs = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        Storage::fake('private');
    }

    protected function tearDown(): void
    {
        foreach ($this->tempDirs as $dir) {
            $this->deleteDirectory($dir);
        }

        $this->tempDirs = [];

        parent::tearDown();
    }

    public function test_finalkan_invoice_draft_membuat_nomor_snapshot_pdf_status_dan_idempoten(): void
    {
        $admin = $this->admin();
        [$client, $contact] = $this->clientWithContact('Klinik Sehat');
        $document = $this->createInvoiceDraft($admin, $client, $contact);
        $this->recordPayment($document->id, 200_000, '2026-12-12', 'transfer');

        $this->actingAs($admin)
            ->get("/dokumen/{$document->id}")
            ->assertOk()
            ->assertInertia(function ($page) use ($document) {
                $page->component('Documents/Show');
                $props = $page->toArray()['props'];

                $this->assertSame($document->id, $props['document']['id']);
                $this->assertSame('Draft', $props['document']['display_number']);
                $this->assertSame('Draft', $props['document']['status']);
                $this->assertTrue($props['document']['is_draft']);
                $this->assertTrue($props['document']['can_finalize']);
                $this->assertSame('001/VC/XII/2026', $props['next_number']);
                $this->assertSame('Klinik Sehat', $props['document']['client']['name']);
                $this->assertSame(575_000, $props['totals']['total']);
                $this->assertSame(200_000, $props['payment_summary']['net']);
                $this->assertSame(375_000, $props['payment_summary']['remaining']);
                $this->assertCount(3, $props['items']);
                $this->assertCount(1, $props['payments']);
                $this->assertArrayNotHasKey('snapshots', $props);
                $this->assertArrayNotHasKey('data', $props['document']);
            });

        $response = $this->actingAs($admin)->post("/dokumen/{$document->id}/finalkan");
        $response->assertRedirect("/dokumen/{$document->id}");
        $response->assertSessionHas('status', 'Dokumen berhasil difinalkan.');

        $fresh = $document->fresh();
        $this->assertSame('001/VC/XII/2026', $fresh?->number);
        $this->assertSame('Dibayar sebagian', $fresh?->status?->value);
        $this->assertSame(2, $fresh?->version);
        $this->assertNull($fresh?->unlocked_at);

        $snapshots = DB::table('document_snapshots')->where('document_id', $document->id)->get();
        $this->assertCount(1, $snapshots);
        $snapshot = $snapshots->first();
        $this->assertSame(2, (int) $snapshot->version);
        $expectedPath = "documents/final/{$document->id}/v2.pdf";
        $this->assertSame($expectedPath, $snapshot->pdf_path);

        $data = json_decode((string) $snapshot->data, true, 512, JSON_THROW_ON_ERROR);
        $this->assertSame(1, $data['schema_version']);
        $this->assertMatchesRegularExpression('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}Z$/', $data['captured_at']);
        $this->assertSame('invoice', $data['type']);
        $this->assertSame('INVOICE', $data['title']);
        $this->assertSame('001/VC/XII/2026', $data['document']['number']);
        $this->assertSame('Dibayar sebagian', $data['document']['status']);
        $this->assertSame('2026-12-10', $data['document']['issued_on']);
        $this->assertSame('2026-12-17', $data['document']['due_on']);
        $this->assertSame('Klinik Sehat', $data['document']['client']['name']);
        $this->assertSame('Budi', $data['document']['contact']['name']);
        $this->assertCount(3, $data['items']);
        $this->assertSame([0, 1, 2], array_column($data['items'], 'position'));
        $this->assertSame(600_000, $data['totals']['subtotal']);
        $this->assertSame(25_000, $data['totals']['discount']);
        $this->assertSame(0, $data['totals']['tax']);
        $this->assertSame(575_000, $data['totals']['total']);
        $this->assertSame('Lima ratus tujuh puluh lima ribu rupiah', $data['totals']['terbilang']);
        $this->assertSame('VesaComputer', $data['profile']['name']);
        $this->assertArrayHasKey('bank_account', $data['profile']);
        $this->assertCount(1, $data['payments']);
        $this->assertSame(200_000, $data['payments'][0]['amount']);
        $this->assertSame('DP', $data['payments'][0]['label']);
        $this->assertSame('transfer', $data['payments'][0]['method']);
        $this->assertSame(200_000, $data['payment_summary']['net']);
        $this->assertSame(375_000, $data['payment_summary']['remaining']);

        $this->assertSame(1, DB::table('audit_logs')->where('action', 'finalized')->where('entry_id', $document->id)->count());
        $this->assertSame(1, (int) DB::table('document_counters')->where('type', 'invoice')->where('year', 2026)->value('last_number'));

        $stored = Storage::disk('private')->get($expectedPath);
        $this->assertIsString($stored);
        $this->assertStringStartsWith('%PDF-', $stored);

        $first = $this->actingAs($admin)->get("/dokumen/{$document->id}/pdf");
        $first->assertOk();
        $this->assertSame('application/pdf', $first->headers->get('Content-Type'));
        $firstBytes = $first->streamedContent();

        $second = $this->actingAs($admin)->get("/dokumen/{$document->id}/pdf");
        $second->assertOk();
        $secondBytes = $second->streamedContent();

        $this->assertSame($stored, $firstBytes);
        $this->assertSame($firstBytes, $secondBytes);

        $again = $this->actingAs($admin)->post("/dokumen/{$document->id}/finalkan");
        $again->assertRedirect("/dokumen/{$document->id}");
        $again->assertSessionHas('status', 'Dokumen sudah difinalkan.');

        $this->assertSame(1, DB::table('document_snapshots')->where('document_id', $document->id)->count());
        $this->assertSame('001/VC/XII/2026', $document->fresh()?->number);
        $this->assertSame(2, $document->fresh()?->version);
        $this->assertSame(1, (int) DB::table('document_counters')->where('type', 'invoice')->where('year', 2026)->value('last_number'));

        $this->actingAs($admin)
            ->get("/dokumen/{$document->id}")
            ->assertOk()
            ->assertInertia(function ($page) {
                $props = $page->toArray()['props'];
                $this->assertSame('001/VC/XII/2026', $props['document']['number']);
                $this->assertSame('Dibayar sebagian', $props['document']['status']);
                $this->assertFalse($props['document']['can_finalize']);
                $this->assertTrue($props['document']['locked']);
                $this->assertNull($props['next_number']);
                $this->assertCount(2, $props['versions']);
                $this->assertSame(2, $props['versions'][0]['version']);
                $this->assertSame('Difinalkan', $props['versions'][0]['label']);
                $this->assertSame(1, $props['versions'][1]['version']);
                $this->assertSame('Draft dibuat', $props['versions'][1]['label']);
            });
    }

    public function test_unduh_pdf_draft_mengalirkan_pratinjau_tanpa_menyimpan_snapshot(): void
    {
        $admin = $this->admin();
        [$client, $contact] = $this->clientWithContact('Klinik Sehat');
        $document = $this->createInvoiceDraft($admin, $client, $contact);

        $response = $this->actingAs($admin)->get("/dokumen/{$document->id}/pdf");
        $response->assertOk();
        $this->assertSame('application/pdf', $response->headers->get('Content-Type'));
        $bytes = $response->streamedContent();

        $this->assertStringStartsWith('%PDF-', $bytes);
        $this->assertSame(0, DB::table('document_snapshots')->where('document_id', $document->id)->count());
        $this->assertSame([], Storage::disk('private')->allFiles("documents/final/{$document->id}"));
        $this->assertSame('Draft', $document->fresh()?->status?->value);
        $this->assertNull($document->fresh()?->number);
    }

    public function test_renderer_gagal_tidak_memakai_nomor_menyisakan_draft_dan_kompensasi_berkas(): void
    {
        $admin = $this->admin();
        [$client, $contact] = $this->clientWithContact('Klinik Sehat');

        $this->app->instance(DocumentPdfRenderer::class, new class implements DocumentPdfRenderer
        {
            public function render(array $payload): string
            {
                throw new RuntimeException('rahasia teknis renderer');
            }
        });

        $first = $this->createInvoiceDraft($admin, $client, $contact);
        $failed = $this->actingAs($admin)->post("/dokumen/{$first->id}/finalkan");
        $failed->assertStatus(302);
        $failed->assertSessionHasErrors('document');

        $message = (string) session('errors')->first('document');
        $this->assertStringNotContainsString('rahasia teknis', $message);
        $this->assertSame('Dokumen gagal difinalkan. Silakan coba lagi.', $message);

        $this->assertSame('Draft', $first->fresh()?->status?->value);
        $this->assertNull($first->fresh()?->number);
        $this->assertSame(1, $first->fresh()?->version);
        $this->assertSame(0, DB::table('document_snapshots')->where('document_id', $first->id)->count());
        $this->assertSame(0, DB::table('document_counters')->where('type', 'invoice')->where('year', 2026)->count());
        $this->assertSame([], Storage::disk('private')->allFiles('documents/final'));
        $this->assertSame(0, DB::table('audit_logs')->where('action', 'finalized')->count());

        $this->app->instance(DocumentPdfRenderer::class, new class implements DocumentPdfRenderer
        {
            public function render(array $payload): string
            {
                return "%PDF-1.4\n% final pdf\n";
            }
        });

        $second = $this->createInvoiceDraft($admin, $client, $contact);
        $secondResult = app(DocumentFinalizer::class)
            ->finalize((int) $second->id, 'admin@contoh.test');

        $this->assertFalse($secondResult->alreadyFinalized);
        $this->assertSame('001/VC/XII/2026', $secondResult->number);
        $this->assertSame('001/VC/XII/2026', $second->fresh()?->number);
        $this->assertSame(1, DB::table('document_snapshots')->where('document_id', $second->id)->count());
        $this->assertSame(1, (int) DB::table('document_counters')->where('type', 'invoice')->where('year', 2026)->value('last_number'));
        $this->assertSame('Draft', $first->fresh()?->status?->value);
        $this->assertNull($first->fresh()?->number);

        $this->app->instance(DocumentStateMachine::class, new class extends DocumentStateMachine
        {
            public function finalize(int $documentId, string $number, array $data, ?string $pdfPath, string $actor): void
            {
                throw new RuntimeException('rahasia teknis fungsi db');
            }
        });

        $third = $this->createInvoiceDraft($admin, $client, $contact);
        $caught = null;

        try {
            app(DocumentFinalizer::class)->finalize((int) $third->id, 'admin@contoh.test');
        } catch (RuntimeException $exception) {
            $caught = $exception;
        }

        $this->assertInstanceOf(RuntimeException::class, $caught);
        $this->assertSame('Draft', $third->fresh()?->status?->value);
        $this->assertNull($third->fresh()?->number);
        $this->assertSame(1, $third->fresh()?->version);
        $this->assertSame(0, DB::table('document_snapshots')->where('document_id', $third->id)->count());
        $this->assertSame(1, (int) DB::table('document_counters')->where('type', 'invoice')->where('year', 2026)->value('last_number'));
        $this->assertFalse(Storage::disk('private')->exists("documents/final/{$third->id}/v2.pdf"));
        $this->assertSame([], Storage::disk('private')->allFiles("documents/final/{$third->id}"));
        $this->assertSame(1, DB::table('audit_logs')->where('action', 'finalized')->count());
    }

    public function test_non_admin_ditolak_403_untuk_finalkan_unduh_dan_detail(): void
    {
        $admin = $this->admin();
        $developer = $this->developer();
        [$client, $contact] = $this->clientWithContact('Klinik Sehat');
        $document = $this->createInvoiceDraft($admin, $client, $contact);

        $this->actingAs($developer)->post("/dokumen/{$document->id}/finalkan")->assertForbidden();
        $this->actingAs($developer)->get("/dokumen/{$document->id}/pdf")->assertForbidden();
        $this->actingAs($developer)->get("/dokumen/{$document->id}")->assertForbidden();

        $this->assertSame('Draft', $document->fresh()?->status?->value);
        $this->assertNull($document->fresh()?->number);
        $this->assertSame(0, DB::table('document_snapshots')->count());

        auth()->logout();
        $this->post("/dokumen/{$document->id}/finalkan")->assertRedirect('/login');
    }

    public function test_dua_permintaan_finalkan_paralel_untuk_dokumen_sama_tepat_satu_sukses(): void
    {
        $client = $this->directClient();
        $documentId = $this->directInvoiceDraft($client, 100_000);
        $storageRoot = $this->tempStorageRoot();

        $processes = [];

        for ($index = 0; $index < 2; $index++) {
            $processes[] = $this->startFinalizeChild($documentId, $storageRoot, microtime(true) + 2.0);
        }

        $results = $this->collectChildren($processes);

        $this->assertCount(2, $results);
        $successes = array_values(array_filter($results, static fn (array $row): bool => $row['already'] === false));
        $skipped = array_values(array_filter($results, static fn (array $row): bool => $row['already'] === true));

        $this->assertCount(1, $successes, 'Tepat satu proses harus berhasil memfinalkan.');
        $this->assertCount(1, $skipped, 'Proses kedua harus melihat dokumen sudah difinalkan.');
        $this->assertSame('001/VC/XII/2026', $successes[0]['number']);
        $this->assertSame($successes[0]['number'], $skipped[0]['number']);
        $this->assertSame('Terkirim', $successes[0]['status']);

        $document = Document::query()->findOrFail($documentId);
        $this->assertSame('001/VC/XII/2026', $document->number);
        $this->assertSame('Terkirim', $document->status?->value);
        $this->assertSame(2, $document->version);
        $this->assertSame(1, DB::table('document_snapshots')->where('document_id', $documentId)->count());
        $this->assertSame(1, (int) DB::table('document_counters')->where('type', 'invoice')->where('year', 2026)->value('last_number'));
        $this->assertSame(1, DB::table('audit_logs')->where('action', 'finalized')->where('entry_id', $documentId)->count());
        $this->assertFileExists($storageRoot.DIRECTORY_SEPARATOR.'documents'.DIRECTORY_SEPARATOR.'final'.DIRECTORY_SEPARATOR.$documentId.DIRECTORY_SEPARATOR.'v2.pdf');
        $this->assertCount(1, $this->filesUnder($storageRoot.DIRECTORY_SEPARATOR.'documents'.DIRECTORY_SEPARATOR.'final'));
    }

    public function test_finalisasi_paralel_dua_puluh_draft_menghasilkan_nomor_unik_berurutan(): void
    {
        $client = $this->directClient();
        $documentIds = [];

        for ($index = 0; $index < 20; $index++) {
            $documentIds[] = $this->directInvoiceDraft($client, 100_000);
        }

        $storageRoot = $this->tempStorageRoot();
        $startAt = microtime(true) + 3.0;
        $processes = [];

        foreach ($documentIds as $documentId) {
            $processes[] = $this->startFinalizeChild($documentId, $storageRoot, $startAt);
        }

        $results = $this->collectChildren($processes);

        $this->assertCount(20, $results);

        foreach ($results as $row) {
            $this->assertFalse($row['already']);
            $this->assertSame('Terkirim', $row['status']);
        }

        $numbers = array_map(static fn (array $row): string => (string) $row['number'], $results);
        $this->assertCount(20, array_unique($numbers));

        $expected = [];

        for ($index = 1; $index <= 20; $index++) {
            $expected[] = str_pad((string) $index, 3, '0', STR_PAD_LEFT).'/VC/XII/2026';
        }

        $sorted = $numbers;
        sort($sorted, SORT_STRING);
        $this->assertSame($expected, $sorted);

        $this->assertSame(20, Document::query()->whereIn('id', $documentIds)->whereNotNull('number')->count());
        $this->assertSame(20, DB::table('document_snapshots')->whereIn('document_id', $documentIds)->count());
        $this->assertSame(20, DB::table('audit_logs')->where('action', 'finalized')->whereIn('entry_id', $documentIds)->count());
        $this->assertSame(20, (int) DB::table('document_counters')->where('type', 'invoice')->where('year', 2026)->value('last_number'));
        $this->assertCount(20, $this->filesUnder($storageRoot.DIRECTORY_SEPARATOR.'documents'.DIRECTORY_SEPARATOR.'final'));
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

    private function createInvoiceDraft(User $admin, Client $client, Contact $contact): Document
    {
        $payload = [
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
        ];

        $this->actingAs($admin)->post('/dokumen', $payload)->assertRedirect();

        return Document::query()->latest('id')->firstOrFail();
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

    private function directClient(): int
    {
        return (int) DB::table('clients')->insertGetId([
            'type' => 'perorangan',
            'name' => 'Klien Paralel',
            'address' => 'Jl. Melati 7',
            'default_due_days' => 7,
            'updated_at' => now(),
        ]);
    }

    private function directInvoiceDraft(int $clientId, int $unitPrice): int
    {
        $documentId = (int) DB::table('documents')->insertGetId([
            'type' => 'invoice',
            'number' => null,
            'client_id' => $clientId,
            'contact_id' => null,
            'schedule_id' => null,
            'source_quote_id' => null,
            'subject' => 'Servis paralel',
            'job_location' => null,
            'issued_on' => '2026-12-10',
            'due_on' => '2026-12-17',
            'discount' => 0,
            'tax_percent' => 0,
            'total' => $unitPrice,
            'status' => 'Draft',
            'version' => 1,
            'work_completed_on' => '2026-12-09',
            'valid_until' => null,
            'estimated_days' => null,
            'payment_terms' => null,
            'warranty' => null,
            'notes' => null,
            'unlocked_at' => null,
            'unlocked_by' => null,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        DB::table('document_items')->insert([
            'document_id' => $documentId,
            'type' => 'jasa',
            'description' => 'Servis laptop',
            'qty' => 1,
            'unit' => 'unit',
            'unit_price' => $unitPrice,
            'position' => 0,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        return $documentId;
    }

    private function tempStorageRoot(): string
    {
        $dir = sys_get_temp_dir().DIRECTORY_SEPARATOR.'vesa-finalize-'.bin2hex(random_bytes(6));
        mkdir($dir, 0777, true);
        $this->tempDirs[] = $dir;

        return $dir;
    }

    /**
     * @return array{0: resource, 1: array<int, resource>}
     */
    private function startFinalizeChild(int $documentId, string $storageRoot, float $startAt): array
    {
        $db = config('database.connections.pgsql');
        $env = [
            'APP_ENV' => 'testing',
            'APP_KEY' => config('app.key'),
            'APP_DEBUG' => 'false',
            'DB_CONNECTION' => 'pgsql',
            'DB_HOST' => (string) $db['host'],
            'DB_PORT' => (string) $db['port'],
            'DB_DATABASE' => (string) $db['database'],
            'DB_USERNAME' => (string) $db['username'],
            'DB_PASSWORD' => (string) ($db['password'] ?? ''),
            'CACHE_STORE' => 'array',
            'SESSION_DRIVER' => 'array',
            'QUEUE_CONNECTION' => 'sync',
            'PHP_INI_SCAN_DIR' => (string) getenv('PHP_INI_SCAN_DIR'),
        ];

        $payload = json_encode([
            'env' => $env,
            'start_at' => $startAt,
            'document_id' => $documentId,
            'actor' => 'admin@contoh.test',
            'storage_root' => $storageRoot,
            'fake_pdf' => true,
        ], JSON_THROW_ON_ERROR);

        $script = base_path('tests/Support/finalize-child.php');
        $pipes = [];
        $process = proc_open(
            [PHP_BINARY, $script, $payload],
            [
                0 => ['pipe', 'r'],
                1 => ['pipe', 'w'],
                2 => ['pipe', 'w'],
            ],
            $pipes,
            base_path(),
            null,
            ['bypass_shell' => true],
        );

        $this->assertIsResource($process);
        fclose($pipes[0]);

        return [$process, $pipes];
    }

    /**
     * @param  list<array{0: resource, 1: array<int, resource>}>  $processes
     * @return list<array{already: bool, number: string, status: string, version: int, pdf_path: string|null}>
     */
    private function collectChildren(array $processes): array
    {
        $results = [];

        foreach ($processes as [$process, $pipes]) {
            $stdout = stream_get_contents($pipes[1]);
            $stderr = stream_get_contents($pipes[2]);
            fclose($pipes[1]);
            fclose($pipes[2]);
            $exitCode = proc_close($process);
            $this->assertSame(0, $exitCode, "Child gagal: {$stderr}");

            $decoded = json_decode(trim((string) $stdout), true, 512, JSON_THROW_ON_ERROR);
            $this->assertIsArray($decoded);
            $results[] = $decoded;
        }

        return $results;
    }

    /**
     * @return list<string>
     */
    private function filesUnder(string $dir): array
    {
        if (! is_dir($dir)) {
            return [];
        }

        $files = [];
        $iterator = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS),
        );

        foreach ($iterator as $file) {
            if ($file->isFile()) {
                $files[] = $file->getPathname();
            }
        }

        return $files;
    }

    private function deleteDirectory(string $dir): void
    {
        if (! is_dir($dir)) {
            return;
        }

        $iterator = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::CHILD_FIRST,
        );

        foreach ($iterator as $item) {
            if ($item->isDir()) {
                @rmdir($item->getPathname());
            } else {
                @unlink($item->getPathname());
            }
        }

        @rmdir($dir);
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
