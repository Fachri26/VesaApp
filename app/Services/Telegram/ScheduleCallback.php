<?php

namespace App\Services\Telegram;

use InvalidArgumentException;

final readonly class ScheduleCallback
{
    public function __construct(
        public int $scheduleId,
        public string $action,
        public int $version,
    ) {}

    /**
     * Mengurai callback pasca-simpan j:<schedule_id>:<aksi>:<version>.
     * Mengembalikan null untuk namespace lain (c:/p:) yang bukan milik T-023.
     */
    public static function parse(?string $data): ?self
    {
        if ($data === null || ! str_starts_with($data, 'j:')) {
            return null;
        }

        $parts = explode(':', $data);

        if (count($parts) !== 4) {
            throw new InvalidArgumentException('Format callback jadwal tidak valid.');
        }

        if ($parts[1] === '' || ! ctype_digit($parts[1])) {
            throw new InvalidArgumentException('ID jadwal tidak valid.');
        }

        if ($parts[2] === '' || preg_match('/^[A-Za-z0-9_-]+$/', $parts[2]) !== 1) {
            throw new InvalidArgumentException('Aksi callback jadwal tidak valid.');
        }

        if ($parts[3] === '' || ! ctype_digit($parts[3])) {
            throw new InvalidArgumentException('Versi callback jadwal tidak valid.');
        }

        return new self((int) $parts[1], strtolower($parts[2]), (int) $parts[3]);
    }
}
