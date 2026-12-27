<?php

use App\Services\Telegram\UpdateIntake;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Carbon;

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

$wait = (float) $payload['start_at'] - microtime(true);
if ($wait > 0) {
    usleep((int) ($wait * 1_000_000));
}

try {
    $result = app(UpdateIntake::class)->handle($payload['update']);

    echo $result === null ? "SKIP\n" : "INSERTED:{$result->id}\n";
} catch (Throwable $exception) {
    fwrite(STDERR, $exception::class.': '.$exception->getMessage()."\n");
    exit(2);
}
