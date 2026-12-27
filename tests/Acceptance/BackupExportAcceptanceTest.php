<?php

namespace Tests\Acceptance;

use App\Services\Export\DataExportService;
use App\Services\Export\ExportRestorer;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use PHPUnit\Framework\Attributes\Group;
use Tests\Acceptance\Support\AcceptanceTestCase;

#[Group('acceptance')]
class BackupExportAcceptanceTest extends AcceptanceTestCase
{
    public function test_n_ekspor_terenkripsi_dapat_dipulihkan_ke_database_dan_storage_kosong(): void
    {
        $this->freezeWib('2026-12-27 10:00:00');
        $admin = $this->admin();
        [$identity, $recipient] = $this->configureAgeEncryption();
        $fixtures = $this->seedExportFixtures();
        config(['services.telegram.bot_token' => 'RAHASIA-TOKEN-ACCEPTANCE-12345']);

        $exportsDir = Storage::disk('private')->path('exports');

        $this->bindAdminConnectionForExport();
        $preCounts = $this->tableCounts();

        try {
            $result = app(DataExportService::class)->run('admin@contoh.test', 'manual');
            $archivePath = $exportsDir.DIRECTORY_SEPARATOR.$result->id;

            $this->assertMatchesRegularExpression('/^vesa-export-\d{8}-\d{6}\.tar\.age$/', $result->id);
            $this->assertFileExists($archivePath);
            $archiveSha = hash_file('sha256', $archivePath);
            $this->assertSame($archiveSha, $result->sha256);
            $this->assertSame(filesize($archivePath), $result->size);

            $archives = array_values(array_diff(scandir($exportsDir) ?: [], ['.', '..']));
            $this->assertSame([$result->id], $archives);

            $stagingDir = Storage::disk('private')->path('export-tmp');
            $this->assertSame([], is_dir($stagingDir)
                ? array_values(array_diff(scandir($stagingDir) ?: [], ['.', '..']))
                : []);

            $this->assertStringNotContainsString('RAHASIA-TOKEN-ACCEPTANCE-12345', (string) file_get_contents($archivePath));

            [$wrongIdentity] = $this->generateAgeKey();
            $this->assertTrue($this->ageDecryptFails($archivePath, $wrongIdentity), 'Arsip tidak boleh terbuka dengan kunci lain.');
            $this->assertTrue($this->ageDecryptFails($archivePath, null), 'Arsip tidak boleh terbuka tanpa kunci privat.');

            $extract = $this->extractExportArchive($archivePath, $identity);
            $manifest = $this->readManifest($extract);

            $this->assertSame(1, $manifest['format_version']);
            $this->assertSame('manual', $manifest['trigger']);
            $this->assertSame($preCounts, $manifest['tables']);
            $this->assertFileExists($extract.DIRECTORY_SEPARATOR.'database.dump');

            foreach (array_keys($preCounts) as $table) {
                $this->assertFileExists($extract.DIRECTORY_SEPARATOR.'data'.DIRECTORY_SEPARATOR.$table.'.csv');
            }

            foreach (['document_snapshots', 'business_profile', 'settings', 'prayer_times'] as $jsonTable) {
                $this->assertFileExists($extract.DIRECTORY_SEPARATOR.'data'.DIRECTORY_SEPARATOR.$jsonTable.'.json');
            }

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

            foreach ($this->filesUnder($extract) as $file) {
                $relative = str_replace('\\', '/', substr($file, strlen($extract) + 1));
                $this->assertStringNotContainsString('.env', $relative);
                $this->assertStringNotContainsString('RAHASIA-TOKEN-ACCEPTANCE-12345', (string) file_get_contents($file));
            }

            $audit = DB::table('audit_logs')->where('action', 'data_export_created')->first();
            $this->assertNotNull($audit);
            $changes = json_decode((string) $audit->changes, true, 512, JSON_THROW_ON_ERROR);
            $this->assertSame($result->id, $changes['id']);
            $this->assertSame($archiveSha, $changes['sha256']);
            $this->assertSame($result->size, $changes['size']);

            $restorer = app(ExportRestorer::class);
            $tempDb = 'vesa_acceptance_restore_test_'.bin2hex(random_bytes(4));
            $storageDir = $this->acceptanceTempDir('vesa-restore-storage').DIRECTORY_SEPARATOR.'private';

            $restorer->createEmptyDatabase($tempDb);

            try {
                $restored = $restorer->restore($archivePath, $tempDb, $storageDir, $identity);

                $this->assertSame($archiveSha, $restored['archive_sha256']);
                $this->assertSame($preCounts, $restored['tables']);
                $this->assertSame($manifest['tables'], $restored['tables']);
                $this->assertSame(
                    (string) DB::table('migrations')->orderByDesc('id')->value('migration'),
                    $restored['migration'],
                );
                $this->assertSame(DB::table('migrations')->count(), $restored['migration_count']);
                $this->assertSame(3, $restored['files']);

                $restoredPdf = $storageDir.DIRECTORY_SEPARATOR.str_replace('/', DIRECTORY_SEPARATOR, $fixtures['pdf_path']);
                $restoredLogo = $storageDir.DIRECTORY_SEPARATOR.str_replace('/', DIRECTORY_SEPARATOR, $fixtures['logo_path']);
                $restoredOldAsset = $storageDir.DIRECTORY_SEPARATOR.str_replace('/', DIRECTORY_SEPARATOR, $fixtures['old_asset_path']);

                $this->assertSame($fixtures['pdf_sha256'], hash_file('sha256', $restoredPdf));
                $this->assertSame($fixtures['logo_bytes'], file_get_contents($restoredLogo));
                $this->assertSame($fixtures['old_asset_bytes'], file_get_contents($restoredOldAsset));

                $originalConfig = config('database.connections.pgsql');
                $originalRoot = config('filesystems.disks.private.root');

                config([
                    'database.connections.pgsql.database' => $tempDb,
                    'filesystems.disks.private.root' => $storageDir,
                ]);
                DB::purge('pgsql');
                Storage::forgetDisk('private');

                try {
                    $response = $this->actingAs($admin)->get("/dokumen/{$fixtures['document_id']}/pdf");
                    $response->assertOk();
                    $this->assertSame('application/pdf', $response->headers->get('Content-Type'));

                    $bytes = $response->streamedContent();
                    $this->assertSame($fixtures['pdf_bytes'], $bytes);
                    $this->assertSame($fixtures['pdf_sha256'], hash('sha256', $bytes));

                    $this->assertSame($preCounts['audit_logs'], (int) DB::table('audit_logs')->count());
                    $this->assertSame(1, DB::table('audit_logs')->where('action', 'finalized')->count());
                } finally {
                    config([
                        'database.connections.pgsql' => $originalConfig,
                        'filesystems.disks.private.root' => $originalRoot,
                    ]);
                    DB::purge('pgsql');
                    Storage::forgetDisk('private');
                }
            } finally {
                $restorer->dropDatabase($tempDb);
            }

            $afterCounts = $this->tableCounts();
            $afterCounts['audit_logs']--;
            $this->assertSame($preCounts, $afterCounts);
        } finally {
            $this->restoreAppConnectionAfterExport();
            @unlink($identity);
        }

        $this->assertFileDoesNotExist($identity);
    }
}
