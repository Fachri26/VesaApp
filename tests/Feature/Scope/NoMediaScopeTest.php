<?php

namespace Tests\Feature\Scope;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Tests\TestCase;

class NoMediaScopeTest extends TestCase
{
    use RefreshDatabase;

    private const GUIDE = 'Foto unit dan voice note di luar lingkup. Perbarui docs/SCOPE.md dan minta keputusan pemilik sebelum menambah penyimpanan media.';

    public function test_skema_tidak_memuat_kolom_media_pada_tabel_unit_dan_pesan(): void
    {
        $columns = $this->columnsFor([
            'units',
            'unit_notes',
            'unit_status_logs',
            'pesan_masuk',
            'parse_results',
        ]);

        $this->assertSame([], $this->mediaSchemaViolations($columns), self::GUIDE);
    }

    public function test_negatif_kolom_photo_path_pada_units_dan_file_id_pada_pesan_masuk_terdeteksi(): void
    {
        $base = $this->columnsFor(['units', 'pesan_masuk']);

        $withPhotoPath = $base;
        $withPhotoPath['units'][] = 'photo_path';
        $this->assertNotEmpty($this->mediaSchemaViolations($withPhotoPath), self::GUIDE);

        $withFileId = $base;
        $withFileId['pesan_masuk'][] = 'file_id';
        $this->assertNotEmpty($this->mediaSchemaViolations($withFileId), self::GUIDE);
    }

    public function test_direktori_media_tidak_dibuat(): void
    {
        $paths = [
            storage_path('app/private/units'),
            storage_path('app/private/media'),
            storage_path('app/public/media'),
        ];

        foreach ($paths as $path) {
            $this->assertFalse(is_dir($path), self::GUIDE.' Direktori ditemukan: '.$path);
        }
    }

    public function test_tidak_ada_route_unggah_media_pada_modul_unit_atau_pesan(): void
    {
        $routes = $this->actualRoutes();

        $this->assertSame([], $this->mediaRouteViolations($routes), self::GUIDE);

        $negative = array_merge($routes, [[
            'methods' => ['POST'],
            'uri' => 'unit/{unit}/foto',
            'name' => 'units.photo.store',
        ]]);
        $this->assertNotEmpty($this->mediaRouteViolations($negative), self::GUIDE);

        $negativeMessage = array_merge($routes, [[
            'methods' => ['POST'],
            'uri' => 'telegram/media',
            'name' => 'telegram.media.store',
        ]]);
        $this->assertNotEmpty($this->mediaRouteViolations($negativeMessage), self::GUIDE);
    }

    public function test_manifes_dependensi_tidak_memuat_pustaka_media(): void
    {
        $composer = json_decode((string) file_get_contents(base_path('composer.json')), true, 512, JSON_THROW_ON_ERROR);
        $package = json_decode((string) file_get_contents(base_path('package.json')), true, 512, JSON_THROW_ON_ERROR);

        $this->assertSame([], $this->mediaDependencyViolations($composer, $package), self::GUIDE);

        $negativeComposer = $composer;
        $negativeComposer['require']['intervention/image'] = '*';
        $this->assertNotEmpty($this->mediaDependencyViolations($negativeComposer, $package), self::GUIDE);

        $negativePackage = $package;
        $negativePackage['dependencies']['react-voice-recorder'] = '*';
        $this->assertNotEmpty($this->mediaDependencyViolations($composer, $negativePackage), self::GUIDE);
    }

    /**
     * @param  list<string>  $tables
     * @return array<string, list<string>>
     */
    private function columnsFor(array $tables): array
    {
        $rows = DB::select(
            "SELECT table_name, column_name FROM information_schema.columns WHERE table_schema = 'public' AND table_name = ANY(?)",
            ['{'.implode(',', $tables).'}'],
        );

        $columns = array_fill_keys($tables, []);

        foreach ($rows as $row) {
            $columns[$row->table_name][] = (string) $row->column_name;
        }

        return $columns;
    }

    /**
     * @param  array<string, list<string>>  $columns
     * @return list<string>
     */
    private function mediaSchemaViolations(array $columns): array
    {
        $violations = [];

        foreach ($columns as $table => $names) {
            foreach ($names as $name) {
                if (preg_match('/(^|_)(photo|foto|image|gambar|voice|audio|video|media|attachment|lampiran|file)(_|$)|file_id|file_path|file_url|caption/i', $name) === 1) {
                    $violations[] = "{$table}.{$name}";
                }
            }
        }

        return $violations;
    }

    /**
     * @return list<array{methods: list<string>, uri: string, name: string}>
     */
    private function actualRoutes(): array
    {
        return array_map(
            static fn ($route): array => [
                'methods' => array_values($route->methods()),
                'uri' => (string) $route->uri(),
                'name' => (string) $route->getName(),
            ],
            Route::getRoutes()->getRoutes(),
        );
    }

    /**
     * @param  list<array{methods: list<string>, uri: string, name: string}>  $routes
     * @return list<string>
     */
    private function mediaRouteViolations(array $routes): array
    {
        $violations = [];

        foreach ($routes as $route) {
            $target = strtolower($route['uri'].' '.$route['name']);
            $inScopeModule = preg_match('/(^|\/)(unit|units|pesan|message|telegram)(\/|$)|(^|\.)(units?|pesan|message|telegram)\./i', $route['uri'].' '.$route['name']) === 1;

            if (! $inScopeModule) {
                continue;
            }

            if (preg_match('/(foto|photo|media|voice|audio|video|unggah|upload|lampiran|attachment)/i', $target) === 1) {
                $violations[] = implode('|', $route['methods']).' '.$route['uri'].' ('.$route['name'].')';
            }
        }

        return $violations;
    }

    /**
     * @param  array<string, mixed>  $composer
     * @param  array<string, mixed>  $package
     * @return list<string>
     */
    private function mediaDependencyViolations(array $composer, array $package): array
    {
        $names = array_merge(
            array_keys(is_array($composer['require'] ?? null) ? $composer['require'] : []),
            array_keys(is_array($composer['require-dev'] ?? null) ? $composer['require-dev'] : []),
            array_keys(is_array($package['dependencies'] ?? null) ? $package['dependencies'] : []),
            array_keys(is_array($package['devDependencies'] ?? null) ? $package['devDependencies'] : []),
        );

        $violations = [];

        foreach ($names as $name) {
            if (preg_match('/(ffmpeg|intervention\/image|image-upload|voice|audio|video|media|upload|multer|formidable|sharp|imagemin)/i', (string) $name) === 1) {
                $violations[] = (string) $name;
            }
        }

        return array_values(array_unique($violations));
    }
}
