<?php

namespace App\Enums;

enum UnitStatus: string
{
    case Diterima = 'diterima';
    case Diagnosa = 'diagnosa';
    case MenungguPersetujuan = 'menunggu_persetujuan';
    case Dikerjakan = 'dikerjakan';
    case Selesai = 'selesai';
    case Diambil = 'diambil';

    public function label(): string
    {
        return match ($this) {
            self::Diterima => 'Diterima',
            self::Diagnosa => 'Diagnosa',
            self::MenungguPersetujuan => 'Menunggu persetujuan',
            self::Dikerjakan => 'Dikerjakan',
            self::Selesai => 'Selesai',
            self::Diambil => 'Diambil',
        };
    }

    public function order(): int
    {
        return match ($this) {
            self::Diterima => 0,
            self::Diagnosa => 1,
            self::MenungguPersetujuan => 2,
            self::Dikerjakan => 3,
            self::Selesai => 4,
            self::Diambil => 5,
        };
    }

    public function canTransitionTo(self $target): bool
    {
        if ($this === self::Diambil) {
            return false;
        }

        if ($target->order() <= $this->order()) {
            return false;
        }

        if ($target === self::Diambil && $this !== self::Selesai) {
            return false;
        }

        return true;
    }

    /**
     * @return list<string>
     */
    public static function values(): array
    {
        return array_map(static fn (self $case): string => $case->value, self::cases());
    }
}
