<?php

use App\Models\User;
use App\Services\Documents\DocumentDraftService;
use App\Services\Payments\ReceiptService;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;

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

$wait = (float) ($payload['start_at'] ?? 0) - microtime(true);

if ($wait > 0) {
    usleep((int) ($wait * 1_000_000));
}

try {
    $actor = User::query()->where('email', (string) $payload['actor'])->firstOrFail();
    $operation = (string) $payload['operation'];

    if ($operation === 'receipt_from_payments') {
        $receipts = $app->make(ReceiptService::class);
        $data = [
            'issued_on' => (string) $payload['issued_on'],
        ];
        $draft = $receipts->prepareFromPayments(
            (int) $payload['invoice_id'],
            [(int) $payload['payment_id']],
            $data,
        );

        if (! empty($payload['ready_file'])) {
            file_put_contents((string) $payload['ready_file'], 'ready');
        }

        $receipt = $receipts->saveDraft($draft, $actor);
    } elseif ($operation === 'receipt_from_direct_payment') {
        $draft = $payload['draft'];

        if (! empty($payload['ready_file'])) {
            file_put_contents((string) $payload['ready_file'], 'ready');
        }

        $receipt = $app->make(DocumentDraftService::class)->create($draft, $actor);
    } else {
        throw new InvalidArgumentException('Operasi child tidak dikenal: '.$operation);
    }

    echo json_encode([
        'ok' => true,
        'receipt_id' => (int) $receipt->id,
        'status' => $receipt->status?->value ?? (string) $receipt->status,
    ], JSON_THROW_ON_ERROR)."\n";
} catch (ValidationException $exception) {
    echo json_encode([
        'ok' => false,
        'error_class' => $exception::class,
        'errors' => $exception->errors(),
    ], JSON_THROW_ON_ERROR)."\n";
} catch (Throwable $exception) {
    echo json_encode([
        'ok' => false,
        'error_class' => $exception::class,
        'message' => $exception->getMessage(),
    ], JSON_THROW_ON_ERROR)."\n";
}
