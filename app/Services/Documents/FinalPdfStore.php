<?php

namespace App\Services\Documents;

use Illuminate\Support\Facades\Storage;
use RuntimeException;

/**
 * Menyimpan PDF final di disk privat per dokumen dan per versi.
 * Nama berkas tidak pernah menimpa versi lain.
 */
class FinalPdfStore
{
    public function pathFor(int $documentId, int $version): string
    {
        return sprintf('documents/final/%d/v%d.pdf', $documentId, $version);
    }

    public function store(int $documentId, int $version, string $bytes): string
    {
        if (! str_starts_with($bytes, '%PDF-')) {
            throw new RuntimeException('Berkas PDF tidak valid.');
        }

        $path = $this->pathFor($documentId, $version);
        $disk = Storage::disk($this->disk());

        if ($disk->exists($path)) {
            throw new RuntimeException('Berkas PDF untuk versi ini sudah ada.');
        }

        $temp = tempnam(sys_get_temp_dir(), 'vesa-pdf-');

        if ($temp === false) {
            throw new RuntimeException('Berkas sementara PDF tidak dapat dibuat.');
        }

        try {
            if (file_put_contents($temp, $bytes) === false) {
                throw new RuntimeException('Berkas sementara PDF tidak dapat ditulis.');
            }

            $stream = fopen($temp, 'rb');

            if ($stream === false) {
                throw new RuntimeException('Berkas sementara PDF tidak dapat dibaca.');
            }

            try {
                $stored = $disk->writeStream($path, $stream);
            } finally {
                if (is_resource($stream)) {
                    fclose($stream);
                }
            }

            if ($stored === false) {
                $disk->delete($path);

                throw new RuntimeException('Berkas PDF final tidak dapat disimpan.');
            }
        } catch (\Throwable $exception) {
            $disk->delete($path);

            throw $exception;
        } finally {
            if (is_file($temp)) {
                @unlink($temp);
            }
        }

        return $path;
    }

    public function exists(string $path): bool
    {
        return Storage::disk($this->disk())->exists($path);
    }

    public function get(string $path): ?string
    {
        $disk = Storage::disk($this->disk());

        if (! $disk->exists($path)) {
            return null;
        }

        $contents = $disk->get($path);

        return is_string($contents) && $contents !== '' ? $contents : null;
    }

    public function delete(string $path): void
    {
        Storage::disk($this->disk())->delete($path);
    }

    private function disk(): string
    {
        return (string) config('documents.disk', 'private');
    }
}
