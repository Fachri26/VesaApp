<?php

namespace App\Services\Units;

use InvalidArgumentException;

class UnitChecklist
{
    public const MAX_ITEMS = 50;

    public const MAX_ITEM_LENGTH = 100;

    /**
     * @return array{bawaan: list<string>, kurang: list<string>, lebih: list<string>}
     */
    public static function default(): array
    {
        return [
            'bawaan' => ['unit'],
            'kurang' => [],
            'lebih' => [],
        ];
    }

    /**
     * @return array{bawaan: list<string>, kurang: list<string>, lebih: list<string>}
     */
    public function validate(mixed $checklist): array
    {
        if (! is_array($checklist)) {
            throw new InvalidArgumentException('Checklist unit harus berupa objek.');
        }

        $keys = array_keys($checklist);
        sort($keys);

        if ($keys !== ['bawaan', 'kurang', 'lebih']) {
            throw new InvalidArgumentException('Checklist unit harus memiliki kunci bawaan, kurang, dan lebih.');
        }

        if ($checklist['bawaan'] !== ['unit']) {
            throw new InvalidArgumentException('Checklist bawaan unit tidak sah.');
        }

        foreach (['kurang', 'lebih'] as $bucket) {
            if (! is_array($checklist[$bucket]) || ! array_is_list($checklist[$bucket])) {
                throw new InvalidArgumentException("Checklist {$bucket} harus berupa daftar.");
            }

            if (count($checklist[$bucket]) > self::MAX_ITEMS) {
                throw new InvalidArgumentException("Checklist {$bucket} maksimal ".self::MAX_ITEMS.' butir.');
            }

            foreach ($checklist[$bucket] as $item) {
                if (! is_string($item) || $item === '' || mb_strlen($item) > self::MAX_ITEM_LENGTH) {
                    throw new InvalidArgumentException("Butir checklist {$bucket} harus berupa teks 1-".self::MAX_ITEM_LENGTH.' karakter.');
                }
            }
        }

        $normalize = static fn (string $item): string => mb_strtolower(trim($item));
        $kurang = array_map($normalize, $checklist['kurang']);
        $lebih = array_map($normalize, $checklist['lebih']);

        if (count($kurang) !== count(array_unique($kurang)) || count($lebih) !== count(array_unique($lebih))) {
            throw new InvalidArgumentException('Barang yang sama tidak boleh tercatat dua kali dalam satu daftar.');
        }

        if (array_intersect($kurang, $lebih) !== []) {
            throw new InvalidArgumentException('Barang yang sama tidak boleh tercatat di barang kurang dan barang lebih sekaligus.');
        }

        return $checklist;
    }

    /**
     * @param  array<string, mixed>|null  $checklist
     * @return array{bawaan: list<string>, kurang: list<string>, lebih: list<string>}
     */
    public function addItem(?array $checklist, string $bucket, string $item): array
    {
        if (! in_array($bucket, ['kurang', 'lebih'], true)) {
            throw new InvalidArgumentException('Jenis checklist tidak dikenal: '.$bucket.'.');
        }

        $current = $this->validate($checklist ?? self::default());
        $item = trim($item);

        if ($item === '' || mb_strlen($item) > self::MAX_ITEM_LENGTH) {
            throw new InvalidArgumentException('Butir checklist harus berupa teks 1-'.self::MAX_ITEM_LENGTH.' karakter.');
        }

        if (count($current[$bucket]) >= self::MAX_ITEMS) {
            throw new InvalidArgumentException("Checklist {$bucket} maksimal ".self::MAX_ITEMS.' butir.');
        }

        $current[$bucket][] = $item;

        return $this->validate($current);
    }
}
