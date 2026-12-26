<?php

namespace App\Services\Conflicts\Detection;

use Normalizer;

final class ContentHash
{
    public static function normalize(string $text): string
    {
        if (class_exists(Normalizer::class)) {
            $normalized = Normalizer::normalize($text, Normalizer::FORM_C);

            if (is_string($normalized)) {
                $text = $normalized;
            }
        }

        $collapsed = preg_replace('/[\s\p{Z}]+/u', ' ', $text) ?? $text;

        return trim($collapsed);
    }

    public static function hash(string $text): string
    {
        return hash('sha256', self::normalize($text));
    }
}
