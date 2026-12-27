<?php

namespace Tests\Acceptance\Support;

use App\Services\Messaging\ChannelInterface;
use App\Services\Messaging\OutgoingMessage;

class RecordingTelegramChannel implements ChannelInterface
{
    /** @var list<\Throwable> */
    public array $failWith = [];

    /** @var list<array{kind: string, message: OutgoingMessage}> */
    public array $calls = [];

    public function sendText(OutgoingMessage $message): void
    {
        $this->record('teks', $message);
    }

    public function sendButtons(OutgoingMessage $message): void
    {
        $this->record('tombol', $message);
    }

    public function editText(OutgoingMessage $message): void
    {
        $this->record('edit', $message);
    }

    public function answerCallback(OutgoingMessage $message): void
    {
        $this->record('answer_callback', $message);
    }

    public function deleteMessage(OutgoingMessage $message): void
    {
        $this->record('delete', $message);
    }

    private function record(string $kind, OutgoingMessage $message): void
    {
        $this->calls[] = ['kind' => $kind, 'message' => $message];

        if ($this->failWith !== []) {
            throw array_shift($this->failWith);
        }
    }
}
