<?php

namespace App\Services\Telegram;

use App\Jobs\ProcessCallbackQuery;
use App\Jobs\ProcessIncomingMessage;
use App\Models\IncomingMessage;
use App\Models\TelegramUser;
use App\Services\Conflicts\Detection\ContentHash;
use App\Support\Wib;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

final class UpdateIntake
{
    /**
     * Field media/isi non-teks yang dikenali pada objek Message Telegram.
     *
     * @var list<string>
     */
    private const MESSAGE_KINDS = [
        'photo',
        'sticker',
        'voice',
        'document',
        'audio',
        'video',
        'video_note',
        'animation',
        'contact',
        'location',
        'venue',
        'poll',
        'dice',
        'game',
        'invoice',
        'successful_payment',
        'new_chat_members',
        'left_chat_member',
        'pinned_message',
        'paid_media',
        'story',
    ];

    /**
     * @param  array<string, mixed>  $update
     */
    public function handle(array $update): ?IncomingMessage
    {
        $updateId = $update['update_id'] ?? null;

        if (! is_int($updateId)) {
            throw new InvalidArgumentException('update_id wajib berupa bilangan bulat.');
        }

        $parsed = $this->extract($update);

        if ($parsed === null) {
            return null;
        }

        if (! $this->isRegistered($parsed['telegram_id'])) {
            $this->logUnregisteredSender($parsed['telegram_id']);

            return null;
        }

        return DB::transaction(function () use ($updateId, $parsed): ?IncomingMessage {
            // Kolom timestamp di PostgreSQL berpresisi 0 detik; truncate agar
            // available_at tidak dibulatkan ke detik berikutnya (masa depan).
            $now = CarbonImmutable::now('UTC')->startOfSecond();
            $rawText = $parsed['raw_text'];

            $inserted = DB::table('pesan_masuk')->insertOrIgnore([
                'update_id' => $updateId,
                'update_type' => $parsed['update_type'],
                'update_kind' => $parsed['update_kind'],
                'telegram_id' => $parsed['telegram_id'],
                'chat_id' => $parsed['chat_id'],
                'message_id' => $parsed['message_id'],
                'reply_to_message_id' => $parsed['reply_to_message_id'],
                'callback_data' => $parsed['callback_data'],
                'callback_query_id' => $parsed['callback_query_id'],
                'raw_text' => $rawText,
                'content_hash' => $rawText !== null ? ContentHash::hash($rawText) : null,
                'status' => 'menunggu',
                'attempts' => 0,
                'available_at' => $now,
                'received_at' => $now,
            ]);

            if ($inserted !== 1) {
                return null;
            }

            $id = (int) DB::table('pesan_masuk')->where('update_id', $updateId)->value('id');

            if ($parsed['update_type'] === 'callback_query') {
                ProcessCallbackQuery::dispatch($id)->afterCommit();
            } else {
                ProcessIncomingMessage::dispatch($id)->afterCommit();
            }

            return IncomingMessage::query()->find($id);
        });
    }

    private function isRegistered(int $telegramId): bool
    {
        return TelegramUser::query()
            ->where('telegram_id', $telegramId)
            ->whereNull('revoked_at')
            ->exists();
    }

    private function logUnregisteredSender(int $telegramId): void
    {
        DB::transaction(function () use ($telegramId): void {
            DB::selectOne(
                'SELECT pg_advisory_xact_lock(hashtextextended(?, 0))',
                ['unregistered_sender:'.$telegramId],
            );

            $now = CarbonImmutable::now('UTC');
            $dayStart = Wib::fromUtc($now)->startOfDay()->utc();
            $dayEnd = $dayStart->addDay();

            $exists = DB::table('unregistered_sender_logs')
                ->where('telegram_id', $telegramId)
                ->where('received_at', '>=', $dayStart)
                ->where('received_at', '<', $dayEnd)
                ->exists();

            if ($exists) {
                return;
            }

            $days = (int) config('vesa.retention.unregistered_sender_days', 30);

            DB::table('unregistered_sender_logs')->insert([
                'telegram_id' => $telegramId,
                'received_at' => $now,
                'expires_at' => $now->addDays($days),
            ]);
        });
    }

