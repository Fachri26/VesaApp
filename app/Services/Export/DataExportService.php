<?php

namespace App\Services\Export;

use App\Services\Audit\AuditLogger;
use Carbon\CarbonImmutable;
use FilesystemIterator;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use PDO;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use SplFileInfo;
use Symfony\Component\Process\Process;
use Throwable;

/**
 * Ekspor seluruh data ke arsip terenkripsi di disk privat.
 *
 * database.dump, data/*.csv, dan data/*.json diambil dari satu snapshot
 * PostgreSQL (REPEATABLE READ READ ONLY + pg_export_snapshot) agar konsisten.
 */
class DataExportService
{
    /**
     * Tabel ber-jsonb yang juga ditulis sebagai JSON terstruktur.
     *
     * @var array<string, array{columns: list<string>, json: list<string>}>
     */
    private const JSON_TABLES = [
        'document_snapshots' => [
            'columns' => ['id', 'document_id', 'version', 'data', 'pdf_path', 'created_at'],
            'json' => ['data'],
        ],
        'business_profile' => [
            'columns' => [
                'id', 'name', 'address', 'bank_account', 'phone', 'email',
                'default_payment_terms', 'default_warranty', 'default_notes',
                'created_at', 'updated_at',
            ],
            'json' => [],
        ],
        'settings' => [
            'columns' => ['key', 'value'],
            'json' => ['value'],
        ],
        'prayer_times' => [
            'columns' => ['date', 'name', 'at'],
            'json' => [],
        ],
    ];

    private const ARCHIVE_PATTERN = '/^vesa-export-\d{8}-\d{6}(-\d+)?\.tar\.(age|gpg)$/';

    public function __construct(
        private readonly AuditLogger $audit,
    ) {}

