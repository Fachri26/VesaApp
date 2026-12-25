<?php

namespace App\Services\Documents;

use InvalidArgumentException;
use OverflowException;

/**
 * Helper aritmetika integer rupiah. Tidak ada float di jalur uang.
 */
final class Money
{
    /**
     * Batas aman nominal agar hasil kali/penjumlahan tidak meluap dan tetap
     * dapat ditulis sebagai terbilang.
     */
    public const MAX_SAFE = 999_999_999_999_999;

    public static function add(int $a, int $b): int
    {
        self::assertAmount($a);
        self::assertAmount($b);

        if ($b > 0 && $a > self::MAX_SAFE - $b) {
            throw new OverflowException('Hasil penjumlahan nominal melebihi batas aman.');
        }

        if ($b < 0 && $a < -self::MAX_SAFE - $b) {
            throw new OverflowException('Hasil pengurangan nominal melebihi batas aman.');
        }

        return $a + $b;
    }

    public static function sub(int $a, int $b): int
    {
        self::assertAmount($a);
        self::assertAmount($b);

        return self::add($a, -$b);
    }

    /**
     * Mengubah teks desimal menjadi integer berskala 10^$scale.
     * Contoh: "1.5" dengan skala 3 menjadi 1500.
     */
    public static function parseScaled(string $decimal, int $scale = 3): int
    {
        if ($scale < 0) {
            throw new InvalidArgumentException('Skala desimal tidak boleh negatif.');
        }

        $trimmed = trim($decimal);

        if ($trimmed === '') {
            throw new InvalidArgumentException('Nilai desimal tidak boleh kosong.');
        }

        if (! preg_match('/^(-?)(\d+)(?:\.(\d+))?$/', $trimmed, $matches)) {
            throw new InvalidArgumentException("Nilai desimal tidak valid: {$decimal}.");
        }

        $sign = $matches[1] === '-' ? -1 : 1;
        $whole = ltrim($matches[2], '0');
        $whole = $whole === '' ? '0' : $whole;
        $fraction = $matches[3] ?? '';

        if (strlen($fraction) > $scale) {
            $extra = substr($fraction, $scale);

            if (trim($extra, '0') !== '') {
                throw new InvalidArgumentException("Nilai desimal maksimal {$scale} angka di belakang koma: {$decimal}.");
            }

            $fraction = substr($fraction, 0, $scale);
        }

        $fraction = str_pad($fraction, $scale, '0');
        $digits = ltrim($whole.$fraction, '0');
        $digits = $digits === '' ? '0' : $digits;

        if (strlen($digits) > 18 || (strlen($digits) === 19 && strcmp($digits, (string) PHP_INT_MAX) > 0)) {
            throw new OverflowException("Nilai desimal terlalu besar: {$decimal}.");
        }

        return $sign * (int) $digits;
    }

    /**
     * Mengalikan nilai berskala dengan integer lalu mengembalikan rasional
     * [pembilang, penyebut] dalam satuan asli.
     *
     * @return array{0: int, 1: int}
     */
    public static function multiplyScaledToRational(int $scaled, int $factor, int $scale): array
    {
        if ($scale < 0) {
            throw new InvalidArgumentException('Skala desimal tidak boleh negatif.');
        }

        if ($factor !== 0 && abs($scaled) > intdiv(PHP_INT_MAX, abs($factor))) {
            throw new OverflowException('Hasil kali nominal melebihi batas aman.');
        }

        $denominator = 10 ** $scale;

        return [$scaled * $factor, $denominator];
    }

    /**
     * Pembulatan half-up: 0,5 dibulatkan menjauhi nol.
     */
    public static function roundHalfUp(int $numerator, int $denominator): int
    {
        if ($denominator === 0) {
            throw new InvalidArgumentException('Penyebut tidak boleh nol.');
        }

        if ($numerator === PHP_INT_MIN || $denominator === PHP_INT_MIN) {
            throw new OverflowException('Nilai pembulatan di luar batas aman.');
        }

        $negative = ($numerator < 0) xor ($denominator < 0);
        $absNumerator = abs($numerator);
        $absDenominator = abs($denominator);
        $quotient = intdiv($absNumerator, $absDenominator);
        $remainder = $absNumerator % $absDenominator;

        if ($remainder !== 0 && $remainder >= $absDenominator - $remainder) {
            $quotient++;
        }

        return $negative ? -$quotient : $quotient;
    }

    public static function roundHalfUpScaled(int $scaled, int $scale): int
    {
        return self::roundHalfUp($scaled, 10 ** $scale);
    }

    public static function assertAmount(int $amount): void
    {
        if ($amount > self::MAX_SAFE || $amount < -self::MAX_SAFE) {
            throw new OverflowException('Nominal melebihi batas aman.');
        }
    }
}
