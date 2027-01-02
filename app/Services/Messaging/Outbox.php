<?php

namespace App\Services\Messaging;

use App\Jobs\SendOutboundMessage;
use App\Models\OutboundMessage;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

final class Outbox
{
    private const KINDS = ['teks', 'tombol', 'edit', 'answer_callback'];

    /**
     * @param  array<string, mixed>  $payload
     */
    public function enqueue(
        string $idempotencyKey,
        int $chatId,
        string $kind,
        array $payload,
        ?int $telegramId = null,
    ): ?OutboundMessage {
        if (trim($idempotencyKey) === '') {
            throw new InvalidArgumentException('idempotency_key tidak boleh kosong.');
        }

        if (! in_array($kind, self::KINDS, true)) {
            throw new InvalidArgumentException("Jenis outbound tidak dikenal: {$kind}.");
        }

        $payload = $this->sanitizePayload($kind, $payload);
        $now = CarbonImmutable::now('UTC')->startOfSecond();

        $inserted = DB::table('outbound_messages')->insertOrIgnore([
            'idempotency_key' => $idempotencyKey,
            'telegram_id' => $telegramId,
            'chat_id' => $chatId,
            'kind' => $kind,
            'payload' => json_encode($payload, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE),
            'status' => 'menunggu',
            'attempts' => 0,
            'available_at' => $now,
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        if ($inserted !== 1) {
            return null;
        }

        $id = (int) DB::table('outbound_messages')
            ->where('idempotency_key', $idempotencyKey)
            ->value('id');

        SendOutboundMessage::dispatch($id)->afterCommit();

        return OutboundMessage::query()->find($id);
    }

    public function claim(int $id): ?OutboundMessage
    {
        $leaseMinutes = max(1, (int) config('vesa.timeouts.outbound_lease_minutes', 2));
        $now = CarbonImmutable::now('UTC')->startOfSecond();

        $claimed = DB::selectOne(
            <<<'SQL'
            UPDATE outbound_messages
            SET attempts = attempts + 1,
                available_at = ?,
                updated_at = ?
            WHERE id = ?
              AND status = 'menunggu'
              AND available_at <= ?
            RETURNING id
            SQL,
            [$now->addMinutes($leaseMinutes), $now, $id, $now],
        );

        if ($claimed === null) {
            return null;
        }

        return OutboundMessage::query()->find($id);
    }

    public function markSent(OutboundMessage $message, ?int $telegramMessageId = null): void
    {
        $now = CarbonImmutable::now('UTC')->startOfSecond();
        $changes = [
            'status' => 'terkirim',
            'sent_at' => $now,
            'last_error' => null,
            'updated_at' => $now,
        ];

        if ($telegramMessageId !== null && $telegramMessageId > 0) {
            $changes['telegram_message_id'] = $telegramMessageId;
        }

        DB::table('outbound_messages')
            ->where('id', $message->id)
            ->update($changes);
    }

    public function markFailed(
        OutboundMessage $message,
        string $reasonCode,
        bool $permanent = false,
        int $retryAfterSeconds = 0,
    ): void {
        $maxAttempts = max(1, (int) config('vesa.queue.outbox_max_attempts', 3));
        $now = CarbonImmutable::now('UTC')->startOfSecond();

        if ($permanent || (int) $message->attempts >= $maxAttempts) {
            DB::table('outbound_messages')
                ->where('id', $message->id)
                ->update([
                    'status' => 'gagal',
                    'last_error' => $reasonCode,
                    'updated_at' => $now,
                ]);

            return;
        }

        $delays = config('vesa.queue.outbox_retry_delays_seconds', [30, 120]);
        $delays = is_array($delays) && $delays !== [] ? array_values($delays) : [30, 120];
        $index = max(0, (int) $message->attempts - 1);
        $delay = $retryAfterSeconds > 0
            ? $retryAfterSeconds
            : max(0, (int) ($delays[min($index, count($delays) - 1)] ?? 30));

        DB::table('outbound_messages')
            ->where('id', $message->id)
            ->update([
                'status' => 'menunggu',
                'available_at' => $now->addSeconds($delay),
                'last_error' => $reasonCode,
                'updated_at' => $now,
            ]);
    }

    /**
     * @param  array<string, mixed>  $payload
     * @return array<string, mixed>
     */
    private function sanitizePayload(string $kind, array $payload): array
    {
        $allowed = match ($kind) {
            'teks' => ['text'],
            'tombol' => ['text', 'buttons'],
            'edit' => ['text', 'buttons', 'message_id'],
            'answer_callback' => ['text', 'callback_query_id', 'show_alert'],
        };

        $clean = [];

        foreach ($allowed as $key) {
            if (array_key_exists($key, $payload)) {
                $clean[$key] = $payload[$key];
            }
        }

        if ($kind === 'tombol' || $kind === 'edit') {
            $buttons = $clean['buttons'] ?? [];

            if (! is_array($buttons)) {
                throw new InvalidArgumentException('buttons harus berupa array baris tombol.');
            }

            $clean['buttons'] = array_map(function (mixed $row): array {
                if (! is_array($row)) {
                    throw new InvalidArgumentException('Baris tombol tidak valid.');
                }

                return array_map(function (mixed $button): array {
                    if (! is_array($button)) {
                        throw new InvalidArgumentException('Tombol tidak valid.');
                    }

                    return [
                        'text' => (string) ($button['text'] ?? ''),
                        'callback_data' => (string) ($button['callback_data'] ?? ''),
                    ];
                }, $row);
            }, $buttons);
        }

        return $clean;
    }
}
