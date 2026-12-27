<?php

use App\Services\Documents\DocumentFinalizer;
use App\Services\Documents\Pdf\DocumentPdfRenderer;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Storage;

require __DIR__.'/../../vendor/autoload.php';

$payload = json_decode($argv[1], true, 512, JSON_THROW_ON_ERROR);

foreach ($payload['env'] as $key => $value) {
    if ($value === null || $value === '') {
        continue;
    }

    putenv("{$key}={$value}");
    $_ENV[$key] = $value;
    $_SERVER[$key] = $value;
}

$app = require __DIR__.'/../../bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();

if (! empty($payload['test_now'])) {
    $now = Carbon::parse((string) $payload['test_now']);
    Carbon::setTestNow($now);
    CarbonImmutable::setTestNow($now);
}

if (! empty($payload['storage_root'])) {
    $root = (string) $payload['storage_root'];

    if (! is_dir($root)) {
        mkdir($root, 0777, true);
    }

    config(['filesystems.disks.private.root' => $root]);
    Storage::forgetDisk('private');
}

if (! empty($payload['fake_pdf'])) {
    $app->instance(DocumentPdfRenderer::class, new class implements DocumentPdfRenderer
    {
        public function render(array $payload): string
        {
            return "%PDF-1.4\n% fake final pdf\n";
        }
    });
}

$wait = (float) $payload['start_at'] - microtime(true);

if ($wait > 0) {
    usleep((int) ($wait * 1_000_000));
}

try {
    $result = $app->make(DocumentFinalizer::class)->finalize(
        (int) $payload['document_id'],
        (string) $payload['actor'],
    );

    echo json_encode([
        'already' => $result->alreadyFinalized,
        'number' => $result->number,
        'status' => $result->status,
        'version' => $result->version,
        'pdf_path' => $result->pdfPath,
    ], JSON_THROW_ON_ERROR)."\n";
} catch (Throwable $exception) {
    fwrite(STDERR, $exception::class.': '.$exception->getMessage()."\n");
    exit(2);
}
