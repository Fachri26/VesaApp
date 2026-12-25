<?php

namespace App\Http\Controllers\Telegram;

use App\Models\TelegramUser;
use App\Services\Messaging\ChannelInterface;
use App\Services\Messaging\OutgoingMessage;

class StartController
{
    public const WELCOME_TEXT = "Halo! Bot VesaApp siap dipakai.\n\n"
        ."Perintah dasar:\n"
        ."/start - mulai bot\n"
        ."/jadwal - jadwal hari ini\n"
        ."/besok - jadwal besok\n"
        ."/bantuan - bantuan\n"
        .'batal, ubah, selesai - kelola konfirmasi';

    /**
     * @param  array<string, mixed>  $message  Objek Message Telegram.
     */
    public function handle(array $message, ChannelInterface $channel): bool
    {
        $text = $message['text'] ?? null;

        if (! is_string($text) || ! preg_match('/^\/start(?:@[A-Za-z0-9_]+)?(?:\s|$)/', trim($text))) {
            return false;
        }

        $from = is_array($message['from'] ?? null) ? $message['from'] : [];
        $telegramId = filter_var($from['id'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);

        if ($telegramId === false) {
            return false;
        }

        $chat = is_array($message['chat'] ?? null) ? $message['chat'] : [];
        $chatId = filter_var($chat['id'] ?? $telegramId, FILTER_VALIDATE_INT);

        if ($chatId === false) {
            return false;
        }

        $user = TelegramUser::query()
            ->where('telegram_id', $telegramId)
            ->whereNull('revoked_at')
            ->first();

        if ($user === null) {
            return false;
        }

        $dirty = false;
        $chatName = $this->chatName($from);

        if (($user->chat_name === null || trim((string) $user->chat_name) === '') && $chatName !== null) {
            $user->chat_name = $chatName;
            $dirty = true;
        }

        if ($user->started_at === null) {
            $user->started_at = now('UTC');
            $dirty = true;
        }

        if ($dirty) {
            $user->save();
        }

        $channel->sendText(OutgoingMessage::text($chatId, self::WELCOME_TEXT));

        return true;
    }

    /**
     * @param  array<string, mixed>  $from
     */
    private function chatName(array $from): ?string
    {
        $first = trim((string) ($from['first_name'] ?? ''));
        $last = trim((string) ($from['last_name'] ?? ''));
        $name = trim($first.' '.$last);

        if ($name === '') {
            $name = trim((string) ($from['username'] ?? ''));
        }

        return $name === '' ? null : $name;
    }
}
