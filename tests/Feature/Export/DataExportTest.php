<?php

namespace Tests\Feature\Export;

use App\Models\Client;
use App\Models\User;
use App\Services\Export\DataExportService;
use App\Services\Export\ExportException;
use App\Services\Export\ExportRestorer;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use PDO;
use Symfony\Component\Process\Process;
use Tests\TestCase;

class DataExportTest extends TestCase
{
    use DatabaseMigrations;
    use InteractsWithExports;

    protected function setUp(): void
    {
        parent::setUp();

        $this->withoutVite();
        Storage::fake('private');
    }

    protected function tearDown(): void
    {
        $this->cleanupExportTempDirs();

        parent::tearDown();
    }

    public function test_ekspor_manual_menghasilkan_satu_arsip_terenkripsi_dengan_isi_lengkap(): void
    {
        $admin = $this->admin();
        [$identity, $recipient] = $this->configureAgeEncryption();
        $fixtures = $this->seedExportFixtures();

        config(['services.telegram.bot_token' => 'RAHASIA-TOKEN-UJI-12345']);
        $preCounts = $this->tableCounts();
        $exportsDir = Storage::disk('private')->path('exports');

        $result = app(DataExportService::class)->run('admin@contoh.test', 'manual');

        $this->assertMatchesRegularExpression('/^vesa-export-\d{8}-\d{6}\.tar\.age$/', $result->id);
        $archivePath = $exportsDir.DIRECTORY_SEPARATOR.$result->id;
        $this->assertFileExists($archivePath);
        $this->assertSame(hash_file('sha256', $archivePath), $result->sha256);
        $this->assertSame(filesize($archivePath), $result->size);

        $archives = array_values(array_filter(
            scandir($exportsDir) ?: [],
            static fn (string $name): bool => $name !== '.' && $name !== '..',
        ));
        $this->assertSame([$result->id], $archives);

        $stagingDir = Storage::disk('private')->path('export-tmp');
        $this->assertDirectoryExists($stagingDir);
        $this->assertSame([], array_values(array_diff(scandir($stagingDir) ?: [], ['.', '..'])));

        [$wrongIdentity] = $this->generateAgeKey();
        $this->assertTrue($this->ageDecryptFails($archivePath, $wrongIdentity), 'Arsip tidak boleh terbuka dengan kunci lain.');
        $this->assertTrue($this->ageDecryptFails($archivePath, null), 'Arsip tidak boleh terbuka tanpa kunci privat.');

        $extract = $this->extractExportArchive($archivePath, $identity);
        $manifest = $this->readManifest($extract);

        $this->assertSame(1, $manifest['format_version']);
        $this->assertStringEndsWith('Z', $manifest['created_at']);
        $this->assertSame('manual', $manifest['trigger']);
        $this->assertSame($preCounts, $manifest['tables']);
        $this->assertSame(
            (string) DB::table('migrations')->orderByDesc('id')->value('migration'),
            $manifest['migration'],
        );
        $this->assertSame(DB::table('migrations')->count(), $manifest['migration_count']);
        $this->assertIsString($manifest['snapshot']);
        $this->assertNotSame('', $manifest['snapshot']);

        $this->assertFileExists($extract.DIRECTORY_SEPARATOR.'database.dump');

        foreach (array_keys($preCounts) as $table) {
            $this->assertFileExists($extract.DIRECTORY_SEPARATOR.'data'.DIRECTORY_SEPARATOR.$table.'.csv', "CSV tabel {$table} tidak ada.");
        }

        foreach (['document_snapshots', 'business_profile', 'settings', 'prayer_times'] as $jsonTable) {
            $this->assertFileExists($extract.DIRECTORY_SEPARATOR.'data'.DIRECTORY_SEPARATOR.$jsonTable.'.json');
            json_decode((string) file_get_contents($extract.DIRECTORY_SEPARATOR.'data'.DIRECTORY_SEPARATOR.$jsonTable.'.json'), true, 512, JSON_THROW_ON_ERROR);
        }

        $snapshotsJson = json_decode(
            (string) file_get_contents($extract.DIRECTORY_SEPARATOR.'data'.DIRECTORY_SEPARATOR.'document_snapshots.json'),
            true,
            512,
            JSON_THROW_ON_ERROR,
        );
        $this->assertCount(1, $snapshotsJson);
        $this->assertIsArray($snapshotsJson[0]['data']);
        $this->assertArrayNotHasKey('logo_path', json_decode(
            (string) file_get_contents($extract.DIRECTORY_SEPARATOR.'data'.DIRECTORY_SEPARATOR.'business_profile.json'),
            true,
            512,
            JSON_THROW_ON_ERROR,
        )[0]);

        $this->assertSame(
            $fixtures['pdf_bytes'],
            file_get_contents($extract.DIRECTORY_SEPARATOR.str_replace('/', DIRECTORY_SEPARATOR, $fixtures['pdf_path'])),
        );
        $this->assertSame(
            $fixtures['logo_bytes'],
            file_get_contents($extract.DIRECTORY_SEPARATOR.str_replace('/', DIRECTORY_SEPARATOR, $fixtures['logo_path'])),
        );
        $this->assertSame(
            $fixtures['old_asset_bytes'],
            file_get_contents($extract.DIRECTORY_SEPARATOR.str_replace('/', DIRECTORY_SEPARATOR, $fixtures['old_asset_path'])),
        );

        $manifestPaths = array_column($manifest['files'], 'path');
        $this->assertContains('database.dump', $manifestPaths);
        $this->assertContains($fixtures['pdf_path'], $manifestPaths);
        $this->assertContains($fixtures['logo_path'], $manifestPaths);
        $this->assertContains($fixtures['old_asset_path'], $manifestPaths);
        $this->assertNotContains('manifest.json', $manifestPaths);

        foreach ($manifest['files'] as $file) {
            $full = $extract.DIRECTORY_SEPARATOR.str_replace('/', DIRECTORY_SEPARATOR, $file['path']);
            $this->assertFileExists($full);
            $this->assertSame($file['size'], filesize($full));
            $this->assertSame($file['sha256'], hash_file('sha256', $full));
        }

        $allFiles = $this->filesUnder($extract);
        foreach ($allFiles as $file) {
            $relative = str_replace('\\', '/', substr($file, strlen($extract) + 1));
            $this->assertStringNotContainsString('.env', $relative);
            $this->assertStringNotContainsString('RAHASIA-TOKEN-UJI-12345', (string) file_get_contents($file));
        }

        $this->assertStringNotContainsString('RAHASIA-TOKEN-UJI-12345', (string) file_get_contents($archivePath));

        $audit = DB::table('audit_logs')->where('action', 'data_export_created')->first();
        $this->assertNotNull($audit);
        $this->assertSame('admin@contoh.test', $audit->actor);
        $changes = json_decode((string) $audit->changes, true, 512, JSON_THROW_ON_ERROR);
        $this->assertSame($result->id, $changes['id']);
        $this->assertSame('manual', $changes['trigger']);
        $this->assertSame('admin@contoh.test', $changes['actor']);
        $auditCounts = [];

        foreach ($changes['row_counts'] as $row) {
            $auditCounts[$row['table']] = $row['rows'];
        }

        ksort($auditCounts);
        $this->assertSame($preCounts, $auditCounts);
        $this->assertArrayNotHasKey('tables', $changes);
        $this->assertSame($result->size, $changes['size']);
        $this->assertSame($result->sha256, $changes['sha256']);
        $this->assertStringNotContainsString('PDF-1.4', (string) $audit->changes);

        $publicDir = realpath(public_path());
        $this->assertNotFalse($publicDir);
        $this->assertStringStartsNotWith($publicDir, realpath($exportsDir) ?: '');
        $this->assertStringStartsNotWith($publicDir.DIRECTORY_SEPARATOR, realpath($exportsDir).DIRECTORY_SEPARATOR);

        foreach ($this->filesUnder(public_path()) as $publicFile) {
            $this->assertStringNotContainsString('vesa-export-', basename($publicFile));
        }

        $this->assertSame(1, User::query()->count());
    }

