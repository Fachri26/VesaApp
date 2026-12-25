<?php

namespace App\Jobs;

use App\Enums\MessageStatus;
use App\Models\IncomingMessage;
use App\Services\Messaging\Outbox;
use App\Services\Telegram\ConfirmationCallback;
use App\Services\Telegram\ConfirmationService;
use Carbon\CarbonImmutable;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

class ProcessCallbackQuery implements ShouldQueue
{
    use Dispatchable;
    use InteractsWithQueue;
    use Queueable;
    use SerializesModels;

    public int $tries = 1;

    public function __construct(
        public readonly int $messageId,
    ) {}

    public function handle(ConfirmationService $confirmations, Outbox $outbox): void
    {
        DB::transaction(function () use ($confirmations, $outbox): void {
            DB::statement("SET LOCAL TIME ZONE 'UTC'");
            $message = IncomingMessage::query()
                ->whereKey($this->messageId)
                ->lockForUpdate()
                ->first();

            if ($message === null || $message->update_type !== 'callback_query') {
                return;
            }

            if ($message->status === MessageStatus::Selesai) {
                return;
            }

            try {
                $callback = ConfirmationCallback::parse($message->callback_data);
            } catch (InvalidArgumentException) {
                $callback = false;
            }

            if ($callback === false) {
                $outbox->enqueue(
                    "answer:cb:{$message->id}",
                    (int) ($message->chat_id ?? 0),
                    'answer_callback',
                    [
                        'callback_query_id' => is_string($message->callback_query_id) && $message->callback_query_id !== ''
                            ? $message->callback_query_id
                            : (string) $message->update_id,
                        'text' => ConfirmationService::STALE_TEXT,
                        'show_alert' => false,
                    ],
                    $message->telegram_id,
                );
            } elseif ($callback instanceof ConfirmationCallback) {
                $confirmations->handleCallback($message, $callback);
            }

            DB::table('pesan_masuk')
                ->where('id', $message->id)
                ->update([
                    'status' => MessageStatus::Selesai->value,
                    'processed_at' => CarbonImmutable::now('UTC'),
                    'lease_until' => null,
                    'last_error' => null,
                ]);
        });
    }
}
