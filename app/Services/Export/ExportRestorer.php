<?php

namespace App\Services\Export;

use FilesystemIterator;
use PDO;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use SplFileInfo;
use Symfony\Component\Process\Process;
use Throwable;

/**
 * Memulihkan arsip ekspor terenkripsi ke database kosong dan direktori storage kosong.
 * Dipakai oleh RestoreExportTest dan menjadi acuan perilaku deploy/restore-export-test.sh.
 */
class ExportRestorer
{
    /**
     * @return array{tables: array<string, int>, migration: string, migration_count: int, files: int, archive_sha256: string}
     */
    public function restore(string $archivePath, string $databaseName, string $storageDir, string $identityFile): array
    {
        if (! is_file($archivePath)) {
            throw new ExportException('Arsip ekspor tidak ditemukan.');
        }

        if (! is_file($identityFile)) {
            throw new ExportException('Kunci privat untuk mendekripsi arsip tidak ditemukan.');
        }

        $this->assertEmptyTestDatabase($databaseName);

        $archiveSha = hash_file('sha256', $archivePath);

        if ($archiveSha === false) {
            throw new ExportException('Arsip ekspor tidak dapat dibaca.');
        }

        $workDir = sys_get_temp_dir().DIRECTORY_SEPARATOR.'vesa-restore-'.bin2hex(random_bytes(8));

        if (! @mkdir($workDir, 0700, true) && ! is_dir($workDir)) {
            throw new ExportException('Direktori kerja restore tidak dapat dibuat.');
        }

        @chmod($workDir, 0700);

        try {
            $tarPath = $workDir.DIRECTORY_SEPARATOR.'archive.tar';
            $extractDir = $workDir.DIRECTORY_SEPARATOR.'extract';

            if (! @mkdir($extractDir, 0700, true) && ! is_dir($extractDir)) {
                throw new ExportException('Direktori ekstraksi restore tidak dapat dibuat.');
            }

            if (str_ends_with($archivePath, '.age')) {
                $this->runProcess(
                    [$this->binary('age'), '--decrypt', '--identity', $identityFile, '--output', $tarPath, $archivePath],
                    null,
                    'age',
                );
            } elseif (str_ends_with($archivePath, '.gpg')) {
                $this->runProcess(
                    [$this->binary('gpg'), '--batch', '--yes', '--decrypt', '--output', $tarPath, $archivePath],
                    null,
                    'gpg',
                );
            } else {
                throw new ExportException('Format arsip ekspor tidak dikenal.');
            }

            $this->runProcess([$this->binary('tar'), '-xf', $tarPath, '-C', $extractDir], null, 'tar');

            $manifestPath = $extractDir.DIRECTORY_SEPARATOR.ExportManifest::FILENAME;
            $manifestJson = is_file($manifestPath) ? file_get_contents($manifestPath) : false;

            if ($manifestJson === false) {
                throw new ExportException('Manifest arsip tidak ditemukan.');
            }

            $manifest = ExportManifest::fromJson($manifestJson);
            $manifest->verifyFiles($extractDir);

            $env = $this->pgEnv($databaseName);

            $this->runProcess(
                [
                    $this->binary('pg_restore'),
                    '--no-owner',
                    '--no-privileges',
                    '--exit-on-error',
                    '--dbname='.$databaseName,
                    $extractDir.DIRECTORY_SEPARATOR.'database.dump',
                ],
                $env,
                'pg_restore',
            );

            $restoredCounts = $this->verifyDatabase($databaseName, $manifest);
            $copied = $this->copyPrivateFiles($extractDir, $storageDir, $manifest);

            return [
                'tables' => $restoredCounts,
                'migration' => $manifest->migration,
                'migration_count' => $manifest->migrationCount,
                'files' => $copied,
                'archive_sha256' => $archiveSha,
            ];
        } finally {
            $this->deleteDirectory($workDir);
        }
    }

    public function createEmptyDatabase(string $databaseName): void
    {
        $this->assertDatabaseName($databaseName);

        $pdo = $this->maintenanceConnection();
        $pdo->exec('CREATE DATABASE '.self::quoteIdentifier($databaseName));
    }

    public function dropDatabase(string $databaseName): void
    {
        $this->assertDatabaseName($databaseName);

        $pdo = $this->maintenanceConnection();
        $pdo->exec('DROP DATABASE IF EXISTS '.self::quoteIdentifier($databaseName).' WITH (FORCE)');
    }

    public function assertEmptyTestDatabase(string $databaseName): void
    {
        $this->assertDatabaseName($databaseName);

        $pdo = $this->connect($databaseName);
        $count = (int) $pdo->query(
            "SELECT count(*) FROM information_schema.tables WHERE table_schema NOT IN ('pg_catalog', 'information_schema')",
        )->fetchColumn();

        if ($count !== 0) {
            throw new ExportException('Database tujuan restore harus kosong.');
        }
    }

    public function assertDatabaseName(string $databaseName): void
    {
        if (preg_match('/^vesa_[a-z0-9_]*test[a-z0-9_]*$/', $databaseName) !== 1) {
            throw new ExportException('Nama database tujuan restore harus berupa database uji (pola vesa_*test*).');
        }
    }