    public function run(string $actor, string $trigger): ExportResult
    {
        if (! in_array($trigger, ['manual', 'terjadwal'], true)) {
            throw new ExportException('Pemicu ekspor tidak dikenal.');
        }

        $encryption = $this->resolveEncryption();
        $this->assertBinary($this->binary('pg_dump'), 'pg_dump');
        $this->assertBinary($this->binary('tar'), 'tar');

        $this->assertDiskBudget();

        $exportsRoot = $this->exportsRoot();
        $stagingRoot = $this->stagingRoot();
        $this->ensureDirectory($exportsRoot);
        $this->ensureDirectory($stagingRoot);

        $ulid = strtolower((string) Str::ulid());
        $staging = $stagingRoot.DIRECTORY_SEPARATOR.$ulid;
        $tarPath = $stagingRoot.DIRECTORY_SEPARATOR.$ulid.'.tar';
        $tempEncrypted = $exportsRoot.DIRECTORY_SEPARATOR.'.tmp-'.$ulid;

        if (! @mkdir($staging, 0700, true) && ! is_dir($staging)) {
            throw new ExportException('Direktori staging ekspor tidak dapat dibuat.');
        }

        @chmod($staging, 0700);

        try {
            $pgpass = $staging.DIRECTORY_SEPARATOR.'.pgpass';
            $this->writePgpass($pgpass);
            $env = $this->pgEnv($pgpass);

            $snapshot = null;
            $rowCounts = [];
            $migration = '';
            $migrationCount = 0;
            $pdfPaths = [];

            $pdo = $this->openSnapshotConnection();

            try {
                $pdo->exec('BEGIN TRANSACTION ISOLATION LEVEL REPEATABLE READ READ ONLY');
                $snapshot = (string) $pdo->query('SELECT pg_export_snapshot()')->fetchColumn();

                $dumpFile = $staging.DIRECTORY_SEPARATOR.'database.dump';
                $this->runProcess(
                    [
                        $this->binary('pg_dump'),
                        '--format=custom',
                        '--no-owner',
                        '--no-privileges',
                        '--snapshot='.$snapshot,
                        '--file='.$dumpFile,
                    ],
                    $env,
                    'pg_dump',
                );
                @unlink($pgpass);

                [$rowCounts, $migration, $migrationCount, $pdfPaths] = $this->exportData($pdo, $staging);
                $pdo->exec('COMMIT');
            } catch (Throwable $exception) {
                if ($pdo->inTransaction()) {
                    try {
                        $pdo->exec('ROLLBACK');
                    } catch (Throwable) {
                        // transaksi sudah tidak aktif
                    }
                }

                throw $exception;
            } finally {
                $pdo = null;
                @unlink($pgpass);
            }

            $this->copyFinalPdfs($staging, $pdfPaths);
            $this->copyBusinessAssets($staging);

            $manifest = ExportManifest::scan(
                stagingDir: $staging,
                migration: $migration,
                migrationCount: $migrationCount,
                trigger: $trigger,
                snapshot: $snapshot,
                tables: $rowCounts,
            );

            if (file_put_contents($staging.DIRECTORY_SEPARATOR.ExportManifest::FILENAME, $manifest->toJson()) === false) {
                throw new ExportException('Manifest ekspor tidak dapat ditulis.');
            }

            $this->runProcess(
                [$this->binary('tar'), '-C', $staging, '-cf', $tarPath, '.'],
                null,
                'tar',
            );

            $this->encrypt($tarPath, $tempEncrypted, $encryption);
            @unlink($tarPath);

            $created = CarbonImmutable::now('UTC');
            $finalName = $this->uniqueArchiveName(
                $exportsRoot,
                'vesa-export-'.$created->format('Ymd-His').'.tar.'.$encryption['extension'],
            );
            $finalPath = $exportsRoot.DIRECTORY_SEPARATOR.$finalName;

            if (! @rename($tempEncrypted, $finalPath)) {
                throw new ExportException('Arsip ekspor tidak dapat dipindahkan ke direktori akhir.');
            }

            @chmod($finalPath, 0600);

            $sha256 = hash_file('sha256', $finalPath);
            $size = filesize($finalPath);

            if ($sha256 === false || $size === false) {
                @unlink($finalPath);

                throw new ExportException('Arsip ekspor tidak dapat diverifikasi setelah ditulis.');
            }

            $result = new ExportResult(
                id: $finalName,
                size: $size,
                sha256: $sha256,
                createdAt: $created,
                trigger: $trigger,
            );

            $rowCountList = [];

            foreach ($rowCounts as $table => $count) {
                $rowCountList[] = ['table' => $table, 'rows' => $count];
            }

            $this->audit->log($actor, 'data_export_created', [
                'id' => $finalName,
                'trigger' => $trigger,
                'actor' => $actor,
                'row_counts' => $rowCountList,
                'size' => $size,
                'sha256' => $sha256,
            ]);

            $this->cleanupOld();

            return $result;
        } finally {
            if (is_file($tarPath)) {
                @unlink($tarPath);
            }

            if (is_file($tempEncrypted)) {
                @unlink($tempEncrypted);
            }

            $this->deleteDirectory($staging);
        }
    }

    /**
     * Perkiraan ukuran arsip: ukuran database + berkas privat + 10% margin.
     */
    public function estimateSize(): int
    {
        $root = $this->privateRoot();
        $privateBytes = $this->directorySize($root.DIRECTORY_SEPARATOR.'documents'.DIRECTORY_SEPARATOR.'final')
            + $this->directorySize($root.DIRECTORY_SEPARATOR.'business-assets');

        $row = DB::selectOne('SELECT pg_database_size(current_database()) AS size');
        $databaseBytes = (int) ($row->size ?? 0);

        return (int) ceil(($privateBytes + $databaseBytes) * 1.1);
    }

