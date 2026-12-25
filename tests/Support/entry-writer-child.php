<?php

use App\Models\Schedule;
use App\Services\Audit\EntryWriter;
use App\Services\Audit\VersionMismatchException;
use Illuminate\Contracts\Console\Kernel;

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

$wait = (float) $payload['start_at'] - microtime(true);
if ($wait > 0) {
    usleep((int) ($wait * 1_000_000));
}

try {
    $entry = Schedule::query()->findOrFail($payload['id']);

    app(EntryWriter::class)->update(
        $entry,
        $payload['expected_version'],
        $payload['changes'],
        $payload['actor'],
        'admin',
    );

    echo "OK\n";
} catch (VersionMismatchException $exception) {
    echo 'MISMATCH:'.($exception->currentVersion ?? 'null')."\n";
} catch (Throwable $exception) {
    fwrite(STDERR, $exception::class.': '.$exception->getMessage()."\n");
    exit(2);
}