    public function test_ekspor_ditolak_bila_kunci_publik_belum_dikonfigurasi(): void
    {
        $this->admin();
        config([
            'vesa.export.encryption' => 'age',
            'vesa.export.age_recipient' => '',
        ]);

        try {
            app(DataExportService::class)->run('admin@contoh.test', 'manual');
            $this->fail('Ekspor seharusnya ditolak tanpa kunci publik.');
        } catch (ExportException $exception) {
            $this->assertStringContainsString('VESA_BACKUP_AGE_RECIPIENT', $exception->getMessage());
        }

        $exportsDir = Storage::disk('private')->path('exports');
        $this->assertSame([], is_dir($exportsDir) ? array_values(array_diff(scandir($exportsDir) ?: [], ['.', '..'])) : []);
        $stagingDir = Storage::disk('private')->path('export-tmp');
        $this->assertSame([], is_dir($stagingDir) ? array_values(array_diff(scandir($stagingDir) ?: [], ['.', '..'])) : []);

        $admin = User::query()->where('email', 'admin@contoh.test')->firstOrFail();

        $this->actingAs($admin)
            ->from('/pengaturan')
            ->post('/pengaturan/ekspor')
            ->assertSessionHasErrors('export');

        $this->assertSame([], is_dir($exportsDir) ? array_values(array_diff(scandir($exportsDir) ?: [], ['.', '..'])) : []);
        $this->assertSame(0, DB::table('audit_logs')->where('action', 'data_export_created')->count());
    }