    /**
     * Menghapus arsip yang melewati retensi hari atau berada di luar sejumlah arsip terbaru.
     * Tidak pernah menyentuh PDF final, aset, atau data database.
     *
     * @return list<string> nama arsip yang dihapus
     */
    public function cleanupOld(): array
    {
        $directory = $this->exportsRoot();

        if (! is_dir($directory)) {
            return [];
        }

        $retentionDays = max(1, (int) config('vesa.export.retention_days', 30));
        $keepLatest = max(1, (int) config('vesa.export.keep_latest', 3));
        $cutoff = CarbonImmutable::now('UTC')->getTimestamp() - ($retentionDays * 86_400);

        $archives = [];

        foreach (new FilesystemIterator($directory, FilesystemIterator::SKIP_DOTS) as $file) {
            /** @var SplFileInfo $file */
            if (! $file->isFile() || preg_match(self::ARCHIVE_PATTERN, $file->getFilename()) !== 1) {
                continue;
            }

            $archives[$file->getFilename()] = (int) $file->getMTime();
        }

        krsort($archives, SORT_STRING);

        $deleted = [];
        $index = 0;

        foreach ($archives as $name => $mtime) {
            $tooOld = $mtime < $cutoff;
            $beyondLatest = $index >= $keepLatest;
            $index++;

            if (! $tooOld && ! $beyondLatest) {
                continue;
            }

            if (@unlink($directory.DIRECTORY_SEPARATOR.$name)) {
                $deleted[] = $name;

                $this->audit->log('system', 'data_export_deleted', [
                    'id' => $name,
                    'reason' => 'retention',
                ]);
            }
        }

        return $deleted;
    }

    /**
     * Daftar arsip ekspor terbaru untuk halaman Pengaturan.
     *
     * @return list<array{id: string, size: int, created_at: string}>
     */
    public function listExports(): array
    {
        $directory = $this->exportsRoot();

        if (! is_dir($directory)) {
            return [];
        }

        $items = [];

        foreach (new FilesystemIterator($directory, FilesystemIterator::SKIP_DOTS) as $file) {
            /** @var SplFileInfo $file */
            if (! $file->isFile() || preg_match(self::ARCHIVE_PATTERN, $file->getFilename()) !== 1) {
                continue;
            }

            $items[] = [
                'id' => $file->getFilename(),
                'size' => (int) $file->getSize(),
                'created_at' => CarbonImmutable::createFromTimestampUTC($file->getMTime())->toIso8601ZuluString(),
            ];
        }

        usort($items, static fn (array $a, array $b): int => strcmp($b['id'], $a['id']));

        return $items;
    }

    public function findExportPath(string $id): ?string
    {
        if (preg_match(self::ARCHIVE_PATTERN, $id) !== 1) {
            return null;
        }

        $path = $this->exportsRoot().DIRECTORY_SEPARATOR.$id;

        return is_file($path) ? $path : null;
    }

    public function delete(string $id, string $actor): void
    {
        $path = $this->findExportPath($id);

        if ($path === null) {
            throw new ExportException('Arsip ekspor tidak ditemukan.');
        }

        if (! @unlink($path)) {
            throw new ExportException('Arsip ekspor tidak dapat dihapus.');
        }

        $this->audit->log($actor, 'data_export_deleted', [
            'id' => $id,
            'reason' => 'manual',
        ]);
    }

    /**
     * @return array{mode: string, extension: string, recipient: string, binary: string}
     */
    private function resolveEncryption(): array
    {
        if (filled(env('VESA_BACKUP_AGE_IDENTITY')) || filled(env('VESA_BACKUP_GPG_PRIVATE_KEY'))) {
            throw new ExportException('Kunci privat backup tidak boleh berada di server ekspor.');
        }

        $mode = strtolower(trim((string) config('vesa.export.encryption', 'age')));

        if ($mode === 'age') {
            $recipient = trim((string) config('vesa.export.age_recipient', ''));

            if ($recipient === '') {
                throw new ExportException('Kunci publik age (VESA_BACKUP_AGE_RECIPIENT) belum dikonfigurasi; ekspor ditolak.');
            }

            $binary = $this->binary('age');
            $this->assertBinary($binary, 'age');

            return ['mode' => 'age', 'extension' => 'age', 'recipient' => $recipient, 'binary' => $binary];
        }

        if ($mode === 'gpg') {
            $recipient = trim((string) config('vesa.export.gpg_recipient', ''));

            if ($recipient === '') {
                throw new ExportException('Kunci publik GPG (VESA_BACKUP_GPG_RECIPIENT) belum dikonfigurasi; ekspor ditolak.');
            }

            $binary = $this->binary('gpg');
            $this->assertBinary($binary, 'gpg');

            return ['mode' => 'gpg', 'extension' => 'gpg', 'recipient' => $recipient, 'binary' => $binary];
        }

        throw new ExportException('VESA_BACKUP_ENCRYPTION harus age atau gpg.');
    }

