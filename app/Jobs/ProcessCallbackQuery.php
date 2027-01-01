<?php

namespace App\Jobs;

use App\Enums\MessageStatus;
use App\Models\IncomingMessage;
use App\Services\Bot\ExpenseCallbackHandler;
use App\Services\Bot\ScheduleCallbackHandler;
use App\Services\Messaging\Outbox;
use App\Services\Reminders\ReminderResponseHandler;
use App\Services\Telegram\ConfirmationCallback;
use App\Services\Telegram\ConfirmationService;
use App\Services\Telegram\ExpenseCallback;
use App\Services\Telegram\ScheduleCallback;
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

    public function handle(
        ConfirmationService $confirmations,
        Outbox $outbox,
        ?ScheduleCallbackHandler $scheduleCallbacks = null,
        ?ExpenseCallbackHandler $expenseCallbacks = null,
        ?ReminderResponseHandler $reminderResponses = null,
    ): void {
        $scheduleCallbacks ??= app(ScheduleCallbackHandler::class);
        $expenseCallbacks ??= app(ExpenseCallbackHandler::class);
        $reminderResponses ??= app(ReminderResponseHandler::class);

        DB::transaction(function () use ($confirmations, $outbox, $scheduleCallbacks, $expenseCallbacks, $reminderResponses): void {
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

            $data = $message->callback_data;

            if (is_string($data) && str_starts_with($data, 'r30:')) {
                $text = $reminderResponses->handle($message, $data);
                $this->answer($message, $outbox, $text);
                DB::table('pesan_masuk')
                    ->where('id', $message->id)
                    ->update([
                        'status' => MessageStatus::Selesai->value,
                        'processed_at' => CarbonImmutable::now('UTC'),
                        'lease_until' => null,
                        'last_error' => null,
                    ]);

                return;
            }

            try {
                $scheduleCallback = ScheduleCallback::parse($data);
            } catch (InvalidArgumentException) {
                $scheduleCallback = false;
            }

            try {
                $expenseCallback = ExpenseCallback::parse($data);
            } catch (InvalidArgumentException) {
                $expenseCallback = false;
            }

            if ($scheduleCallback instanceof ScheduleCallback) {
                $text = $scheduleCallbacks->handle($message, $scheduleCallback);
                $this->answer($message, $outbox, $text);
            } elseif ($expenseCallback instanceof ExpenseCallback) {
                $text = $expenseCallbacks->handle($message, $expenseCallback);
                $this->answer($message, $outbox, $text);
            } else {
                try {
                    $callback = ConfirmationCallback::parse($data);
                } catch (InvalidArgumentException) {
                    $callback = false;
                }

                if ($callback === false || $callback === null) {
                    $this->answer($message, $outbox, ConfirmationService::STALE_TEXT);
                } elseif ($callback instanceof ConfirmationCallback) {
                    $confirmations->handleCallback($message, $callback);
                }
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

    private function answer(IncomingMessage $message, Outbox $outbox, string $text): void
    {
        $callbackQueryId = is_string($message->callback_query_id) && $message->callback_query_id !== ''
            ? $message->callback_query_id
            : (string) $message->update_id;

        $outbox->enqueue(
            "answer:cb:{$message->id}",
            (int) ($message->chat_id ?? 0),
            'answer_callback',
            [
                'callback_query_id' => $callbackQueryId,
                'text' => $text,
                'show_alert' => false,
            ],
            $message->telegram_id,
        );
    }
}
