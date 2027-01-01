<?php

namespace App\Services\Messaging;

use InvalidArgumentException;

final readonly class InlineButton
{
    public function __construct(
        public string $text,
        public string $callbackData,
    ) {
        if (trim($text) === '') {
            throw new InvalidArgumentException('Teks tombol tidak boleh kosong.');
        }

        if ($callbackData === '') {
            throw new InvalidArgumentException('callback_data tidak boleh kosong.');
        }

        if (strlen($callbackData) > 64) {
            throw new InvalidArgumentException('callback_data tidak boleh melebihi 64 byte.');
        }

        if (! preg_match('/^(?:[cjp]:|r30:)[A-Za-z0-9_:\-]+$/', $callbackData)) {
            throw new InvalidArgumentException('callback_data harus memakai format c:, j:, p:, atau r30: dengan ID pendek.');
        }
    }
}
