<?php

namespace Tests\Feature\Export;

use App\Services\Export\DataExportService;
use App\Services\Export\ExportException;
use App\Services\Export\ExportRestorer;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use RuntimeException;
use Tests\TestCase;

class RestoreExportTest extends TestCase
{
    use DatabaseMigrations;
    use InteractsWithExports;

    protected function setUp(): void
    {
        parent::setUp();

        if (! $this->app->environment('testing')) {
            throw new RuntimeException('RestoreExportTest hanya boleh berjalan pada APP_ENV=testing; database uji tidak akan disentuh.');
        }

        $this->withoutVite();
        Storage::fake('private');
    }

    protected function tearDown(): void
    {
        $this->cleanupExportTempDirs();

        parent::tearDown();
    }

    public function test_restore_arsip_ke_database_dan_storage_kosong_menghasilkan_data_identik(): void
    {
        $admin = $this->admin();
        [$identity] = $this->configureAgeEncryption();
        $fixtures = $this->seedExportFixtures();

        $preCounts = $this->tableCounts();
        $result = app(DataExportService::class)->run('admin@contoh.test', 'manual');
        $archivePath = Storage::disk('private')->path('exports').DIRECTORY_SEPARATOR.$result->id;
        $archiveSha = hash_file('sha256', $archivePath);

        $this->assertSame($archiveSha, $result->sha256);

        $audit = DB::table('audit_logs')->where('action', 'data_export_created')->first();
        $this->assertNotNull($audit);
        $auditChanges = json_decode((string) $audit->changes, true, 512, JSON_THROW_ON_ERROR);
        $this->assertSame($archiveSha, $auditChanges['sha256']);
        $this->assertSame($result->id, $auditChanges['id']);

        $restorer = app(ExportRestorer::class);
        $tempDb = 'vesa_restore_export_test_'.bin2hex(random_bytes(4));
        $storageDir = $this->exportTempDir().DIRECTORY_SEPARATOR.'restored-storage';

        try {
            $restorer->createEmptyDatabase($tempDb);

            $restored = $restorer->restore($archivePath, $tempDb, $storageDir, $identity);

            $this->assertSame($archiveSha, $restored['archive_sha256']);
            $this->assertSame($preCounts, $restored['tables']);
            $this->assertSame(
                (string) DB::table('migrations')->orderByDesc('id')->value('migration'),
                $restored['migration'],
            );
            $this->assertSame(DB::table('migrations')->count(), $restored['migration_count']);

            $this->assertSame(
                $fixtures['pdf_bytes'],
                file_get_contents($storageDir.DIRECTORY_SEPARATOR.str_replace('/', DIRECTORY_SEPARATOR, $fixtures['pdf_path'])),
            );
            $this->assertSame(
                $fixtures['pdf_sha256'],
                hash_file('sha256', $storageDir.DIRECTORY_SEPARATOR.str_replace('/', DIRECTORY_SEPARATOR, $fixtures['pdf_path'])),
            );
            $this->assertSame(
                $fixtures['logo_bytes'],
                file_get_contents($storageDir.DIRECTORY_SEPARATOR.str_replace('/', DIRECTORY_SEPARATOR, $fixtures['logo_path'])),
            );
            $this->assertSame(
                $fixtures['old_asset_bytes'],
                file_get_contents($storageDir.DIRECTORY_SEPARATOR.str_replace('/', DIRECTORY_SEPARATOR, $fixtures['old_asset_path'])),
            );
            $this->assertSame(3, $restored['files']);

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

                $restoredAuditCount = (int) DB::table('audit_logs')->count();
                $this->assertSame($preCounts['audit_logs'], $restoredAuditCount);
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
    }

    public function test_restore_menolak_target_yang_bukan_database_uji_kosong(): void
    {
        $restorer = app(ExportRestorer::class);

        foreach (['vesa', 'produksi', 'vesa_produksi', 'vesa_restore'] as $invalid) {
            try {
                $restorer->assertDatabaseName($invalid);
                $this->fail("Nama database {$invalid} seharusnya ditolak.");
            } catch (ExportException $exception) {
                $this->assertStringContainsString('vesa_*test*', $exception->getMessage());
            }
        }

        $restorer->assertDatabaseName('vesa_restore_test');

        try {
            $restorer->assertEmptyTestDatabase((string) config('database.connections.pgsql.database'));
            $this->fail('Database berisi tabel seharusnya ditolak sebagai target restore.');
        } catch (ExportException $exception) {
            $this->assertStringContainsString('harus kosong', $exception->getMessage());
        }

        $work = $this->exportTempDir();
        $dummyArchive = $work.DIRECTORY_SEPARATOR.'vesa-export-20261227-020000.tar.age';
        $dummyIdentity = $work.DIRECTORY_SEPARATOR.'identity.txt';
        file_put_contents($dummyArchive, 'bukan-arsip');
        file_put_contents($dummyIdentity, "AGE-SECRET-KEY-1DUMMY\n");

        try {
            $restorer->restore($dummyArchive, (string) config('database.connections.pgsql.database'), $work.DIRECTORY_SEPARATOR.'storage', $dummyIdentity);
            $this->fail('Restore ke database tidak kosong seharusnya ditolak.');
        } catch (ExportException $exception) {
            $this->assertStringContainsString('harus kosong', $exception->getMessage());
        }

        try {
            $restorer->restore($dummyArchive, 'vesa_restore_test', $work.DIRECTORY_SEPARATOR.'storage', $dummyIdentity);
            $this->fail('Restore tanpa database tujuan seharusnya gagal.');
        } catch (\Throwable $exception) {
            $this->assertNotSame('', $exception->getMessage());
        }
    }
}
