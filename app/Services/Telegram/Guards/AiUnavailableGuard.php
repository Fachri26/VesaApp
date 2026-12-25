<?php

namespace App\Services\Telegram\Guards;

use App\Models\IncomingMessage;
use App\Services\Messaging\Outbox;

final class AiUnavailableGuard
{
    public const REPLY = 'Pencatatan perlu dilakukan manual lewat web. Pesan Anda tetap tersimpan.';

    public function __construct(
        private readonly Outbox $outbox,
    ) {}

    public function reply(IncomingMessage $message): void
    {
        $this->outbox->enqueue(
            "ai_unavailable:{$message->update_id}",
            (int) ($message->chat_id ?? $message->telegram_id),
            'teks',
            ['text' => self::REPLY],
            $message->telegram_id,
        );
    }
}
