<?php

namespace App\Services\Telegram;

use App\Models\IncomingMessage;
use App\Services\Bot\CommandRouter;
use App\Services\Parser\Ai\AiUnavailableException;
use App\Services\Telegram\Guards\AiUnavailableGuard;
use App\Services\Telegram\Guards\LongMessageGuard;
use App\Services\Telegram\Guards\NonTextGuard;
use App\Services\Telegram\Pipeline\MessagePipeline;
use App\Services\Telegram\Processing\PermanentProcessingException;
use App\Services\Telegram\Processing\TemporaryProcessingException;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Throwable;

final class MessageProcessor
{
    public function __construct(
        private readonly MessagePipeline $pipeline,
        private readonly NonTextGuard $nonText,
        private readonly LongMessageGuard $longMessages,
        private readonly AiUnavailableGuard $aiUnavailable,
        private readonly ConfirmationService $confirmations,
        private readonly UnitBotHandler $unitBot,
        private readonly CommandRouter $commands,
    ) {}

    /**
     * Mengambil lease dan memproses satu baris pesan_masuk.
     *
     * @return bool true bila baris berhasil diambil lease-nya.
     */
    public function process(int $messageId, bool $allowLong = false): bool
    {
        $leaseMinutes = max(1, (int) config('vesa.timeouts.message_lease_minutes', 2));

        $claimed = DB::selectOne(
            <<<'SQL'
            UPDATE pesan_masuk
            SET status = 'diproses',
                lease_until = now() + (?::int * interval '1 minute'),
                attempts = attempts + 1
            WHERE id = ?
              AND status IN ('menunggu', 'diproses')
              AND (status = 'menunggu' OR lease_until < now())
              AND available_at <= now()
            RETURNING id
            SQL,
            [$leaseMinutes, $messageId],
        );

        if ($claimed === null) {
            return false;
        }

        $message = IncomingMessage::query()->findOrFail($messageId);
        $maxAttempts = max(1, (int) config('vesa.queue.max_attempts', 3));

        if ($message->attempts > $maxAttempts) {
            $this->markGagal($messageId, 'max_attempts');

            return true;
        }

        if ($this->nonText->shouldHandle($message)) {
            $this->nonText->handle($message);

            return true;
        }

        if ($message->update_type === 'message'
            && $message->update_kind === 'text'
            && $message->raw_text === null) {
            $this->markGagal($messageId, 'raw_text_hilang');

            return true;
        }

        if ($this->longMessages->shouldHandle($message, $allowLong)) {
            $this->longMessages->handle($message);

            return true;
        }

        if ($message->update_type === 'message' && $message->update_kind === 'text') {
            $handled = $this->confirmations->handleTextReply($message)
                || $this->unitBot->handle($message)
                || $this->commands->handle($message);

            if ($handled) {
                $this->markSelesai($messageId);

                return true;
            }
        }

        try {
            DB::transaction(function () use ($messageId): void {
                $locked = IncomingMessage::query()
                    ->whereKey($messageId)
                    ->where('status', 'diproses')
                    ->lockForUpdate()
                    ->first();

                if ($locked === null) {
                    return;
                }

                $this->pipeline->process($locked);

                DB::table('pesan_masuk')
                    ->where('id', $messageId)
                    ->where('status', 'diproses')
                    ->update([
                        'status' => 'selesai',
                        'processed_at' => CarbonImmutable::now('UTC'),
                        'lease_until' => null,
                        'last_error' => null,
                    ]);
            });
        } catch (PermanentProcessingException $exception) {
            $this->markGagal($messageId, $exception->reasonCode);
        } catch (AiUnavailableException) {
            $this->handleAiUnavailable($message, 'ai_unavailable');
        } catch (TemporaryProcessingException $exception) {
            if ($exception->reasonCode === 'ai_unavailable') {
                $this->handleAiUnavailable($message, $exception->reasonCode);
            } else {
                $this->rescheduleOrFail($message, $exception->reasonCode);
            }
        } catch (Throwable $exception) {
            $this->rescheduleOrFail($message, $this->reasonCodeFor($exception));
        }

        return true;
    }

    private function handleAiUnavailable(IncomingMessage $message, string $reasonCode): void
    {
        $maxAttempts = max(1, (int) config('vesa.queue.max_attempts', 3));

        if ((int) $message->attempts >= $maxAttempts) {
            $this->markGagal($message->id, $reasonCode);
            $this->aiUnavailable->reply($message);

            return;
        }

        $this->rescheduleOrFail($message, $reasonCode);
    }

    private function rescheduleOrFail(IncomingMessage $message, string $reasonCode): void
    {
        $maxAttempts = max(1, (int) config('vesa.queue.max_attempts', 3));

        if ((int) $message->attempts >= $maxAttempts) {
            $this->markGagal($message->id, $reasonCode);

            return;
        }

        $delays = config('vesa.queue.retry_delays_seconds', [30, 120]);
        $delays = is_array($delays) && $delays !== [] ? array_values($delays) : [30, 120];
        $index = max(0, (int) $message->attempts - 1);
        $delay = max(0, (int) ($delays[min($index, count($delays) - 1)] ?? 30));

        DB::table('pesan_masuk')
            ->where('id', $message->id)
            ->where('status', 'diproses')
            ->update([
                'status' => 'menunggu',
                'lease_until' => null,
                'available_at' => CarbonImmutable::now('UTC')->startOfSecond()->addSeconds($delay),
                'last_error' => $reasonCode,
            ]);
    }

    private function markSelesai(int $messageId): void
    {
        DB::table('pesan_masuk')
            ->where('id', $messageId)
            ->update([
                'status' => 'selesai',
                'processed_at' => CarbonImmutable::now('UTC'),
                'lease_until' => null,
                'last_error' => null,
            ]);
    }

    private function markGagal(int $messageId, string $reasonCode): void
    {
        DB::table('pesan_masuk')
            ->where('id', $messageId)
            ->update([
                'status' => 'gagal',
                'lease_until' => null,
                'last_error' => $reasonCode,
            ]);
    }

    private function reasonCodeFor(Throwable $exception): string
    {
        $short = class_basename($exception);

        return $short === '' ? 'processing_error' : strtolower($short);
    }
}
