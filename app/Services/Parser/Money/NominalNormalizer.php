<?php

namespace App\Services\Parser\Money;

final class NominalNormalizer
{
    public function __construct(
        private readonly ?NominalPolicy $policy = null,
    ) {}

    public function normalize(string $teks): NominalResult
    {
        $policy = $this->policy ?? app(NominalPolicy::class);
        $text = trim($teks);

        if ($text === '') {
            return $this->ambiguous('kosong');
        }

        $text = preg_replace('/\s+/u', ' ', $text) ?? $text;
        $text = preg_replace('/^(?:rp\.?|idr)\s*/i', '', $text) ?? $text;

        if ($text === '') {
            return $this->ambiguous('tidak_terurai');
        }

        if (str_starts_with($text, '-')) {
            return $this->ambiguous('negatif');
        }

        $text = preg_replace('/-(?:an)$/i', '', $text) ?? $text;

        if (preg_match('/^([0-9][0-9.,]*)(?:\s*(rb|ribu|k|jt|juta))?$/i', $text, $matches) !== 1) {
            return $this->ambiguous('tidak_terurai');
        }

        $number = $matches[1];
        $unit = isset($matches[2]) && $matches[2] !== '' ? strtolower($matches[2]) : null;
        $multiplier = match ($unit) {
            'rb', 'ribu', 'k' => 1_000,
            'jt', 'juta' => 1_000_000,
            default => 1,
        };

        $parsed = $this->parseSeparators($number, $unit !== null);

        if ($parsed['error'] !== null) {
            return $this->ambiguous($parsed['error']);
        }

        $intDigits = ltrim($parsed['int'], '0');

        if ($intDigits === '') {
            $intDigits = '0';
        }

        if (strlen($intDigits) > 18) {
            return $this->ambiguous('terlalu_besar');
        }

        $intValue = (int) $intDigits;
        $fraction = $parsed['fraction'];
        $scaledFraction = 0;

        if ($fraction !== null) {
            $trimmed = rtrim($fraction, '0');

            if ($trimmed !== '') {
                if ($unit === null) {
                    return $this->ambiguous('pecahan');
                }

                if (strlen($trimmed) > 6) {
                    return $this->ambiguous('pecahan');
                }

                $power = 10 ** strlen($trimmed);
                $scaled = ((int) $trimmed) * $multiplier;

                if ($scaled % $power !== 0) {
                    return $this->ambiguous('pecahan');
                }

                $scaledFraction = intdiv($scaled, $power);
            }
        }

        if ($intValue > intdiv(PHP_INT_MAX - $scaledFraction, $multiplier)) {
            return $this->ambiguous('terlalu_besar');
        }

        $amount = $intValue * $multiplier + $scaledFraction;

        if ($amount <= 0) {
            return $this->ambiguous('nol');
        }

        $reasons = [];

        if ($unit === null && ! $parsed['hadThousands'] && $fraction === null) {
            $reasons[] = 'tanpa_satuan';
        }

        $reasons = array_values(array_unique(array_merge($reasons, $policy->reasonsFor($amount))));

        return new NominalResult(
            $amount,
            false,
            $reasons !== [],
            $reasons,
        );
    }

    /**
     * @return array{int: string, fraction: string|null, hadThousands: bool, error: string|null}
     */
    private function parseSeparators(string $number, bool $hasUnit): array
    {
        $hasDot = str_contains($number, '.');
        $hasComma = str_contains($number, ',');

        if (! $hasDot && ! $hasComma) {
            if (! ctype_digit($number)) {
                return $this->separatorError('tidak_terurai');
            }

            return ['int' => $number, 'fraction' => null, 'hadThousands' => false, 'error' => null];
        }

        if ($hasDot && $hasComma) {
            $lastDot = strrpos($number, '.');
            $lastComma = strrpos($number, ',');

            if ($lastComma === false || $lastDot === false || $lastComma < $lastDot) {
                return $this->separatorError('ambigu');
            }

            $integerRaw = substr($number, 0, $lastComma);
            $fraction = substr($number, $lastComma + 1);

            if (preg_match('/^\d{1,3}(\.\d{3})+$/', $integerRaw) !== 1) {
                return $this->separatorError('ambigu');
            }

            if ($fraction === '' || ! ctype_digit($fraction)) {
                return $this->separatorError('ambigu');
            }

            return [
                'int' => str_replace('.', '', $integerRaw),
                'fraction' => $fraction,
                'hadThousands' => true,
                'error' => null,
            ];
        }

        if ($hasDot) {
            if (preg_match('/^\d{1,3}(\.\d{3})+$/', $number) !== 1) {
                return $this->separatorError('ambigu');
            }

            return [
                'int' => str_replace('.', '', $number),
                'fraction' => null,
                'hadThousands' => true,
                'error' => null,
            ];
        }

        if (! $hasUnit) {
            return $this->separatorError('ambigu');
        }

        $parts = explode(',', $number);

        if (count($parts) !== 2 || $parts[0] === '' || $parts[1] === '' || ! ctype_digit($parts[0]) || ! ctype_digit($parts[1])) {
            return $this->separatorError('ambigu');
        }

        return ['int' => $parts[0], 'fraction' => $parts[1], 'hadThousands' => false, 'error' => null];
    }

    /**
     * @return array{int: string, fraction: string|null, hadThousands: bool, error: string}
     */
    private function separatorError(string $reason): array
    {
        return ['int' => '', 'fraction' => null, 'hadThousands' => false, 'error' => $reason];
    }

    private function ambiguous(string $reason): NominalResult
    {
        return new NominalResult(null, true, true, [$reason]);
    }
}
