<?php

namespace App\Services\Export;

use Carbon\CarbonImmutable;
use FilesystemIterator;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use SplFileInfo;

/**
 * Manifest arsip ekspor: metadata, jumlah baris per tabel, dan daftar berkas
 * beserta sha256 dan ukurannya.
 */
final class ExportManifest
{
    public const FORMAT_VERSION = 1;

    public const FILENAME = 'manifest.json';

    /**
     * @param  array<string, int>  $tables
     * @param  list<array{path: string, sha256: string, size: int}>  $files
     */
    public function __construct(
        public readonly string $createdAt,
        public readonly string $migration,
        public readonly int $migrationCount,
        public readonly string $trigger,
        public readonly ?string $snapshot,
        public readonly array $tables,
        public readonly array $files = [],
    ) {}

    /**
     * Memindai seluruh berkas di direktori staging (kecuali manifest.json)
     * dan menyusun manifest dengan hash serta ukuran sebenarnya.
     *
     * @param  array<string, int>  $tables
     */
    public static function scan(
        string $stagingDir,
        string $migration,
        int $migrationCount,
        string $trigger,
        ?string $snapshot,
        array $tables,
    ): self {
        ksort($tables);

        $files = [];
        $iterator = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($stagingDir, FilesystemIterator::SKIP_DOTS),
        );

        /** @var SplFileInfo $file */
        foreach ($iterator as $file) {
            if (! $file->isFile()) {
                continue;
            }

            $relative = str_replace('\\', '/', substr($file->getPathname(), strlen(rtrim($stagingDir, '\\/')) + 1));

            if ($relative === self::FILENAME) {
                continue;
            }

            $hash = hash_file('sha256', $file->getPathname());

            if ($hash === false) {
                throw new ExportException("Berkas staging tidak dapat dihitung hash-nya: {$relative}.");
            }

            $files[] = [
                'path' => $relative,
                'sha256' => $hash,
                'size' => (int) $file->getSize(),
            ];
        }

        usort($files, static fn (array $a, array $b): int => strcmp($a['path'], $b['path']));

        return new self(
            createdAt: CarbonImmutable::now('UTC')->toIso8601ZuluString(),
            migration: $migration,
            migrationCount: $migrationCount,
            trigger: $trigger,
            snapshot: $snapshot,
            tables: $tables,
            files: $files,
        );
    }

    /**
     * @return array{format_version: int, created_at: string, migration: string, migration_count: int, trigger: string, snapshot: string|null, tables: array<string, int>, files: list<array{path: string, sha256: string, size: int}>, total_size: int}
     */
    public function toArray(): array
    {
        return [
            'format_version' => self::FORMAT_VERSION,
            'created_at' => $this->createdAt,
            'migration' => $this->migration,
            'migration_count' => $this->migrationCount,
            'trigger' => $this->trigger,
            'snapshot' => $this->snapshot,
            'tables' => $this->tables,
            'files' => $this->files,
            'total_size' => $this->totalSize(),
        ];
    }

    public function toJson(): string
    {
        return json_encode(
            $this->toArray(),
            JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE,
        )."\n";
    }

    public static function fromJson(string $json): self
    {
        try {
            $data = json_decode($json, true, 512, JSON_THROW_ON_ERROR);
        } catch (\JsonException $exception) {
            throw new ExportException('Manifest arsip tidak dapat dibaca.', 0, $exception);
        }

        if (! is_array($data) || ($data['format_version'] ?? null) !== self::FORMAT_VERSION) {
            throw new ExportException('Versi format manifest arsip tidak didukung.');
        }

        foreach (['created_at', 'migration', 'migration_count', 'trigger', 'tables', 'files', 'total_size'] as $key) {
            if (! array_key_exists($key, $data)) {
                throw new ExportException("Manifest arsip tidak lengkap: {$key} tidak ada.");
            }
        }

        if (! is_array($data['tables']) || ! is_array($data['files'])) {
            throw new ExportException('Manifest arsip tidak valid.');
        }

        $tables = [];

        foreach ($data['tables'] as $table => $count) {
            if (! is_string($table) || ! is_int($count) || $count < 0) {
                throw new ExportException('Jumlah baris pada manifest tidak valid.');
            }

            $tables[$table] = $count;
        }

        $files = [];

        foreach ($data['files'] as $file) {
            if (
                ! is_array($file)
                || ! is_string($file['path'] ?? null)
                || ! is_string($file['sha256'] ?? null)
                || ! is_int($file['size'] ?? null)
            ) {
                throw new ExportException('Daftar berkas pada manifest tidak valid.');
            }

            self::assertSafeRelativePath($file['path']);

            $files[] = [
                'path' => $file['path'],
                'sha256' => $file['sha256'],
                'size' => $file['size'],
            ];
        }

        return new self(
            createdAt: (string) $data['created_at'],
            migration: (string) $data['migration'],
            migrationCount: (int) $data['migration_count'],
            trigger: (string) $data['trigger'],
            snapshot: is_string($data['snapshot'] ?? null) ? $data['snapshot'] : null,
            tables: $tables,
            files: $files,
        );
    }

    public function totalSize(): int
    {
        $total = 0;

        foreach ($this->files as $file) {
            $total += $file['size'];
        }

        return $total;
    }

    /**
     * Memastikan setiap berkas di manifest ada, ukurannya sama, dan sha256-nya cocok.
     */
    public function verifyFiles(string $baseDir): void
    {
        $base = rtrim($baseDir, '\\/');

        foreach ($this->files as $file) {
            self::assertSafeRelativePath($file['path']);
            $path = $base.DIRECTORY_SEPARATOR.str_replace('/', DIRECTORY_SEPARATOR, $file['path']);

            if (! is_file($path)) {
                throw new ExportException("Berkas arsip tidak ditemukan: {$file['path']}.");
            }

            if (filesize($path) !== $file['size']) {
                throw new ExportException("Ukuran berkas arsip tidak cocok: {$file['path']}.");
            }

            if (hash_file('sha256', $path) !== $file['sha256']) {
                throw new ExportException("Hash berkas arsip tidak cocok: {$file['path']}.");
            }
        }
    }

    public static function assertSafeRelativePath(string $path): void
    {
        if (
            $path === ''
            || str_starts_with($path, '/')
            || str_starts_with($path, '\\')
            || preg_match('/^[A-Za-z]:/', $path) === 1
            || str_contains($path, '..')
            || str_contains($path, "\0")
        ) {
            throw new ExportException("Path berkas arsip tidak aman: {$path}.");
        }
    }
}
