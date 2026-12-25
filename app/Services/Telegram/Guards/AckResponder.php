<?php

namespace App\Services\Telegram\Guards;

use App\Models\IncomingMessage;
use App\Services\Messaging\Outbox;
use Carbon\CarbonImmutable;

final class AckResponder
{
    public const TEXT = 'Diterima, sedang diproses';

    public function __construct(
        private readonly Outbox $outbox,
    ) {}

    public function handle(int $messageId): bool
    {
        $message = IncomingMessage::query()->find($messageId);

        if (! $message instanceof IncomingMessage) {
            return false;
        }

        if (! in_array($message->status->value, ['menunggu', 'diproses'], true)) {
            return false;
        }

        $delaySeconds = max(0, (int) config('vesa.timeouts.ack_delay_seconds', 3));
        $receivedAt = CarbonImmutable::instance($message->received_at)->setTimezone('UTC');

        if (CarbonImmutable::now('UTC')->lessThan($receivedAt->addSeconds($delaySeconds))) {
            return false;
        }

        $this->outbox->enqueue(
            "ack:{$message->update_id}",
            (int) ($message->chat_id ?? $message->telegram_id),
            'teks',
            ['text' => self::TEXT],
            $message->telegram_id,
        );

        return true;
    }
}