    public function test_admin_dapat_membuat_mengunduh_dan_menghapus_ekspor_lewat_pengaturan(): void
    {
        $admin = $this->admin();
        $this->configureAgeEncryption();
        $this->seedExportFixtures();

        $this->actingAs($admin)
            ->get('/pengaturan')
            ->assertOk()
            ->assertInertia(function ($page) {
                $page->component('Settings/Index');
                $props = $page->toArray()['props'];
                $this->assertSame([], $props['exports']);
                $this->assertTrue($props['exportEncryptionConfigured']);
            });

        $this->actingAs($admin)
            ->post('/pengaturan/ekspor')
            ->assertRedirect('/pengaturan#ekspor');

        $exportsDir = Storage::disk('private')->path('exports');
        $files = array_values(array_diff(scandir($exportsDir) ?: [], ['.', '..']));
        $this->assertCount(1, $files);
        $exportId = $files[0];
        $archivePath = $exportsDir.DIRECTORY_SEPARATOR.$exportId;
        $archiveBytes = (string) file_get_contents($archivePath);

        $this->assertSame(1, DB::table('audit_logs')->where('action', 'data_export_created')->count());

        $this->actingAs($admin)
            ->get('/pengaturan')
            ->assertOk()
            ->assertInertia(function ($page) use ($exportId, $archivePath) {
                $props = $page->toArray()['props'];
                $this->assertCount(1, $props['exports']);
                $this->assertSame($exportId, $props['exports'][0]['id']);
                $this->assertSame(filesize($archivePath), $props['exports'][0]['size']);
                $this->assertStringEndsWith('Z', $props['exports'][0]['created_at']);
                $this->assertArrayNotHasKey('sha256', $props['exports'][0]);
            });

        $download = $this->actingAs($admin)->get('/pengaturan/ekspor/'.$exportId.'/unduh');
        $download->assertOk();
        $this->assertSame('application/octet-stream', $download->headers->get('Content-Type'));
        $this->assertStringContainsString('attachment; filename="'.$exportId.'"', (string) $download->headers->get('Content-Disposition'));
        $this->assertStringContainsString('no-store', (string) $download->headers->get('Cache-Control'));
        $this->assertSame($archiveBytes, $download->streamedContent());

        $this->assertSame(1, DB::table('audit_logs')->where('action', 'data_export_downloaded')->count());

        $this->actingAs($admin)
            ->delete('/pengaturan/ekspor/'.$exportId)
            ->assertRedirect('/pengaturan#ekspor');

        $this->assertFileDoesNotExist($archivePath);
        $this->assertSame(1, DB::table('audit_logs')->where('action', 'data_export_deleted')->count());
        $this->assertSame($admin->email, DB::table('audit_logs')->where('action', 'data_export_deleted')->value('actor'));

        $this->actingAs($admin)
            ->get('/pengaturan/ekspor/'.$exportId.'/unduh')
            ->assertNotFound();

        $this->actingAs($admin)
            ->delete('/pengaturan/ekspor/'.$exportId)
            ->assertNotFound();

        $this->actingAs($admin)
            ->get('/pengaturan/ekspor/../../.env/unduh')
            ->assertNotFound();
    }

