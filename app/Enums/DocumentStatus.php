<?php

namespace App\Enums;

enum DocumentStatus: string
{
    case Draft = 'Draft';
    case Terkirim = 'Terkirim';
    case Disetujui = 'Disetujui';
    case Ditolak = 'Ditolak';
    case Kedaluwarsa = 'Kedaluwarsa';
    case MenungguCair = 'Menunggu Cair';
    case DibayarSebagian = 'Dibayar sebagian';
    case Lunas = 'Lunas';
    case Dibatalkan = 'Dibatalkan';
    case Terbit = 'Terbit';

    /**
     * @return list<string>
     */
    public static function forType(DocumentType $type): array
    {
        return match ($type) {
            DocumentType::Quote => [
                self::Draft->value,
                self::Terkirim->value,
                self::Disetujui->value,
                self::Ditolak->value,
                self::Kedaluwarsa->value,
            ],
            DocumentType::Invoice => [
                self::Draft->value,
                self::Terkirim->value,
                self::MenungguCair->value,
                self::DibayarSebagian->value,
                self::Lunas->value,
                self::Dibatalkan->value,
            ],
            DocumentType::Receipt => [
                self::Draft->value,
                self::Terbit->value,
                self::Dibatalkan->value,
            ],
        };
    }
}
