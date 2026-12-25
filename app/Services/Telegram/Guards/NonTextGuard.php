<?php

namespace App\Services\Telegram\Guards;

use App\Models\IncomingMessage;
use App\Services\Messaging\Outbox;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

final class NonTextGuard
{
    public const REPLY = 'Jenis pesan ini belum didukung. Silakan kirim teks untuk pencatatan.';

    public function __construct(
        private readonly Outbox $outbox,
    ) {}

    public function shouldHandle(IncomingMessage $message): bool
    {
        return $message->update_type === 'message'
            && $message->update_kind !== 'text'
            && $message->update_kind !== 'callback_query';
    }

    public function handle(IncomingMessage $message): void
    {
        DB::transaction(function () use ($message): void {
            $this->outbox->enqueue(
                "nontext:{$message->update_id}",
                (int) ($message->chat_id ?? $message->telegram_id),
                'teks',
                ['text' => self::REPLY],
                $message->telegram_id,
            );

            DB::table('pesan_masuk')
                ->where('id', $message->id)
                ->update([
                    'status' => 'dilewati',
                    'processed_at' => CarbonImmutable::now('UTC'),
                    'lease_until' => null,
                    'last_error' => null,
                ]);
        });
    }
}