    public function test_pengguna_non_admin_ditolak_403_pada_semua_route_ekspor(): void
    {
        $this->configureAgeEncryption();
        $developer = $this->developer();

        $exportsDir = Storage::disk('private')->path('exports');
        if (! is_dir($exportsDir)) {
            mkdir($exportsDir, 0700, true);
        }
        $id = 'vesa-export-20261201-020000.tar.age';
        file_put_contents($exportsDir.DIRECTORY_SEPARATOR.$id, 'ciphertext');

        $this->actingAs($developer)->get('/pengaturan/ekspor')->assertForbidden();
        $this->actingAs($developer)->post('/pengaturan/ekspor')->assertForbidden();
        $this->actingAs($developer)->get('/pengaturan/ekspor/'.$id.'/unduh')->assertForbidden();
        $this->actingAs($developer)->delete('/pengaturan/ekspor/'.$id)->assertForbidden();

        $this->assertFileExists($exportsDir.DIRECTORY_SEPARATOR.$id);
        $this->assertSame(0, DB::table('audit_logs')->count());
    }

    public function test_perintah_terjadwal_terdaftar_bulanan_dan_membuat_satu_arsip(): void
    {
        $this->admin();
        [$identity] = $this->configureAgeEncryption();
        $this->seedExportFixtures();

        $this->artisan('schedule:list')
            ->expectsOutputToContain('data:export')
            ->assertSuccessful();

        $this->artisan('data:export', ['--actor' => 'system'])->assertSuccessful();

        $exportsDir = Storage::disk('private')->path('exports');
        $files = array_values(array_diff(scandir($exportsDir) ?: [], ['.', '..']));
        $this->assertCount(1, $files);

        $extract = $this->extractExportArchive($exportsDir.DIRECTORY_SEPARATOR.$files[0], $identity);
        $manifest = $this->readManifest($extract);
        $this->assertSame('terjadwal', $manifest['trigger']);

        $audit = DB::table('audit_logs')->where('action', 'data_export_created')->first();
        $this->assertNotNull($audit);
        $this->assertSame('system', $audit->actor);
        $changes = json_decode((string) $audit->changes, true, 512, JSON_THROW_ON_ERROR);
        $this->assertSame('terjadwal', $changes['trigger']);
        $this->assertSame('system', $changes['actor']);
    }

    public function test_cleanup_old_menghapus_arsip_kedaluwarsa_tanpa_menyentuh_pdf_atau_database(): void
    {
        $this->configureAgeEncryption();
        $fixtures = $this->seedExportFixtures();
        $exportsDir = Storage::disk('private')->path('exports');
        if (! is_dir($exportsDir)) {
            mkdir($exportsDir, 0700, true);
        }

        $now = CarbonImmutable::now('UTC')->getTimestamp();
        $names = [
            'vesa-export-20261201-020000.tar.age',
            'vesa-export-20261202-020000.tar.age',
            'vesa-export-20261203-020000.tar.age',
            'vesa-export-20261204-020000.tar.age',
            'vesa-export-20261205-020000.tar.age',
            'vesa-export-20250101-020000.tar.age',
        ];

        foreach ($names as $index => $name) {
            $path = $exportsDir.DIRECTORY_SEPARATOR.$name;
            file_put_contents($path, 'arsip-'.$index);
            touch($path, $index === 5 ? $now - (40 * 86_400) : $now - (60 * $index));
        }

        $clientsBefore = DB::table('clients')->count();
        $auditsBefore = DB::table('audit_logs')->count();

        $deleted = app(DataExportService::class)->cleanupOld();

        sort($deleted);
        $this->assertSame([
            'vesa-export-20250101-020000.tar.age',
            'vesa-export-20261201-020000.tar.age',
            'vesa-export-20261202-020000.tar.age',
        ], $deleted);

        $remaining = array_values(array_diff(scandir($exportsDir) ?: [], ['.', '..']));
        sort($remaining);
        $this->assertSame([
            'vesa-export-20261203-020000.tar.age',
            'vesa-export-20261204-020000.tar.age',
            'vesa-export-20261205-020000.tar.age',
        ], $remaining);

        $this->assertSame($fixtures['pdf_bytes'], Storage::disk('private')->get($fixtures['pdf_path']));
        $this->assertSame($fixtures['logo_bytes'], Storage::disk('private')->get($fixtures['logo_path']));
        $this->assertSame($fixtures['old_asset_bytes'], Storage::disk('private')->get($fixtures['old_asset_path']));
        $this->assertSame($clientsBefore, DB::table('clients')->count());
        $this->assertSame(3, DB::table('audit_logs')->where('action', 'data_export_deleted')->count());
        $this->assertSame($auditsBefore + 3, DB::table('audit_logs')->count());
    }

