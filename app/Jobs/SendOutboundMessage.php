<?php

namespace App\Jobs;

use App\Enums\OutboundStatus;
use App\Models\OutboundMessage;
use App\Services\Messaging\ChannelInterface;
use App\Services\Messaging\Exceptions\BotBlockedException;
use App\Services\Messaging\Exceptions\RateLimitedException;
use App\Services\Messaging\InlineButton;
use App\Services\Messaging\Outbox;
use App\Services\Messaging\OutgoingMessage;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use Throwable;

class SendOutboundMessage implements ShouldQueue
{
    use Dispatchable;
    use InteractsWithQueue;
    use Queueable;
    use SerializesModels;

    public int $tries = 1;

    public function __construct(
        public readonly int $outboundId,
    ) {}

    public function handle(Outbox $outbox, ChannelInterface $channel): void
    {
        $row = $outbox->claim($this->outboundId);

        if ($row === null) {
            return;
        }

        try {
            $message = $this->toOutgoingMessage($row);

            match ($row->kind) {
                'teks' => $channel->sendText($message),
                'tombol' => $channel->sendButtons($message),
                'edit' => $channel->editText($message),
                'answer_callback' => $channel->answerCallback($message),
                default => throw new InvalidArgumentException('Jenis outbound tidak dikenal.'),
            };

            $telegramMessageId = null;

            if (method_exists($channel, 'lastMessageId')) {
                $value = $channel->lastMessageId();
                $telegramMessageId = is_int($value) && $value > 0 ? $value : null;
            }

            $outbox->markSent($row, $telegramMessageId);
        } catch (BotBlockedException) {
            $outbox->markFailed($row, 'bot_blocked', true);
        } catch (RateLimitedException $exception) {
            $outbox->markFailed($row, 'rate_limited', false, max(1, $exception->retryAfter));
        } catch (InvalidArgumentException) {
            $outbox->markFailed($row, 'invalid_payload', true);
        } catch (Throwable) {
            $outbox->markFailed($row, 'send_failed', false);
        }

        $this->syncReminderLog($row);
    }

    private function syncReminderLog(OutboundMessage $row): void
    {
        $fresh = OutboundMessage::query()->find($row->id);

        if ($fresh === null) {
            return;
        }

        $key = (string) $fresh->idempotency_key;

        if (preg_match('/^reminder:pagi:(\d{4}-\d{2}-\d{2})$/', $key, $match) === 1) {
            if ($fresh->status === OutboundStatus::Terkirim) {
                DB::table('pengingat_log')
                    ->where('schedule_id', null)
                    ->where('kind', 'pagi')
                    ->where('date', $match[1])
                    ->update([
                        'sent_at' => now('UTC'),
                        'failed_at' => null,
                    ]);
            } elseif ($fresh->status === OutboundStatus::Gagal) {
                DB::table('pengingat_log')
                    ->where('schedule_id', null)
                    ->where('kind', 'pagi')
                    ->where('date', $match[1])
                    ->update([
                        'sent_at' => null,
                        'failed_at' => now('UTC'),
                    ]);
            }

            return;
        }

        if (preg_match('/^reminder:susulan_30:(\d+):(\d{4}-\d{2}-\d{2}):(\d+)$/', $key, $match) !== 1) {
            return;
        }

        $scheduleId = (int) $match[1];
        $date = $match[2];

        if ($fresh->status === OutboundStatus::Terkirim) {
            DB::table('pengingat_log')
                ->where('schedule_id', $scheduleId)
                ->where('kind', 'susulan_30')
                ->where('date', $date)
                ->update([
                    'sent_at' => now('UTC'),
                    'failed_at' => null,
                ]);
        } elseif ($fresh->status === OutboundStatus::Gagal) {
            $prefix = "reminder:susulan_30:{$scheduleId}:{$date}:";
            $otherSent = DB::table('outbound_messages')
                ->where('idempotency_key', 'like', $prefix.'%')
                ->where('status', 'terkirim')
                ->exists();

            if ($otherSent) {
                return;
            }

            DB::table('pengingat_log')
                ->where('schedule_id', $scheduleId)
                ->where('kind', 'susulan_30')
                ->where('date', $date)
                ->update([
                    'sent_at' => null,
                    'failed_at' => now('UTC'),
                ]);
        }
    }

    private function toOutgoingMessage(OutboundMessage $row): OutgoingMessage
    {
        $payload = is_array($row->payload) ? $row->payload : [];
        $chatId = (int) $row->chat_id;

        return match ($row->kind) {
            'teks' => OutgoingMessage::text($chatId, (string) ($payload['text'] ?? '')),
            'tombol' => OutgoingMessage::buttons(
                $chatId,
                (string) ($payload['text'] ?? ''),
                $this->buttons($payload['buttons'] ?? []),
            ),
            'edit' => OutgoingMessage::edit(
                $chatId,
                (int) ($payload['message_id'] ?? 0),
                (string) ($payload['text'] ?? ''),
                $this->buttons($payload['buttons'] ?? []),
            ),
            'answer_callback' => OutgoingMessage::callback(
                (string) ($payload['callback_query_id'] ?? ''),
                isset($payload['text']) ? (string) $payload['text'] : null,
                (bool) ($payload['show_alert'] ?? false),
            ),
            default => throw new InvalidArgumentException('Jenis outbound tidak dikenal.'),
        };
    }

    /**
     * @return list<list<InlineButton>>
     */
    private function buttons(mixed $rows): array
    {
        if (! is_array($rows)) {
            throw new InvalidArgumentException('buttons tidak valid.');
        }

        $result = [];

        foreach ($rows as $row) {
            if (! is_array($row)) {
                throw new InvalidArgumentException('Baris tombol tidak valid.');
            }

            $buttons = [];

            foreach ($row as $button) {
                if (! is_array($button)) {
                    throw new InvalidArgumentException('Tombol tidak valid.');
                }

                $buttons[] = new InlineButton(
                    (string) ($button['text'] ?? ''),
                    (string) ($button['callback_data'] ?? ''),
                );
            }

            $result[] = $buttons;
        }

        return $result;
    }
}
