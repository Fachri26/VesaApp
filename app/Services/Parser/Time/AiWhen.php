<?php

namespace App\Services\Parser\Time;

final readonly class AiWhen
{
    public function __construct(
        public ?string $tanggalTeks = null,
        public ?int $tanggalBubbleIndex = null,
        public ?string $waktuTeks = null,
        public ?string $penandaSalat = null,
        public ?string $keterangan = null,
        public ?int $waktuBubbleIndex = null,
    ) {}

    /**
     * @param  array<string, mixed>  $entry
     */
    public static function fromEntry(array $entry): self
    {
        $tanggal = is_array($entry['tanggal'] ?? null) ? $entry['tanggal'] : [];
        $waktu = is_array($entry['waktu'] ?? null) ? $entry['waktu'] : [];

        return new self(
            self::stringOrNull($tanggal['teks'] ?? null),
            self::intOrNull($tanggal['bubble_index'] ?? null),
            self::stringOrNull($waktu['teks'] ?? null),
            self::stringOrNull($waktu['penanda_salat'] ?? null),
            self::stringOrNull($waktu['keterangan'] ?? null),
            self::intOrNull($waktu['bubble_index'] ?? null),
        );
    }

    private static function stringOrNull(mixed $value): ?string
    {
        return is_string($value) ? $value : null;
    }

    private static function intOrNull(mixed $value): ?int
    {
        return is_int($value) ? $value : null;
    }
}
