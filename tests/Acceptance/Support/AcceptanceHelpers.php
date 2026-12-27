<?php

namespace Tests\Acceptance\Support;

use App\Enums\EntryType;
use App\Exceptions\Replay\ReplayUnavailableException;
use App\Models\BusinessProfile;
use App\Models\Client;
use App\Models\Contact;
use App\Models\Document;
use App\Models\Expense;
use App\Models\IncomingMessage;
use App\Models\Schedule;
use App\Models\User;
use App\Services\Audit\EntryWriter;
use App\Services\Conflicts\Detection\ContentHash;
use App\Services\Documents\DocumentFinalizer;
use App\Services\Documents\Pdf\DocumentPdfRenderer;
use App\Services\Parser\Ai\AiParseRequest;
use App\Services\Parser\Ai\AiParseResult;
use App\Services\Parser\Ai\AiParser;
use App\Services\Parser\Ai\AiUnavailableException;
use App\Services\Parser\Ai\FakeAiParser;
use App\Services\Parser\Ai\ParseResultSchema;
use App\Services\Parser\Decision\Decision;
use App\Services\Parser\Decision\DecisionEngine;
use App\Services\Parser\Decision\ParsedEntry;
use App\Services\Parser\Decision\SimilarityDetector;
use App\Services\Parser\Header\ConversationHeaderParser;
use App\Services\Parser\Header\HeaderContext;
use App\Services\Parser\Text\MaskContext;
use App\Services\Parser\Text\MaskedConversation;
use App\Services\Parser\Text\Masker;
use App\Services\Parser\Time\ConversationContext;
use App\Services\Replay\ReplayPreview;
use App\Services\Replay\ReplayService;
use App\Services\Telegram\MessageProcessor;
use App\Services\Telegram\Pipeline\MessagePipeline;
use App\Support\Wib;
use Database\Seeders\BusinessProfileSeeder;
use Database\Seeders\SettingsSeeder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use RuntimeException;
use Symfony\Component\Process\Process;

trait AcceptanceHelpers
{
    /**
     * Menjalankan alur parser secara offline: header -> masker -> AI palsu -> mesin keputusan.
     *
     * @param  list<array<string, mixed>>  $entries
     * @return array{decision: Decision, masked: MaskedConversation}
     */
    protected function decide(
        string $raw,
        array $entries,
        string $receivedAtWib,
        array $technicianNames = ['Teknisi'],
        ?SimilarityDetector $detector = null,
    ): array {
        $receivedAt = Wib::parse($receivedAtWib)->setTimezone('UTC');
        $conversation = app(ConversationHeaderParser::class)->parse(
            $raw,
            new HeaderContext($receivedAt, $technicianNames),
        );
        $masked = app(Masker::class)->maskForAi($conversation, new MaskContext);
        $fake = new FakeAiParser(app(ParseResultSchema::class), [
            FakeAiParser::keyFor($masked) => ['entries' => $entries],
        ]);
        $result = $fake->parse(new AiParseRequest(
            $masked,
            Wib::fromUtc($receivedAt)->startOfDay(),
        ));
        $parsed = ParsedEntry::fromAiParseResult($result, $masked->placeholders);
        $ctx = ConversationContext::fromConversation($conversation, $receivedAt);

        if ($detector !== null) {
            $ctx = new ConversationContext(
                $ctx->bubbleDatesWib,
                $ctx->receivedAtWib,
                $ctx->todayWib,
                $ctx->hasHeader,
                $ctx->bubbleRoles,
                $detector,
            );
        }

        return [
            'decision' => app(DecisionEngine::class)->decide($parsed, $ctx),
            'masked' => $masked,
        ];
    }

