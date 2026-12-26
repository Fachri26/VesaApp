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

    public static function k1ActionFromButton(string $option): ?string
    {
        return match (strtolower(trim($option))) {
            self::K1_BUTTON_UBAH => self::K1_UBAH,
            self::K1_BUTTON_TAMBAH => self::K1_TAMBAH,
            self::K1_BUTTON_ABAIKAN => self::K1_ABAIKAN,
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
