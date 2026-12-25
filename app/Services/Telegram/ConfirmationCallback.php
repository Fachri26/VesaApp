<?php

namespace App\Services\Telegram;

use InvalidArgumentException;

final readonly class ConfirmationCallback
{
    public function __construct(
        public int $confirmationId,
        public string $action,
        public ?string $option = null,
    ) {}

    /**
     * Mengurai callback c:<confirmation_id>:<aksi>[:<opsi>].
     * Mengembalikan null untuk namespace lain (j:/p:) yang bukan milik T-021.
     */
    public static function parse(?string $data): ?self
    {
        if ($data === null) {
            return null;
        }

        if (str_starts_with($data, 'j:') || str_starts_with($data, 'p:')) {
            return null;
        }

        if (! str_starts_with($data, 'c:')) {
            return null;
        }

        $parts = explode(':', $data);

        if (count($parts) < 3 || count($parts) > 4) {
            throw new InvalidArgumentException('Format callback konfirmasi tidak valid.');
        }

        $id = $parts[1];

        if ($id === '' || ! ctype_digit($id) || (int) $id <= 0) {
            throw new InvalidArgumentException('ID konfirmasi tidak valid.');
        }

        $action = $parts[2];

        if ($action === '' || preg_match('/^[A-Za-z0-9_-]+$/', $action) !== 1) {
            throw new InvalidArgumentException('Aksi callback konfirmasi tidak valid.');
        }

        $option = $parts[3] ?? null;

        if ($option !== null && ($option === '' || preg_match('/^[A-Za-z0-9_-]+$/', $option) !== 1)) {
            throw new InvalidArgumentException('Opsi callback konfirmasi tidak valid.');
        }

        return new self((int) $id, $action, $option);
    }
}
