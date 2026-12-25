<?php

namespace App\Services\Bot;

use App\Models\IncomingMessage;
use App\Services\Bot\Handlers\CancelEntryHandler;
use App\Services\Bot\Handlers\CompleteScheduleHandler;
use App\Services\Bot\Handlers\EditEntryHandler;
use App\Services\Bot\Handlers\HelpHandler;
use App\Services\Bot\Handlers\TodayScheduleHandler;
use App\Services\Bot\Handlers\TomorrowScheduleHandler;
use App\Services\Messaging\Outbox;

final class CommandRouter
{
    public function __construct(
        private readonly TodayScheduleHandler $today,
        private readonly TomorrowScheduleHandler $tomorrow,
        private readonly HelpHandler $help,
        private readonly CancelEntryHandler $cancel,
        private readonly EditEntryHandler $edit,
        private readonly CompleteScheduleHandler $complete,
        private readonly Outbox $outbox,
    ) {}

    public function handle(IncomingMessage $message): bool
    {
        if ($message->update_type !== 'message' || $message->update_kind !== 'text') {
            return false;
        }

        $text = trim((string) ($message->raw_text ?? ''));

        if ($text === '') {
            return false;
        }

        $reply = $this->dispatch($message, $text);

        if ($reply === null) {
            return false;
        }

        $buttons = $reply['buttons'] ?? [];
        $kind = $buttons !== [] ? 'tombol' : 'teks';
        $payload = ['text' => $reply['text']];

        if ($buttons !== []) {
            $payload['buttons'] = $buttons;
        }

        $this->outbox->enqueue(
            "cmd:{$message->update_id}:reply",
            (int) ($message->chat_id ?? $message->telegram_id),
            $kind,
            $payload,
            (int) $message->telegram_id,
        );

        return true;
    }

    /**
     * @return array{text: string, buttons?: list<list<array{text: string, callback_data: string}>>}|null
     */
    private function dispatch(IncomingMessage $message, string $text): ?array
    {
        if (preg_match('/^\/(jadwal|besok|bantuan)(?:@\w+)?$/iu', $text, $match) === 1) {
            return match (strtolower($match[1])) {
                'jadwal' => $this->today->handle($message),
                'besok' => $this->tomorrow->handle($message),
                default => $this->help->handle($message),
            };
        }

        if (preg_match('/^(batal|ubah|selesai)(?:\s+(.*))?$/isu', $text, $match) !== 1) {
            return null;
        }

        $command = strtolower($match[1]);
        $rest = trim((string) ($match[2] ?? ''));
        $code = null;
        $remainder = $rest;

        if (preg_match('/\b(J-\d+)\b/i', $rest, $codeMatch, PREG_OFFSET_CAPTURE) === 1) {
            $code = strtoupper($codeMatch[1][0]);
            $offset = (int) $codeMatch[1][1];
            $remainder = trim(substr($rest, 0, $offset).' '.substr($rest, $offset + strlen($codeMatch[1][0])));
        }

        return match ($command) {
            'batal' => $this->cancel->handle($message, $code),
            'ubah' => $this->edit->handle($message, $code, $remainder),
            'selesai' => $this->complete->handle($message, $code),
            default => null,
        };
    }
}
