<?php

namespace App\Services\Messaging;

interface ChannelInterface
{
    public function sendText(OutgoingMessage $message): void;

    public function sendButtons(OutgoingMessage $message): void;

    public function editText(OutgoingMessage $message): void;

    public function answerCallback(OutgoingMessage $message): void;

    public function deleteMessage(OutgoingMessage $message): void;
}
