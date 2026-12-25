<?php

namespace App\Support;

use InvalidArgumentException;

final class TelegramMode
{
    public const WEBHOOK = 'webhook';

    public const POLLING = 'polling';

    public static function current(): string
    {
        $mode = config('telegram.mode');

        if (! is_string($mode) || trim($mode) === '') {
            $mode = config('services.telegram.mode');
        }

        $mode = strtolower(trim((string) $mode));

        return $mode === '' ? self::WEBHOOK : $mode;
    }

    public static function isWebhook(): bool
    {
        return self::current() === self::WEBHOOK;
    }

    public static function isPolling(): bool
    {
        return self::current() === self::POLLING;
    }

    public static function assertValid(): void
    {
        if (! in_array(self::current(), [self::WEBHOOK, self::POLLING], true)) {
            throw new InvalidArgumentException('Mode Telegram harus webhook atau polling; keduanya tidak dapat aktif bersamaan.');
        }
    }
}
