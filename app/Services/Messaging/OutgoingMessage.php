<?php

namespace App\Services\Messaging;

use InvalidArgumentException;

final readonly class OutgoingMessage
{
    /**
     * @param  list<list<InlineButton>>  $buttons
     */
    private function __construct(
        public ?int $chatId,
        public ?string $text,
        public array $buttons,
        public ?int $messageId,
        public ?string $callbackQueryId,
        public bool $showAlert,
    ) {}

    public static function text(int $chatId, string $text): self
    {
        return new self($chatId, $text, [], null, null, false);
    }

    /**
     * @param  list<list<InlineButton>>  $buttons
     */
    public static function buttons(int $chatId, string $text, array $buttons): self
    {
        return new self($chatId, $text, self::normalizeButtons($buttons, true), null, null, false);
    }

    /**
     * @param  list<list<InlineButton>>  $buttons
     */
    public static function edit(int $chatId, int $messageId, string $text, array $buttons = []): self
    {
        return new self($chatId, $text, self::normalizeButtons($buttons, false), $messageId, null, false);
    }

    public static function callback(string $callbackQueryId, ?string $text = null, bool $showAlert = false): self
    {
        if (trim($callbackQueryId) === '') {
            throw new InvalidArgumentException('callback_query_id tidak boleh kosong.');
        }

        return new self(null, $text, [], null, $callbackQueryId, $showAlert);
    }

    public static function delete(int $chatId, int $messageId): self
    {
        return new self($chatId, null, [], $messageId, null, false);
    }

    /**
     * @param  list<list<InlineButton>>  $buttons
     * @return list<list<InlineButton>>
     */
    private static function normalizeButtons(array $buttons, bool $required): array
    {
        if ($buttons === []) {
            if ($required) {
                throw new InvalidArgumentException('Pesan tombol wajib memiliki minimal satu tombol.');
            }

            return [];
        }

        $rows = [];

        foreach ($buttons as $row) {
            if (! is_array($row) || $row === []) {
                throw new InvalidArgumentException('Setiap baris tombol wajib berisi minimal satu tombol.');
            }

            $normalizedRow = [];

            foreach ($row as $button) {
                if (! $button instanceof InlineButton) {
                    throw new InvalidArgumentException('Tombol harus berupa InlineButton.');
                }

                $normalizedRow[] = $button;
            }

            $rows[] = $normalizedRow;
        }

        return $rows;
    }
}