    /**
     * @param  array{mode: string, extension: string, recipient: string, binary: string}  $encryption
     */
    private function encrypt(string $input, string $output, array $encryption): void
    {
        if ($encryption['mode'] === 'age') {
            $this->runProcess(
                [$encryption['binary'], '--recipient', $encryption['recipient'], '--output', $output, $input],
                null,
                'age',
            );

            return;
        }

        $this->runProcess(
            [
                $encryption['binary'],
                '--batch',
                '--yes',
                '--trust-model',
                'always',
                '--recipient',
                $encryption['recipient'],
                '--output',
                $output,
                '--encrypt',
                $input,
            ],
            null,
            'gpg',
        );
    }

    private function assertDiskBudget(): void
    {
        $estimated = $this->estimateSize();
        $root = $this->privateRoot();
        $free = @disk_free_space($root);

        if ($free === false) {
            throw new ExportException('Ruang kosong disk tidak dapat diperiksa; ekspor dibatalkan.');
        }

        if ($free < $estimated * 2) {
            throw new ExportException(sprintf(
                'Ruang disk tidak cukup: perkiraan arsip %s byte, ruang kosong %s byte (butuh minimal 2x perkiraan).',
                number_format($estimated, 0, '.', ''),
                number_format((int) $free, 0, '.', ''),
            ));
        }
    }

    private function openSnapshotConnection(): PDO
    {
        $config = config('database.connections.pgsql');

        $dsn = sprintf(
            'pgsql:host=%s;port=%s;dbname=%s',
            (string) $config['host'],
            (string) $config['port'],
            (string) $config['database'],
        );

        return new PDO($dsn, (string) $config['username'], (string) ($config['password'] ?? ''), [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        ]);
    }

    private function writePgpass(string $path): void
    {
        $config = config('database.connections.pgsql');

        $escape = static fn (string $value): string => str_replace(['\\', ':'], ['\\\\', '\\:'], $value);

        $line = implode(':', [
            $escape((string) $config['host']),
            $escape((string) $config['port']),
            $escape((string) $config['database']),
            $escape((string) $config['username']),
            $escape((string) ($config['password'] ?? '')),
        ])."\n";

        if (file_put_contents($path, $line) === false) {
            throw new ExportException('Berkas kredensial sementara tidak dapat dibuat.');
        }

        @chmod($path, 0600);
    }

    /**
     * @return array<string, string>
     */
    private function pgEnv(?string $pgpass = null): array
    {
        $config = config('database.connections.pgsql');

        $env = [
            'PGHOST' => (string) $config['host'],
            'PGPORT' => (string) $config['port'],
            'PGDATABASE' => (string) $config['database'],
            'PGUSER' => (string) $config['username'],
            'PGCONNECT_TIMEOUT' => '10',
        ];

        if ($pgpass !== null) {
            $env['PGPASSFILE'] = $pgpass;
        }

        return $env;
    }