    /**
     * @param  array<string, mixed>  $update
     * @return array{
     *     update_type: string,
     *     update_kind: string,
     *     telegram_id: int,
     *     chat_id: ?int,
     *     message_id: ?int,
     *     reply_to_message_id: ?int,
     *     callback_data: ?string,
     *     callback_query_id: ?string,
     *     raw_text: ?string
     * }|null
     */
    private function extract(array $update): ?array
    {
        $message = is_array($update['message'] ?? null) ? $update['message'] : null;

        if ($message !== null) {
            $from = is_array($message['from'] ?? null) ? $message['from'] : [];
            $telegramId = $this->intId($from['id'] ?? null);

            if ($telegramId === null) {
                return null;
            }

            $text = is_string($message['text'] ?? null) ? $message['text'] : null;
            $chat = is_array($message['chat'] ?? null) ? $message['chat'] : [];
            $reply = is_array($message['reply_to_message'] ?? null) ? $message['reply_to_message'] : [];

            return [
                'update_type' => 'message',
                'update_kind' => $text !== null ? 'text' : $this->detectMessageKind($message),
                'telegram_id' => $telegramId,
                'chat_id' => $this->intId($chat['id'] ?? null),
                'message_id' => $this->intId($message['message_id'] ?? null),
                'reply_to_message_id' => $this->intId($reply['message_id'] ?? null),
                'callback_data' => null,
                'callback_query_id' => null,
                'raw_text' => $text,
            ];
        }

        $callback = is_array($update['callback_query'] ?? null) ? $update['callback_query'] : null;

        if ($callback !== null) {
            $from = is_array($callback['from'] ?? null) ? $callback['from'] : [];
            $telegramId = $this->intId($from['id'] ?? null);

            if ($telegramId === null) {
                return null;
            }

            $callbackMessage = is_array($callback['message'] ?? null) ? $callback['message'] : [];
            $chat = is_array($callbackMessage['chat'] ?? null) ? $callbackMessage['chat'] : [];
            $reply = is_array($callbackMessage['reply_to_message'] ?? null) ? $callbackMessage['reply_to_message'] : [];
            $data = $callback['data'] ?? null;
            $callbackData = is_string($data) && strlen($data) <= 64 ? $data : null;

            return [
                'update_type' => 'callback_query',
                'update_kind' => 'callback_query',
                'telegram_id' => $telegramId,
                'chat_id' => $this->intId($chat['id'] ?? null),
                'message_id' => $this->intId($callbackMessage['message_id'] ?? null),
                'reply_to_message_id' => $this->intId($reply['message_id'] ?? null),
                'callback_data' => $callbackData,
                'callback_query_id' => $this->stringId($callback['id'] ?? null),
                'raw_text' => null,
            ];
        }

        $telegramId = $this->findOtherSenderId($update);

        if ($telegramId === null) {
            return null;
        }

        return [
            'update_type' => 'other',
            'update_kind' => 'other',
            'telegram_id' => $telegramId,
            'chat_id' => null,
            'message_id' => null,
            'reply_to_message_id' => null,
            'callback_data' => null,
            'callback_query_id' => null,
            'raw_text' => null,
        ];
    }

    private function stringId(mixed $value): ?string
    {
        if (is_string($value) && $value !== '' && strlen($value) <= 128) {
            return $value;
        }

        return null;
    }

    /**
     * @param  array<string, mixed>  $message
     */
    private function detectMessageKind(array $message): string
    {
        foreach (self::MESSAGE_KINDS as $kind) {
            if (array_key_exists($kind, $message)) {
                return $kind;
            }
        }

        return 'other';
    }

    /**
     * @param  array<string, mixed>  $update
     */
    private function findOtherSenderId(array $update): ?int
    {
        foreach ($update as $key => $value) {
            if ($key === 'update_id' || ! is_array($value)) {
                continue;
            }

            $from = is_array($value['from'] ?? null) ? $value['from'] : [];
            $id = $this->intId($from['id'] ?? null);

            if ($id !== null) {
                return $id;
            }

            $user = is_array($value['user'] ?? null) ? $value['user'] : [];
            $id = $this->intId($user['id'] ?? null);

            if ($id !== null) {
                return $id;
            }
        }

        return null;
    }

    private function intId(mixed $value): ?int
    {
        if (is_int($value) && $value > 0) {
            return $value;
        }

        return null;
    }
}
