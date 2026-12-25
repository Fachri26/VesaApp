<?php

use App\Services\Parser\Decision\EntryDraft;
use App\Services\Schedules\ScheduleWriter;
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
    $schedule = app(ScheduleWriter::class)->createFromBot(
        EntryDraft::fromArray($payload['draft']),
        'terjadwal',
        'bot',
        null,
        'tester',
    );

    echo $schedule->code."\n";
} catch (Throwable $exception) {
    fwrite(STDERR, $exception::class.': '.$exception->getMessage()."\n");
    exit(2);
}
