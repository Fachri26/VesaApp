<?php

namespace App\Services\Parser\Text;

final class AbbreviationExpander
{
    /**
     * @return array{text: string, ambiguities: list<string>}
     */
    public function expand(string $text): array
    {
        $map = config('vesa.parser.abbreviations', []);
        $map = is_array($map) ? $map : [];
        $ambiguous = config('vesa.parser.ambiguous_abbreviations', ['d', 'k']);
        $ambiguous = is_array($ambiguous) ? array_map('strtolower', $ambiguous) : [];

        $ambiguities = [];

        $expanded = preg_replace_callback(
            '/(?<![\p{L}\p{N}_])([A-Za-z]+)(?![\p{L}\p{N}_])/u',
            static function (array $matches) use ($map, $ambiguous, &$ambiguities): string {
                $original = $matches[1];
                $lower = strtolower($original);

                if (in_array($lower, $ambiguous, true)) {
                    $ambiguities[] = 'singkatan_ambigu:'.$lower;
                }

                if (! array_key_exists($lower, $map)) {
                    return $original;
                }

                $replacement = (string) $map[$lower];

                if ($original !== '' && mb_strtoupper(mb_substr($original, 0, 1, 'UTF-8'), 'UTF-8') === mb_substr($original, 0, 1, 'UTF-8')
                    && mb_strtolower(mb_substr($original, 0, 1, 'UTF-8'), 'UTF-8') !== mb_substr($original, 0, 1, 'UTF-8')) {
                    $replacement = mb_strtoupper(mb_substr($replacement, 0, 1, 'UTF-8'), 'UTF-8').mb_substr($replacement, 1, null, 'UTF-8');
                }

                return $replacement;
            },
            $text,
        );

        return [
            'text' => $expanded ?? $text,
            'ambiguities' => array_values(array_unique($ambiguities)),
        ];
    }
}
