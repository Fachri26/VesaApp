<?php

$mode = strtolower(trim((string) (env('TELEGRAM_MODE') ?: 'webhook')));

if (! in_array($mode, ['webhook', 'polling'], true)) {
    throw new InvalidArgumentException('TELEGRAM_MODE harus webhook atau polling.');
}

return [
    // Satu mode aktif; webhook dan polling saling eksklusif.
    'mode' => $mode,

    'client_timeout' => (int) env('TELEGRAM_CLIENT_TIMEOUT', 10),

    'polling' => [
        'timeout' => (int) env('TELEGRAM_POLL_TIMEOUT', 25),
        'limit' => (int) env('TELEGRAM_POLL_LIMIT', 100),
        'sleep_ms' => (int) env('TELEGRAM_POLL_SLEEP_MS', 250),
    ],

    'webhook' => [
        'rate_limit_per_minute' => (int) env('TELEGRAM_WEBHOOK_RATE_LIMIT', 120),
    ],
];
