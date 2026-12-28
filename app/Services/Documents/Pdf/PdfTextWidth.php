<?php

namespace App\Services\Documents\Pdf;

class PdfTextWidth
{
    /**
     * @var array<string, array<string, int>>
     */
    private static array $widths = [];

    /**
     * Perkiraan lebar teks memakai metrik font standar Dompdf (AFM).
     */
    public static function width(string $text, string $font = 'Times-Roman', float $size = 11.5): float
    {
        if ($text === '') {
            return 0.0;
        }

        $map = self::widths($font);

        if ($map === []) {
            return mb_strlen($text) * $size * 0.5;
        }

        $units = 0;
        $chars = preg_split('//u', $text, -1, PREG_SPLIT_NO_EMPTY) ?: [];

        foreach ($chars as $char) {
            $code = mb_ord($char, 'UTF-8');
            $units += $map[(string) $code] ?? 500;
        }

        return $units * $size / 1000;
    }

    /**
     * @return array<string, int>
     */
    private static function widths(string $font): array
    {
        if (! isset(self::$widths[$font])) {
            $path = base_path('vendor/dompdf/dompdf/lib/fonts/'.$font.'.afm.json');
            $decoded = is_readable($path) ? json_decode((string) file_get_contents($path), true) : null;
            self::$widths[$font] = is_array($decoded['C'] ?? null) ? $decoded['C'] : [];
        }

        return self::$widths[$font];
    }
}
