<?php

namespace App\Services\Documents\Pdf;

use Dompdf\Dompdf;
use Dompdf\Options;
use Illuminate\Support\Facades\Storage;
use InvalidArgumentException;
use RuntimeException;

final class DompdfRenderer implements DocumentPdfRenderer
{
    /**
     * @param  array<string, mixed>  $payload
     */
    public function render(array $payload): string
    {
        $type = (string) ($payload['type'] ?? 'invoice');

        if (! in_array($type, ['invoice', 'quote', 'receipt'], true)) {
            throw new InvalidArgumentException("Jenis dokumen tidak dikenal: {$type}.");
        }

        $html = view('pdf.'.$type, [
            'view' => $payload,
            'assets' => $this->assets($payload),
            'margin' => (string) config("documents.margin.{$type}", '36pt 40pt 42pt 40pt'),
        ])->render();

        $options = new Options;
        $options->setDefaultFont((string) config('documents.font_family', 'DejaVu Sans'));
        $options->setIsRemoteEnabled(false);
        $options->setIsPhpEnabled(false);
        $options->setIsJavascriptEnabled(false);
        $options->setChroot([storage_path('app/private')]);
        $options->setTempDir(sys_get_temp_dir());

        $dompdf = new Dompdf($options);
        $dompdf->loadHtml($html, 'UTF-8');

        $paper = config("documents.paper.{$type}", ['size' => 'a4', 'orientation' => 'portrait']);
        $dompdf->setPaper($paper['size'], $paper['orientation']);
        $dompdf->render();

        $output = $dompdf->output();

        if (! is_string($output) || ! str_starts_with($output, '%PDF-')) {
            throw new RuntimeException('Renderer PDF tidak menghasilkan berkas PDF yang valid.');
        }

        return $output;
    }

    /**
     * @param  array<string, mixed>  $payload
     * @return array{logo: ?string, stamp: ?string, signature: ?string}
     */
    private function assets(array $payload): array
    {
        $profile = is_array($payload['profile'] ?? null) ? $payload['profile'] : [];

        return [
            'logo' => $this->assetDataUri($profile['logo_path'] ?? null, true),
            'stamp' => $this->assetDataUri($profile['stamp_path'] ?? null, false),
            'signature' => $this->assetDataUri($profile['signature_path'] ?? null, false),
        ];
    }

    private function assetDataUri(mixed $path, bool $allowJpeg): ?string
    {
        if (! is_string($path) || $path === '') {
            return null;
        }

        if (preg_match('#^business-assets/[A-Za-z0-9._-]+\.(png|jpe?g)$#', $path, $matches) !== 1) {
            return null;
        }

        $extension = strtolower($matches[1]);

        if (! $allowJpeg && $extension !== 'png') {
            return null;
        }

        try {
            $disk = Storage::disk((string) config('documents.disk', 'private'));

            if (! $disk->exists($path)) {
                return null;
            }

            $contents = $disk->get($path);
        } catch (\Throwable) {
            return null;
        }

        if (! is_string($contents) || $contents === '') {
            return null;
        }

        if (strlen($contents) > (int) config('documents.asset_max_bytes', 1_048_576)) {
            return null;
        }

        if ($extension === 'png') {
            if (! str_starts_with($contents, "\x89PNG\r\n\x1a\n")) {
                return null;
            }
            $mime = 'image/png';
        } else {
            if (! str_starts_with($contents, "\xFF\xD8\xFF")) {
                return null;
            }
            $mime = 'image/jpeg';
        }

        return 'data:'.$mime.';base64,'.base64_encode($contents);
    }
}
