<?php

namespace App\Services\Business;

use Illuminate\Contracts\Filesystem\Filesystem;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;

class AssetStore
{
    public const DISK = 'private';

    public const DIRECTORY = 'business-assets';

    public const MAX_BYTES = 1_048_576;

    /**
     * @var array<string, list<string>>
     */
    private const ALLOWED_MIME = [
        'logo' => ['image/png', 'image/jpeg'],
        'stamp' => ['image/png'],
        'signature' => ['image/png'],
    ];

    /**
     * @var array<string, string>
     */
    private const EXTENSIONS = [
        'image/png' => 'png',
        'image/jpeg' => 'jpg',
    ];

    /**
     * @var array<string, string>
     */
    private const FIELDS = [
        'logo' => 'logo_path',
        'stamp' => 'stamp_path',
        'signature' => 'signature_path',
    ];

    public static function pathField(string $asset): string
    {
        return self::FIELDS[$asset] ?? throw new \InvalidArgumentException("Aset tidak dikenal: {$asset}.");
    }

    public function disk(): Filesystem
    {
        return Storage::disk(self::DISK);
    }

    /**
     * Menyimpan berkas dengan nama berbasis hash isi. Berkas lama tidak pernah ditimpa.
     */
    public function store(string $asset, UploadedFile $file): string
    {
        if (! isset(self::ALLOWED_MIME[$asset])) {
            throw new \InvalidArgumentException("Aset tidak dikenal: {$asset}.");
        }

        if (! $file->isValid()) {
            throw ValidationException::withMessages([
                $asset => 'Berkas gagal diunggah.',
            ]);
        }

        if ($file->getSize() > self::MAX_BYTES) {
            throw ValidationException::withMessages([
                $asset => 'Ukuran berkas maksimal 1 MB.',
            ]);
        }

        $mime = $file->getMimeType();

        if (! is_string($mime) || ! in_array($mime, self::ALLOWED_MIME[$asset], true)) {
            $allowed = $asset === 'logo' ? 'PNG atau JPG' : 'PNG';

            throw ValidationException::withMessages([
                $asset => "Berkas harus berupa gambar {$allowed} yang valid (SVG tidak diizinkan).",
            ]);
        }

        $contents = file_get_contents($file->getRealPath());

        if ($contents === false || $contents === '') {
            throw ValidationException::withMessages([
                $asset => 'Berkas kosong atau tidak dapat dibaca.',
            ]);
        }

        if (strlen($contents) > self::MAX_BYTES) {
            throw ValidationException::withMessages([
                $asset => 'Ukuran berkas maksimal 1 MB.',
            ]);
        }

        $extension = self::EXTENSIONS[$mime];
        $hash = hash('sha256', $contents);
        $path = self::DIRECTORY.'/'.$hash.'.'.$extension;

        $disk = $this->disk();

        if (! $disk->exists($path)) {
            $disk->put($path, $contents);
        }

        return $path;
    }

    public function delete(string $path): void
    {
        if ($path === '' || str_contains($path, '..') || ! str_starts_with($path, self::DIRECTORY.'/')) {
            return;
        }

        $this->disk()->delete($path);
    }

    public function mimeFor(string $path): string
    {
        $extension = strtolower(pathinfo($path, PATHINFO_EXTENSION));

        return $extension === 'jpg' || $extension === 'jpeg' ? 'image/jpeg' : 'image/png';
    }
}