    /**
     * @return array{0: array<string, int>, 1: string, 2: int, 3: list<string>}
     */
    private function exportData(PDO $pdo, string $staging): array
    {
        $dataDir = $staging.DIRECTORY_SEPARATOR.'data';

        if (! @mkdir($dataDir, 0700, true) && ! is_dir($dataDir)) {
            throw new ExportException('Direktori data ekspor tidak dapat dibuat.');
        }

        $tables = $pdo->query(
            "SELECT table_name FROM information_schema.tables WHERE table_schema = 'public' AND table_type = 'BASE TABLE' ORDER BY table_name",
        )->fetchAll(PDO::FETCH_COLUMN);

        $rowCounts = [];
        $pdfPaths = [];

        foreach ($tables as $table) {
            $table = (string) $table;

            $columnsStatement = $pdo->prepare(
                'SELECT column_name FROM information_schema.columns WHERE table_schema = ? AND table_name = ? ORDER BY ordinal_position',
            );
            $columnsStatement->execute(['public', $table]);
            $columns = array_map('strval', $columnsStatement->fetchAll(PDO::FETCH_COLUMN));

            if ($columns === []) {
                continue;
            }

            $select = implode(', ', array_map(
                static fn (string $column): string => self::quoteIdentifier($column).'::text AS '.self::quoteIdentifier($column),
                $columns,
            ));

            $handle = fopen($dataDir.DIRECTORY_SEPARATOR.$table.'.csv', 'wb');

            if ($handle === false) {
                throw new ExportException("Berkas CSV tabel {$table} tidak dapat dibuat.");
            }

            try {
                fputcsv($handle, $columns, ',', '"', '');

                $count = 0;
                $statement = $pdo->query('SELECT '.$select.' FROM '.self::quoteIdentifier($table).' ORDER BY ctid');

                while (($row = $statement->fetch(PDO::FETCH_NUM)) !== false) {
                    fputcsv($handle, array_map(static fn (mixed $value): string => $value === null ? '' : (string) $value, $row), ',', '"', '');
                    $count++;

                    if ($table === 'document_snapshots') {
                        $pdfPath = $row[array_search('pdf_path', $columns, true)] ?? null;

                        if (is_string($pdfPath) && $pdfPath !== '') {
                            $pdfPaths[] = $pdfPath;
                        }
                    }
                }
            } finally {
                fclose($handle);
            }

            $rowCounts[$table] = $count;
        }

        foreach (self::JSON_TABLES as $table => $definition) {
            if (! in_array($table, $tables, true)) {
                continue;
            }

            $select = implode(', ', array_map(
                static fn (string $column): string => self::quoteIdentifier($column).'::text AS '.self::quoteIdentifier($column),
                $definition['columns'],
            ));

            $statement = $pdo->query('SELECT '.$select.' FROM '.self::quoteIdentifier($table).' ORDER BY ctid');
            $rows = [];

            while (($row = $statement->fetch(PDO::FETCH_ASSOC)) !== false) {
                foreach ($definition['json'] as $jsonColumn) {
                    $raw = $row[$jsonColumn] ?? null;
                    $row[$jsonColumn] = is_string($raw) ? json_decode($raw, true, 512, JSON_THROW_ON_ERROR) : null;
                }

                $rows[] = $row;
            }

            $json = json_encode($rows, JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE)."\n";

            if (file_put_contents($dataDir.DIRECTORY_SEPARATOR.$table.'.json', $json) === false) {
                throw new ExportException("Berkas JSON tabel {$table} tidak dapat dibuat.");
            }
        }

        $migration = (string) ($pdo->query('SELECT migration FROM migrations ORDER BY id DESC LIMIT 1')->fetchColumn() ?: '');
        $migrationCount = (int) $pdo->query('SELECT count(*) FROM migrations')->fetchColumn();

        return [$rowCounts, $migration, $migrationCount, array_values(array_unique($pdfPaths))];
    }

    /**
     * @param  list<string>  $pdfPaths
     */
    private function copyFinalPdfs(string $staging, array $pdfPaths): void
    {
        $root = $this->privateRoot();

        foreach ($pdfPaths as $path) {
            ExportManifest::assertSafeRelativePath($path);

            if (! str_starts_with($path, 'documents/final/')) {
                throw new ExportException("Path PDF final tidak dikenal: {$path}.");
            }

            $source = $root.DIRECTORY_SEPARATOR.str_replace('/', DIRECTORY_SEPARATOR, $path);

            if (! is_file($source)) {
                throw new ExportException("Berkas PDF final tidak ditemukan: {$path}.");
            }

            $this->copyFile($source, $staging.DIRECTORY_SEPARATOR.str_replace('/', DIRECTORY_SEPARATOR, $path));
        }
    }

