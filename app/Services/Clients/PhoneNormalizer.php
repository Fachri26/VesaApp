<?php

namespace App\Services\Clients;

final class PhoneNormalizer
{
    public function normalize(?string $phone): ?string
    {
        if ($phone === null) {
            return null;
        }

        $digits = preg_replace('/\D+/', '', $phone) ?? '';

        if ($digits === '') {
            return null;
        }

        if (str_starts_with($digits, '62')) {
            $digits = '0'.substr($digits, 2);
        } elseif (str_starts_with($digits, '8')) {
            $digits = '0'.$digits;
        }

        if (strlen($digits) < 8) {
            return null;
        }

        return $digits;
    }

    public function equals(?string $left, ?string $right): bool
    {
        $a = $this->normalize($left);
        $b = $this->normalize($right);

        return $a !== null && $b !== null && $a === $b;
    }
}
