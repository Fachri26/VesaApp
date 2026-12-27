<?php

use App\Services\Export\DataExportService;
use Illuminate\Contracts\Console\Kernel;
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

if (! empty($payload['storage_root'])) {
    $root = (string) $payload['storage_root'];
    config(['filesystems.disks.private.root' => $root]);
    Storage::forgetDisk('private');
}

if (! empty($payload['age_recipient'])) {
    config(['vesa.export.age_recipient' => (string) $payload['age_recipient']]);
}

try {
    $result = $app->make(DataExportService::class)->run(
        (string) $payload['actor'],
        (string) $payload['trigger'],
    );

    echo json_encode($result->toArray(), JSON_THROW_ON_ERROR)."\n";
} catch (Throwable $exception) {
    fwrite(STDERR, $exception::class.': '.$exception->getMessage()."\n");
    exit(2);
}