    private function copyBusinessAssets(string $staging): void
    {
        $sourceDir = $this->privateRoot().DIRECTORY_SEPARATOR.'business-assets';

        if (! is_dir($sourceDir)) {
            return;
        }

        $iterator = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($sourceDir, FilesystemIterator::SKIP_DOTS),
        );

        /** @var SplFileInfo $file */
        foreach ($iterator as $file) {
            if (! $file->isFile()) {
                continue;
            }

            $relative = str_replace('\\', '/', substr($file->getPathname(), strlen($sourceDir) + 1));
            ExportManifest::assertSafeRelativePath($relative);

            $this->copyFile(
                $file->getPathname(),
                $staging.DIRECTORY_SEPARATOR.'business-assets'.DIRECTORY_SEPARATOR.str_replace('/', DIRECTORY_SEPARATOR, $relative),
            );
        }
    }

    private function copyFile(string $source, string $destination): void
    {
        $directory = dirname($destination);

        if (! is_dir($directory) && ! @mkdir($directory, 0700, true) && ! is_dir($directory)) {
            throw new ExportException('Direktori tujuan berkas ekspor tidak dapat dibuat.');
        }

        if (! @copy($source, $destination)) {
            throw new ExportException('Berkas ekspor tidak dapat disalin.');
        }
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

    private function assertBinary(string $binary, string $label): void
    {
        try {
            $process = new Process([$binary, '--version'], null, null, null, 15);
            $process->run();
        } catch (Throwable $exception) {
            throw new ExportException("Perintah {$label} tidak ditemukan atau tidak dapat dijalankan.", 0, $exception);
        }

        if (! $process->isSuccessful()) {
            throw new ExportException("Perintah {$label} tidak ditemukan atau tidak dapat dijalankan.");
        }
    }

    private function uniqueArchiveName(string $directory, string $name): string
    {
        if (! file_exists($directory.DIRECTORY_SEPARATOR.$name)) {
            return $name;
        }

        $extension = str_ends_with($name, '.tar.age') ? '.tar.age' : '.tar.gpg';
        $base = substr($name, 0, -strlen($extension));
        $counter = 2;

        while (file_exists($directory.DIRECTORY_SEPARATOR.$base.'-'.$counter.$extension)) {
            $counter++;
        }

        return $base.'-'.$counter.$extension;
    }

    private function ensureDirectory(string $directory): void
    {
        if (! is_dir($directory) && ! @mkdir($directory, 0700, true) && ! is_dir($directory)) {
            throw new ExportException('Direktori ekspor tidak dapat dibuat.');
        }
    }

    private function binary(string $name): string
    {
        return (string) config("vesa.export.binaries.{$name}", $name);
    }

    private function privateRoot(): string
    {
        $root = Storage::disk((string) config('vesa.export.disk', 'private'))->path('');

        return rtrim($root, '\\/');
    }

    private function stagingRoot(): string
    {
        return $this->privateRoot().DIRECTORY_SEPARATOR.(string) config('vesa.export.staging_directory', 'export-tmp');
    }

    private function exportsRoot(): string
    {
        return $this->privateRoot().DIRECTORY_SEPARATOR.(string) config('vesa.export.directory', 'exports');
    }

    private function directorySize(string $directory): int
    {
        if (! is_dir($directory)) {
            return 0;
        }

        $total = 0;
        $iterator = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($directory, FilesystemIterator::SKIP_DOTS),
        );

        /** @var SplFileInfo $file */
        foreach ($iterator as $file) {
            if ($file->isFile()) {
                $total += (int) $file->getSize();
            }
        }

        return $total;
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