    protected function parseResult(int $messageId): int
    {
        return (int) DB::table('parse_results')->insertGetId([
            'message_id' => $messageId,
            'result' => json_encode(['entries' => []], JSON_THROW_ON_ERROR),
            'masked_text' => null,
            'confidence' => 0.9,
            'created_at' => now('UTC'),
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    protected function textUpdate(int $updateId, int $telegramId, string $text): array
    {
        return [
            'update_id' => $updateId,
            'message' => [
                'message_id' => $updateId,
                'from' => ['id' => $telegramId, 'first_name' => 'Budi'],
                'chat' => ['id' => $telegramId, 'type' => 'private'],
                'date' => 1_797_000_000,
                'text' => $text,
            ],
        ];
    }

    protected function hashFor(string $raw): string
    {
        return ContentHash::hash($raw);
    }

    /**
     * @param  array<string, mixed>  $entry
     * @return array{0: Schedule, 1: IncomingMessage}
     */
    protected function createScheduleViaMessage(
        string $raw,
        array $entry,
        int $messageId = 101,
        ?string $hash = null,
    ): array {
        $hash ??= $this->hashFor($raw);
        $this->bindAi([$raw => $entry]);
        $message = $this->incoming([
            'raw_text' => $raw,
            'content_hash' => $hash,
            'message_id' => $messageId,
            'received_at' => now('UTC')->format('Y-m-d H:i:sP'),
        ]);
        $this->process($message);
        $schedule = Schedule::query()->orderByDesc('id')->firstOrFail();

        return [$schedule, $message->fresh()];
    }

    /**
     * @param  array<string, mixed>  $entry
     * @return array{0: Expense, 1: IncomingMessage}
     */
    protected function createExpenseViaMessage(
        string $raw,
        array $entry,
        int $messageId = 201,
        ?string $hash = null,
    ): array {
        $hash ??= $this->hashFor($raw);
        $this->bindAi([$raw => $entry]);
        $message = $this->incoming([
            'raw_text' => $raw,
            'content_hash' => $hash,
            'message_id' => $messageId,
            'received_at' => now('UTC')->format('Y-m-d H:i:sP'),
        ]);
        $this->process($message);
        $expense = Expense::query()->orderByDesc('id')->firstOrFail();

        return [$expense, $message->fresh()];
    }

    /**
     * @param  array<string, mixed>  $entry
     */
    protected function previewSchedule(
        Schedule $schedule,
        string $raw,
        array $entry,
        string $actor = 'admin@contoh.test',
    ): ReplayPreview {
        $this->bindAi([$raw => $entry]);

        return app(ReplayService::class)->preview(EntryType::Schedule, (int) $schedule->id, $actor);
    }

    /**
     * @param  array<string, mixed>  $overrides
     */
    protected function failedMessage(string $raw, array $overrides = []): IncomingMessage
    {
        return $this->incoming(array_merge([
            'status' => 'gagal',
            'raw_text' => $raw,
            'content_hash' => $this->hashFor($raw),
            'attempts' => 3,
            'last_error' => 'header_tidak_valid',
            'message_id' => 700,
            'received_at' => now('UTC')->format('Y-m-d H:i:sP'),
        ], $overrides));
    }

    /**
     * @param  array<string, mixed>  $changes
     */
    protected function manualEdit(Schedule $schedule, array $changes): Schedule
    {
        $updated = app(EntryWriter::class)->update(
            $schedule->fresh(),
            (int) $schedule->fresh()->version,
            $changes,
            'admin@contoh.test',
            'admin',
        );

        return $updated->fresh();
    }

    /**
     * @return array<string, mixed>
     */
    protected function changedScheduleEntry(): array
    {
        return $this->scheduleEntry([
            'waktu' => ['teks' => 'jam 11', 'bubble_index' => 0],
            'masalah' => 'masalah baru',
            'lokasi' => 'Jl. Baru 2',
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    protected function parseResultMeta(int $parseResultId): array
    {
        $raw = DB::table('parse_results')->where('id', $parseResultId)->value('result');
        $decoded = is_string($raw) ? json_decode($raw, true, 512, JSON_THROW_ON_ERROR) : $raw;

        return is_array($decoded) && is_array($decoded['_replay'] ?? null)
            ? $decoded['_replay']
            : [];
    }

    protected function assertReplayThrows(string $expectedClass, callable $callback, ?string $expectedMessage = null): \Throwable
    {
        try {
            $callback();
        } catch (\Throwable $exception) {
            $this->assertInstanceOf($expectedClass, $exception);

            if ($expectedMessage !== null) {
                $this->assertSame($expectedMessage, $exception->getMessage());
            }

            return $exception;
        }

        $this->fail("Diharapkan {$expectedClass} dilempar.");
    }

    protected function bindPipeline(callable $callback): void
    {
        $this->app->instance(MessagePipeline::class, new class($callback) implements MessagePipeline
        {
            public function __construct(private readonly mixed $callback) {}

            public function process(IncomingMessage $message): void
            {
                ($this->callback)($message);
            }
        });
    }

    protected function bindUnavailableAi(): void
    {
        $this->app->instance(AiParser::class, new class implements AiParser
        {
            public function parse(AiParseRequest $request): AiParseResult
            {
                throw new AiUnavailableException;
            }
        });
        $this->flushRouteControllers();
    }

    protected function bindRenderer(?callable $fail = null): void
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
    protected function clientWithContact(string $name): array
    {
        $client = Client::query()->firstOrCreate(
            ['name' => $name],
            ['type' => 'perorangan', 'address' => 'Jl. Melati No. 7', 'default_due_days' => 7],
        );
        $contact = Contact::query()->firstOrCreate(['name' => 'Budi']);
        $client->contacts()->syncWithoutDetaching([$contact->id]);

        return [$client, $contact];
    }

    /**
     * @param  array<string, mixed>  $overrides
     * @return array<string, mixed>
     */
    protected function invoicePayload(Client $client, Contact $contact, array $overrides = []): array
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
     * @param  array<string, mixed>  $overrides
     */
    protected function createInvoiceDraft(User $admin, Client $client, Contact $contact, array $overrides = []): Document
    {
        $this->actingAs($admin)->post('/dokumen', $this->invoicePayload($client, $contact, $overrides))->assertRedirect();

        return Document::query()->latest('id')->firstOrFail();
    }

    protected function finalizeInvoice(Document $document, User $admin): void
    {
        $this->actingAs($admin)
            ->post("/dokumen/{$document->id}/finalkan")
            ->assertRedirect("/dokumen/{$document->id}");

        $document->refresh();
    }

    /**
     * @param  array<string, mixed>  $overrides
     * @return array<string, mixed>
     */
    protected function paymentPayload(array $overrides = []): array
    {
        return array_merge([
            'paid_on' => '2026-12-18',
            'amount' => '200000',
            'method' => 'transfer',
            'notes' => '',
            'as_overpayment' => false,
            'confirm_similar' => false,
        ], $overrides);
    }

    /**
     * @param  array<string, mixed>  $overrides
     */
    protected function postPayment(User $admin, Document $invoice, array $overrides = []): \Illuminate\Testing\TestResponse
    {
        return $this->actingAs($admin)->post(
            "/dokumen/{$invoice->id}/pembayaran",
            $this->paymentPayload($overrides),
        );
    }

    protected function directClient(): int
    {
        return (int) DB::table('clients')->insertGetId([
            'type' => 'perorangan',
            'name' => 'Klien Paralel '.bin2hex(random_bytes(3)),
            'address' => 'Jl. Melati 7',
            'default_due_days' => 7,
            'updated_at' => now(),
        ]);
    }

    protected function directInvoiceDraft(int $clientId, int $unitPrice): int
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

    /**
     * @var list<string>
     */
    private array $acceptanceTempDirs = [];

    protected function acceptanceTempDir(string $prefix = 'vesa-acc'): string
    {
        $dir = sys_get_temp_dir().DIRECTORY_SEPARATOR.$prefix.'-'.bin2hex(random_bytes(6));

        if (! @mkdir($dir, 0700, true) && ! is_dir($dir)) {
            throw new RuntimeException('Direktori sementara tes tidak dapat dibuat.');
        }

        $this->acceptanceTempDirs[] = $dir;

        return $dir;
    }

    protected function cleanupAcceptanceTempDirs(): void
    {
        foreach ($this->acceptanceTempDirs as $dir) {
            $this->removeDirectory($dir);
        }

        $this->acceptanceTempDirs = [];
    }

    /**
     * @return array{0: resource, 1: array<int, resource>}
     */
    protected function startFinalizeChild(int $documentId, string $storageRoot, float $startAt): array
    {
        $payload = json_encode([
            'env' => $this->childEnv(),
            'start_at' => $startAt,
            'test_now' => \Illuminate\Support\Carbon::getTestNow()?->toIso8601String(),
            'document_id' => $documentId,
            'actor' => 'admin@contoh.test',
            'storage_root' => $storageRoot,
            'fake_pdf' => true,
        ], JSON_THROW_ON_ERROR);

        $script = base_path('tests/Support/finalize-child.php');
        $pipes = [];
        $process = proc_open(
            [PHP_BINARY, $script, $payload],
            [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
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
    protected function collectChildren(array $processes): array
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
    protected function filesUnder(string $dir): array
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
                $files[] = str_replace('\\', '/', $file->getPathname());
            }
        }

        sort($files);

        return $files;
    }

    protected function removeDirectory(string $directory): void
    {
        if (! is_dir($directory)) {
            return;
        }

        $iterator = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($directory, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::CHILD_FIRST,
        );

        foreach ($iterator as $file) {
            if ($file->isDir() && ! $file->isLink()) {
                @rmdir($file->getPathname());
            } else {
                @unlink($file->getPathname());
            }
        }

        @rmdir($directory);
    }

    // ------------------------------------------------------------------
    // Helper ekspor/restore (tidak memakai trait Feature agar tidak bentrok)
    // ------------------------------------------------------------------

    /**
     * @return array{0: string, 1: string} [path berkas identitas, kunci publik]
     */
    protected function generateAgeKey(): array
    {
        $dir = $this->acceptanceTempDir('vesa-age');
        $identity = $dir.DIRECTORY_SEPARATOR.'identity.txt';

        $process = new Process([$this->exportBinary('age_keygen'), '-o', $identity]);
        $process->setTimeout(30);
        $process->run();

        if (! $process->isSuccessful() || ! is_file($identity)) {
            throw new RuntimeException('age-keygen gagal: '.$process->getErrorOutput());
        }

        @chmod($identity, 0600);
        $contents = (string) file_get_contents($identity);

        if (preg_match('/^# public key: (age1[0-9a-z]+)$/m', $contents, $matches) !== 1) {
            throw new RuntimeException('Kunci publik age tidak ditemukan di berkas identitas.');
        }

        return [$identity, $matches[1]];
    }

    protected function exportBinary(string $name): string
    {
        return (string) config("vesa.export.binaries.{$name}", $name);
    }

    /**
     * @return array{0: string, 1: string}
     */
    protected function configureAgeEncryption(): array
    {
        [$identity, $recipient] = $this->generateAgeKey();

        config([
            'vesa.export.encryption' => 'age',
            'vesa.export.age_recipient' => $recipient,
        ]);

        return [$identity, $recipient];
    }

    protected function exportBinariesAvailable(): bool
    {
        foreach (['age', 'age_keygen', 'pg_dump', 'pg_restore', 'tar'] as $name) {
            $binary = $this->exportBinary($name);

            if (! $this->binaryExists($binary)) {
                return false;
            }
        }

        return true;
    }

    protected function binaryExists(string $binary): bool
    {
        if (str_contains($binary, DIRECTORY_SEPARATOR) || str_contains($binary, '/')) {
            return is_file($binary) && is_executable($binary);
        }

        $paths = explode(PATH_SEPARATOR, (string) getenv('PATH'));

        foreach ($paths as $path) {
            $candidate = rtrim($path, '\\/').DIRECTORY_SEPARATOR.$binary;

            if (is_file($candidate) || is_file($candidate.'.exe')) {
                return true;
            }
        }

        return false;
    }

    /**
     * @return array{document_id: int, client_id: int, pdf_path: string, pdf_bytes: string, pdf_sha256: string, logo_path: string, logo_bytes: string, old_asset_path: string, old_asset_bytes: string}
     */
    protected function seedExportFixtures(): array
    {
        $this->seed(SettingsSeeder::class);
        $this->seed(BusinessProfileSeeder::class);

        $admin = User::query()->where('email', 'admin@contoh.test')->first() ?? $this->admin();

        $logoBytes = base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mP8z8BQDwAEhQGAhKmMIQAAAABJRU5ErkJggg==');
        $oldAssetBytes = base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mNk+A8AAQUBAScY42YAAAAASUVORK5CYII=');

        $logoPath = 'business-assets/'.str_repeat('a', 64).'.png';
        $oldAssetPath = 'business-assets/'.str_repeat('b', 64).'.png';

        Storage::disk('private')->put($logoPath, $logoBytes);
        Storage::disk('private')->put($oldAssetPath, $oldAssetBytes);

        $profile = BusinessProfile::query()->findOrFail(1);
        $profile->forceFill([
            'name' => 'VesaComputer Uji',
            'logo_path' => $logoPath,
            'stamp_path' => $oldAssetPath,
        ])->save();

        [$document, $pdfPath, $pdfBytes] = $this->finalizeExportInvoice($admin, 'Klinik Sehat');

        return [
            'document_id' => (int) $document->id,
            'client_id' => (int) $document->client_id,
            'pdf_path' => $pdfPath,
            'pdf_bytes' => $pdfBytes,
            'pdf_sha256' => hash('sha256', $pdfBytes),
            'logo_path' => $logoPath,
            'logo_bytes' => $logoBytes,
            'old_asset_path' => $oldAssetPath,
            'old_asset_bytes' => $oldAssetBytes,
        ];
    }

    /**
     * @return array{0: Document, 1: string, 2: string}
     */
    protected function finalizeExportInvoice(User $admin, string $clientName): array
    {
        $this->bindRenderer();

        [$client, $contact] = $this->clientWithContact($clientName);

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
            ],
        ];

        $this->actingAs($admin)->post('/dokumen', $payload)->assertRedirect();

        $document = Document::query()->latest('id')->firstOrFail();
        $result = app(DocumentFinalizer::class)->finalize((int) $document->id, (string) $admin->email);
        $pdfBytes = Storage::disk('private')->get($result->pdfPath);

        if (! is_string($pdfBytes)) {
            throw new RuntimeException('PDF final tidak ditemukan di disk privat.');
        }

        return [$document->fresh() ?? $document, $result->pdfPath, $pdfBytes];
    }

    protected function extractExportArchive(string $archivePath, string $identityPath): string
    {
        $work = $this->acceptanceTempDir('vesa-extract');
        $tarPath = $work.DIRECTORY_SEPARATOR.'archive.tar';
        $extractDir = $work.DIRECTORY_SEPARATOR.'extract';

        if (! @mkdir($extractDir, 0700, true) && ! is_dir($extractDir)) {
            throw new RuntimeException('Direktori ekstraksi tidak dapat dibuat.');
        }

        $decrypt = new Process([$this->exportBinary('age'), '--decrypt', '--identity', $identityPath, '--output', $tarPath, $archivePath]);
        $decrypt->setTimeout(60);
        $decrypt->run();

        if (! $decrypt->isSuccessful()) {
            throw new RuntimeException('Dekripsi age gagal: '.$decrypt->getErrorOutput());
        }

        $extract = new Process([$this->exportBinary('tar'), '-xf', $tarPath, '-C', $extractDir]);
        $extract->setTimeout(60);
        $extract->run();

        if (! $extract->isSuccessful()) {
            throw new RuntimeException('Ekstraksi tar gagal: '.$extract->getErrorOutput());
        }

        return $extractDir;
    }

    protected function ageDecryptFails(string $archivePath, ?string $identityPath): bool
    {
        $output = $this->acceptanceTempDir('vesa-decrypt').DIRECTORY_SEPARATOR.'out.tar';
        $command = [$this->exportBinary('age'), '--decrypt', '--output', $output, $archivePath];

        if ($identityPath !== null) {
            array_splice($command, 2, 0, ['--identity', $identityPath]);
        }

        $process = new Process($command);
        $process->setTimeout(30);
        $process->run();

        return ! $process->isSuccessful();
    }

    /**
     * @return array<string, mixed>
     */
    protected function readManifest(string $extractDir): array
    {
        $json = file_get_contents($extractDir.DIRECTORY_SEPARATOR.'manifest.json');

        if ($json === false) {
            throw new RuntimeException('manifest.json tidak ditemukan.');
        }

        return json_decode($json, true, 512, JSON_THROW_ON_ERROR);
    }

    /**
     * @return array<string, int>
     */
    protected function tableCounts(): array
    {
        $tables = DB::select(
            "SELECT table_name FROM information_schema.tables WHERE table_schema = 'public' AND table_type = 'BASE TABLE' ORDER BY table_name",
        );

        $counts = [];

        foreach ($tables as $table) {
            $name = (string) $table->table_name;
            $counts[$name] = (int) DB::selectOne('SELECT count(*) AS c FROM "'.str_replace('"', '""', $name).'"')->c;
        }

        ksort($counts);

        return $counts;
    }

    /**
     * @return array<string, string>
     */
    protected function exportChildEnv(): array
    {
        return array_merge($this->childEnv(), [
            'VESA_BACKUP_ENCRYPTION' => 'age',
            'VESA_BACKUP_AGE_RECIPIENT' => (string) config('vesa.export.age_recipient'),
            'VESA_AGE_BINARY' => $this->exportBinary('age'),
            'VESA_AGE_KEYGEN_BINARY' => $this->exportBinary('age_keygen'),
            'VESA_PG_DUMP_BINARY' => $this->exportBinary('pg_dump'),
            'VESA_PG_RESTORE_BINARY' => $this->exportBinary('pg_restore'),
            'VESA_TAR_BINARY' => $this->exportBinary('tar'),
        ]);
    }

    protected function bindAdminConnectionForExport(): void
    {
        $admin = config('database.connections.pgsql_admin');
        $original = config('database.connections.pgsql');

        config([
            'database.connections.pgsql.username' => $admin['username'],
            'database.connections.pgsql.password' => $admin['password'],
        ]);
        DB::purge('pgsql');

        $this->beforeExportConfigRestore = $original;
    }

    /** @var array<string, mixed>|null */
    protected ?array $beforeExportConfigRestore = null;

    protected function restoreAppConnectionAfterExport(): void
    {
        if ($this->beforeExportConfigRestore !== null) {
            config(['database.connections.pgsql' => $this->beforeExportConfigRestore]);
            DB::purge('pgsql');
            $this->beforeExportConfigRestore = null;
        }
    }
}