    /**
     * @return list<list<string|null>>
     */
    private function parseCsv(string $csv): array
    {
        $handle = fopen('php://temp', 'r+');
        $this->assertIsResource($handle);
        fwrite($handle, $csv);
        rewind($handle);

        $rows = [];

        try {
            while (($row = fgetcsv($handle, 0, ',', '"', '')) !== false) {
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

    public function test_ekspor_konsisten_dengan_tulisan_bersamaan(): void
    {
        $admin = $this->admin();
        [$identity, $recipient] = $this->configureAgeEncryption();
        $this->seedExportFixtures();
        Client::factory()->create([
            'name' => 'Klien Alamat Dua Baris',
            'address' => "Jl. Melati 1\nJakarta Selatan",
        ]);

        $preCounts = $this->tableCounts();
        $oldConfirmBelow = json_decode((string) DB::table('settings')->where('key', 'nominal.confirm_below')->value('value'), true, 512, JSON_THROW_ON_ERROR);

        $pdo = new PDO(
            sprintf(
                'pgsql:host=%s;port=%s;dbname=%s',
                (string) config('database.connections.pgsql.host'),
                (string) config('database.connections.pgsql.port'),
                (string) config('database.connections.pgsql.database'),
            ),
            (string) config('database.connections.pgsql.username'),
            (string) (config('database.connections.pgsql.password') ?? ''),
            [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION],
        );

        $pdo->exec('BEGIN');
        $pdo->exec('LOCK TABLE settings IN ACCESS EXCLUSIVE MODE');
        $pdo->exec("UPDATE settings SET value = '88888'::jsonb WHERE key = 'nominal.confirm_below'");
        $pdo->exec("INSERT INTO clients (type, name, address, default_due_days, updated_at) VALUES ('perorangan', 'Klien Bersamaan', 'Jl. Bersamaan 1', 7, now())");

        $payload = json_encode([
            'env' => $this->childEnv(),
            'storage_root' => Storage::disk('private')->path(''),
            'age_recipient' => $recipient,
            'actor' => 'admin@contoh.test',
            'trigger' => 'manual',
        ], JSON_THROW_ON_ERROR);

        $process = new Process([PHP_BINARY, base_path('tests/Support/export-child.php'), $payload]);
        $process->setTimeout(180);
        $process->start();

        $blocked = false;
        $deadline = microtime(true) + 30;

        try {
            while (microtime(true) < $deadline) {
                if (! $process->isRunning()) {
                    break;
                }

                $waiting = (int) DB::selectOne(
                    "SELECT count(*) AS c FROM pg_stat_activity WHERE datname = current_database() AND wait_event_type = 'Lock' AND pid <> pg_backend_pid()",
                )->c;

                if ($waiting > 0) {
                    $blocked = true;
                    break;
                }

                usleep(50_000);
            }
        } finally {
            $pdo->exec('COMMIT');
        }

        $process->wait();

        $this->assertTrue($blocked, 'pg_dump tidak terdeteksi menunggu kunci; uji konkurensi tidak sah. stdout: '.$process->getOutput().' stderr: '.$process->getErrorOutput());
        $this->assertTrue($process->isSuccessful(), 'Ekspor gagal: '.$process->getErrorOutput());

        $result = json_decode(trim($process->getOutput()), true, 512, JSON_THROW_ON_ERROR);

        $this->assertSame(1, DB::table('clients')->where('name', 'Klien Bersamaan')->count());
        $this->assertSame(88888, json_decode((string) DB::table('settings')->where('key', 'nominal.confirm_below')->value('value'), true, 512, JSON_THROW_ON_ERROR));

        $archivePath = Storage::disk('private')->path('exports').DIRECTORY_SEPARATOR.$result['id'];
        $this->assertFileExists($archivePath);

        $extract = $this->extractExportArchive($archivePath, $identity);
        $manifest = $this->readManifest($extract);

        $this->assertSame($preCounts, $manifest['tables']);

        $clientsCsv = (string) file_get_contents($extract.DIRECTORY_SEPARATOR.'data'.DIRECTORY_SEPARATOR.'clients.csv');
        $this->assertStringNotContainsString('Klien Bersamaan', $clientsCsv);
        $clientRecords = $this->parseCsv($clientsCsv);
        $this->assertSame($preCounts['clients'], count($clientRecords) - 1);
        $this->assertCount(1, array_filter(
            array_slice($clientRecords, 1),
            static fn (array $row): bool => in_array("Jl. Melati 1\nJakarta Selatan", $row, true),
        ));

        $settingsCsv = (string) file_get_contents($extract.DIRECTORY_SEPARATOR.'data'.DIRECTORY_SEPARATOR.'settings.csv');
        $this->assertStringNotContainsString('88888', $settingsCsv);

        $settingsJson = json_decode(
            (string) file_get_contents($extract.DIRECTORY_SEPARATOR.'data'.DIRECTORY_SEPARATOR.'settings.json'),
            true,
            512,
            JSON_THROW_ON_ERROR,
        );
        $values = [];

        foreach ($settingsJson as $row) {
            $values[$row['key']] = $row['value'];
        }

        $this->assertSame($oldConfirmBelow, $values['nominal.confirm_below']);

        $restorer = app(ExportRestorer::class);
        $tempDb = 'vesa_export_concurrent_test_'.bin2hex(random_bytes(4));
        $restoreStorage = $this->exportTempDir().DIRECTORY_SEPARATOR.'storage';

        try {
            $restorer->createEmptyDatabase($tempDb);
            $restored = $restorer->restore($archivePath, $tempDb, $restoreStorage, $identity);

            $this->assertSame($preCounts, $restored['tables']);
            $this->assertSame($manifest['tables'], $restored['tables']);

            $restoredPdo = new PDO(
                sprintf(
                    'pgsql:host=%s;port=%s;dbname=%s',
                    (string) config('database.connections.pgsql.host'),
                    (string) config('database.connections.pgsql.port'),
                    $tempDb,
                ),
                (string) config('database.connections.pgsql.username'),
                (string) (config('database.connections.pgsql.password') ?? ''),
                [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION],
            );

            $this->assertSame(0, (int) $restoredPdo->query("SELECT count(*) FROM clients WHERE name = 'Klien Bersamaan'")->fetchColumn());
            $this->assertSame(
                $oldConfirmBelow,
                json_decode((string) $restoredPdo->query("SELECT value::text FROM settings WHERE key = 'nominal.confirm_below'")->fetchColumn(), true, 512, JSON_THROW_ON_ERROR),
            );
            $this->assertSame($preCounts['clients'], (int) $restoredPdo->query('SELECT count(*) FROM clients')->fetchColumn());
        } finally {
            $restorer->dropDatabase($tempDb);
        }

        $audit = DB::table('audit_logs')->where('action', 'data_export_created')->first();
        $this->assertNotNull($audit);
        $changes = json_decode((string) $audit->changes, true, 512, JSON_THROW_ON_ERROR);
        $this->assertSame(hash_file('sha256', $archivePath), $changes['sha256']);
        $this->assertSame($result['sha256'], $changes['sha256']);
    }
}
