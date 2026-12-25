<?php

namespace App\Services\Documents;

use InvalidArgumentException;

final class Terbilang
{
    public const MAX = 999_999_999_999_999;

    private const UNITS = [
        '',
        'satu',
        'dua',
        'tiga',
        'empat',
        'lima',
        'enam',
        'tujuh',
        'delapan',
        'sembilan',
        'sepuluh',
        'sebelas',
    ];

    private const SCALES = [
        [1_000_000_000_000, 'triliun'],
        [1_000_000_000, 'miliar'],
        [1_000_000, 'juta'],
        [1_000, 'ribu'],
    ];

    public function toWords(int $amount): string
    {
        if ($amount < 0) {
            throw new InvalidArgumentException('Terbilang tidak mendukung nominal negatif.');
        }

        if ($amount > self::MAX) {
            throw new InvalidArgumentException('Terbilang mendukung nominal sampai 999.999.999.999.999.');
        }

        if ($amount === 0) {
            return 'nol';
        }

        $words = $this->chunk($amount);
        $first = mb_substr($words, 0, 1);
        $rest = mb_substr($words, 1);

        return mb_strtoupper($first).$rest;
    }

    public function toRupiah(int $amount): string
    {
        return $this->toWords($amount).' rupiah';
    }

    private function chunk(int $number): string
    {
        $parts = [];

        foreach (self::SCALES as [$value, $label]) {
            if ($number >= $value) {
                $count = intdiv($number, $value);
                $number %= $value;

                if ($value === 1_000 && $count === 1) {
                    $parts[] = 'seribu';
                } else {
                    $parts[] = $this->chunk($count).' '.$label;
                }
            }
        }

        if ($number >= 100) {
            $hundreds = intdiv($number, 100);
            $number %= 100;
            $parts[] = $hundreds === 1 ? 'seratus' : self::UNITS[$hundreds].' ratus';
        }

        if ($number >= 20) {
            $tens = intdiv($number, 10);
            $number %= 10;
            $parts[] = self::UNITS[$tens].' puluh';
        } elseif ($number >= 12) {
            $parts[] = self::UNITS[$number - 10].' belas';
            $number = 0;
        } elseif ($number === 11) {
            $parts[] = 'sebelas';
            $number = 0;
        } elseif ($number === 10) {
            $parts[] = 'sepuluh';
            $number = 0;
        }

        if ($number > 0) {
            $parts[] = self::UNITS[$number];
        }

        return implode(' ', $parts);
    }
}