    /**
     * @return array<string, int>
     */
    private function verifyDatabase(string $databaseName, ExportManifest $manifest): array
    {
        $pdo = $this->connect($databaseName);

        $tables = $pdo->query(
            "SELECT table_name FROM information_schema.tables WHERE table_schema = 'public' AND table_type = 'BASE TABLE' ORDER BY table_name",
        )->fetchAll(PDO::FETCH_COLUMN);

        $expectedTables = array_keys($manifest->tables);
        sort($expectedTables);

        $actualTables = array_map('strval', $tables);

        if ($actualTables !== $expectedTables) {
            throw new ExportException('Daftar tabel hasil restore tidak sama dengan manifest.');
        }

        $counts = [];

        foreach ($manifest->tables as $table => $expected) {
            $actual = (int) $pdo->query('SELECT count(*) FROM '.self::quoteIdentifier($table))->fetchColumn();

            if ($actual !== $expected) {
                throw new ExportException("Jumlah baris tabel {$table} hasil restore ({$actual}) tidak sama dengan manifest ({$expected}).");
            }

            $counts[$table] = $actual;
        }

        $migrationCount = (int) $pdo->query('SELECT count(*) FROM migrations')->fetchColumn();
        $latestMigration = (string) ($pdo->query('SELECT migration FROM migrations ORDER BY id DESC LIMIT 1')->fetchColumn() ?: '');

        if ($migrationCount !== $manifest->migrationCount || $latestMigration !== $manifest->migration) {
            throw new ExportException('Jumlah atau versi migrasi hasil restore tidak sama dengan manifest.');
        }

        return $counts;
    }

    private function copyPrivateFiles(string $extractDir, string $storageDir, ExportManifest $manifest): int
    {
        $target = rtrim($storageDir, '\\/');

        if (! is_dir($target) && ! @mkdir($target, 0700, true) && ! is_dir($target)) {
            throw new ExportException('Direktori storage tujuan restore tidak dapat dibuat.');
        }

        $copied = 0;

        foreach ($manifest->files as $file) {
            $path = $file['path'];

            if (! str_starts_with($path, 'documents/final/') && ! str_starts_with($path, 'business-assets/')) {
                continue;
            }

            $source = $extractDir.DIRECTORY_SEPARATOR.str_replace('/', DIRECTORY_SEPARATOR, $path);
            $destination = $target.DIRECTORY_SEPARATOR.str_replace('/', DIRECTORY_SEPARATOR, $path);
            $directory = dirname($destination);

            if (! is_dir($directory) && ! @mkdir($directory, 0700, true) && ! is_dir($directory)) {
                throw new ExportException('Direktori storage tujuan restore tidak dapat dibuat.');
            }

            if (! @copy($source, $destination)) {
                throw new ExportException("Berkas {$path} tidak dapat disalin ke storage tujuan.");
            }

            $copied++;
        }

        return $copied;
    }

    private function maintenanceConnection(): PDO
    {
        return $this->connect('postgres');
    }

    private function connect(string $databaseName): PDO
    {
        $config = config('database.connections.pgsql');

        $dsn = sprintf(
            'pgsql:host=%s;port=%s;dbname=%s',
            (string) $config['host'],
            (string) $config['port'],
            $databaseName,
        );

        return new PDO($dsn, (string) $config['username'], (string) ($config['password'] ?? ''), [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        ]);
    }

    /**
     * @return array<string, string>
     */
    private function pgEnv(string $databaseName): array
    {
        $config = config('database.connections.pgsql');

        return [
            'PGHOST' => (string) $config['host'],
            'PGPORT' => (string) $config['port'],
            'PGDATABASE' => $databaseName,
            'PGUSER' => (string) $config['username'],
            'PGPASSWORD' => (string) ($config['password'] ?? ''),
            'PGCONNECT_TIMEOUT' => '10',
        ];
    }

    /**
     * @param  list<string>  $command
     * @param  array<string, string>|null  $env
     */
    private function runProcess(array $command, ?array $env, string $label): void
    {
        $process = new Process($command, null, $env, null, 600);

        try {
            $process->run();
        } catch (Throwable $exception) {
            throw new ExportException("Perintah {$label} gagal dijalankan.", 0, $exception);
        }

        if (! $process->isSuccessful()) {
            $error = trim($process->getErrorOutput());
            $error = $error === '' ? '' : ' '.mb_substr($error, 0, 300);

            throw new ExportException("Perintah {$label} gagal (kode {$process->getExitCode()}).{$error}");
        }
    }

    private function binary(string $name): string
    {
        return (string) config("vesa.export.binaries.{$name}", $name);
    }

    private function deleteDirectory(string $directory): void
    {
        if (! is_dir($directory)) {
            return;
        }

        $iterator = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($directory, FilesystemIterator::SKIP_DOTS),
            RecursiveIteratorIterator::CHILD_FIRST,
        );

        /** @var SplFileInfo $file */
        foreach ($iterator as $file) {
            if ($file->isDir() && ! $file->isLink()) {
                @rmdir($file->getPathname());
            } else {
                @unlink($file->getPathname());
            }
        }

        @rmdir($directory);
    }

    private static function quoteIdentifier(string $identifier): string
    {
        return '"'.str_replace('"', '""', $identifier).'"';
    }
}
