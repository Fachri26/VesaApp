<?php

namespace Tests\Feature\Export;

use App\Models\BusinessProfile;
use App\Models\Client;
use App\Models\Contact;
use App\Models\Document;
use App\Models\User;
use App\Services\Documents\DocumentFinalizer;
use App\Services\Documents\Pdf\DocumentPdfRenderer;
use Database\Seeders\BusinessProfileSeeder;
use Database\Seeders\SettingsSeeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use RuntimeException;
use Symfony\Component\Process\Process;

trait InteractsWithExports
{
    /**
     * @var list<string>
     */
    private array $exportTempDirs = [];

    protected function admin(): User
    {
        return User::query()->create([
            'name' => 'Admin Uji',
            'email' => 'admin@contoh.test',
            'role' => 'admin',
        ]);
    }

    protected function developer(): User
    {
        return User::query()->create([
            'name' => 'Developer Uji',
            'email' => 'developer@contoh.test',
            'role' => 'developer',
        ]);
    }

    /**
     * @return array{0: string, 1: string} [path berkas identitas, kunci publik]
     */
    protected function generateAgeKey(): array
    {
        $dir = $this->exportTempDir();
        $identity = $dir.DIRECTORY_SEPARATOR.'identity.txt';

        $process = new Process([$this->binary('age_keygen'), '-o', $identity]);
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

    protected function binary(string $name): string
    {
        return (string) config("vesa.export.binaries.{$name}", $name);
    }

    protected function exportTempDir(): string
    {
        $dir = sys_get_temp_dir().DIRECTORY_SEPARATOR.'vesa-export-test-'.bin2hex(random_bytes(6));

        if (! @mkdir($dir, 0700, true) && ! is_dir($dir)) {
            throw new RuntimeException('Direktori sementara tes tidak dapat dibuat.');
        }

        $this->exportTempDirs[] = $dir;

        return $dir;
    }

    protected function cleanupExportTempDirs(): void
    {
        foreach ($this->exportTempDirs as $dir) {
            $this->removeDirectory($dir);
        }

        $this->exportTempDirs = [];
    }

    /**
     * Fixture standar: pengaturan, profil usaha, aset lama dan baru, serta satu invoice final.
     *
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

        [$document, $pdfPath, $pdfBytes] = $this->finalizeInvoice($admin, 'Klinik Sehat');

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
    protected function finalizeInvoice(User $admin, string $clientName): array
    {
        $this->app->instance(DocumentPdfRenderer::class, new class implements DocumentPdfRenderer
        {
            public function render(array $payload): string
            {
                return "%PDF-1.4\n% ".hash('sha256', json_encode($payload, JSON_THROW_ON_ERROR))."\n";
            }
        });

        $client = Client::factory()->create(['name' => $clientName]);
        $contact = Contact::factory()->create(['name' => 'Budi']);
        $client->contacts()->attach($contact);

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
        $pdfPath = $result->pdfPath;
        $pdfBytes = Storage::disk('private')->get($pdfPath);

        if (! is_string($pdfBytes)) {
            throw new RuntimeException('PDF final tidak ditemukan di disk privat.');
        }

        return [$document->fresh() ?? $document, $pdfPath, $pdfBytes];
    }

    /**
     * Mendekripsi arsip ekspor dan mengekstraknya ke direktori sementara.
     */
    protected function extractExportArchive(string $archivePath, string $identityPath): string
    {
        $work = $this->exportTempDir();
        $tarPath = $work.DIRECTORY_SEPARATOR.'archive.tar';
        $extractDir = $work.DIRECTORY_SEPARATOR.'extract';

        if (! @mkdir($extractDir, 0700, true) && ! is_dir($extractDir)) {
            throw new RuntimeException('Direktori ekstraksi tidak dapat dibuat.');
        }

        $decrypt = new Process([$this->binary('age'), '--decrypt', '--identity', $identityPath, '--output', $tarPath, $archivePath]);
        $decrypt->setTimeout(60);
        $decrypt->run();

        if (! $decrypt->isSuccessful()) {
            throw new RuntimeException('Dekripsi age gagal: '.$decrypt->getErrorOutput());
        }

        $extract = new Process([$this->binary('tar'), '-xf', $tarPath, '-C', $extractDir]);
        $extract->setTimeout(60);
        $extract->run();

        if (! $extract->isSuccessful()) {
            throw new RuntimeException('Ekstraksi tar gagal: '.$extract->getErrorOutput());
        }

        return $extractDir;
    }

    protected function ageDecryptFails(string $archivePath, ?string $identityPath): bool
    {
        $output = $this->exportTempDir().DIRECTORY_SEPARATOR.'out.tar';
        $command = [$this->binary('age'), '--decrypt', '--output', $output, $archivePath];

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
     * @return list<string>
     */
    protected function filesUnder(string $directory): array
    {
        if (! is_dir($directory)) {
            return [];
        }

        $files = [];
        $iterator = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($directory, \FilesystemIterator::SKIP_DOTS),
        );

        /** @var \SplFileInfo $file */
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

        /** @var \SplFileInfo $file */
        foreach ($iterator as $file) {
            if ($file->isDir() && ! $file->isLink()) {
                @rmdir($file->getPathname());
            } else {
                @unlink($file->getPathname());
            }
        }

        @rmdir($directory);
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
    protected function childEnv(): array
    {
        $db = config('database.connections.pgsql');

        return [
            'APP_ENV' => 'testing',
            'APP_KEY' => (string) config('app.key'),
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
            'VESA_BACKUP_ENCRYPTION' => 'age',
            'VESA_BACKUP_AGE_RECIPIENT' => (string) config('vesa.export.age_recipient'),
            'VESA_AGE_BINARY' => $this->binary('age'),
            'VESA_AGE_KEYGEN_BINARY' => $this->binary('age_keygen'),
            'VESA_PG_DUMP_BINARY' => $this->binary('pg_dump'),
            'VESA_PG_RESTORE_BINARY' => $this->binary('pg_restore'),
            'VESA_TAR_BINARY' => $this->binary('tar'),
            'PHP_INI_SCAN_DIR' => (string) getenv('PHP_INI_SCAN_DIR'),
        ];
    }
}
