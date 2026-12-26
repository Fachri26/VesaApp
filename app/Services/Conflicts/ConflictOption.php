<?php

namespace App\Services\Conflicts;

final class ConflictOption
{
    public const K1_UBAH = 'A';

    public const K1_TAMBAH = 'B';

    public const K1_ABAIKAN = 'C';

    public const K1_BUTTON_UBAH = 'ubah';

    public const K1_BUTTON_TAMBAH = 'tambah';

    public const K1_BUTTON_ABAIKAN = 'abaikan';

    public const K6_SIMPAN = 'A';

    public const K6_ABAIKAN = 'B';

    public const K6_TOLAK = 'C';

    public const K6_BUTTON_SIMPAN = 'simpan';

    public const K6_BUTTON_ABAIKAN = 'abaikan';

    public static function k1ActionFromButton(string $option): ?string
    {
        return match (strtolower(trim($option))) {
            self::K1_BUTTON_UBAH => self::K1_UBAH,
            self::K1_BUTTON_TAMBAH => self::K1_TAMBAH,
            self::K1_BUTTON_ABAIKAN => self::K1_ABAIKAN,
            default => null,
        };
    }

    public static function k6ActionFromButton(string $option): ?string
    {
        return match (strtolower(trim($option))) {
            self::K6_BUTTON_SIMPAN => self::K6_SIMPAN,
            self::K6_BUTTON_ABAIKAN => self::K6_ABAIKAN,
            'tolak' => self::K6_TOLAK,
            default => null,
        };
    }

    /**
     * @return array{ubah: string, tambah: string, abaikan: string}
     */
    public static function k1ButtonLabels(string $jenis): array
    {
        if ($jenis === 'pengeluaran') {
            return [
                self::K1_BUTTON_UBAH => 'Ubah pengeluaran lama',
                self::K1_BUTTON_TAMBAH => 'Tambah baru',
                self::K1_BUTTON_ABAIKAN => 'Abaikan',
            ];
        }

        return [
            self::K1_BUTTON_UBAH => 'Ubah jadwal lama',
            self::K1_BUTTON_TAMBAH => 'Tambah jadwal baru',
            self::K1_BUTTON_ABAIKAN => 'Abaikan',
        ];
    }
}
