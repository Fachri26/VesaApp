<?php

namespace App\Services\Parser\Text;

use App\Services\Parser\Header\MessageBubble;
use App\Services\Parser\Header\ParsedConversation;

final class Masker
{
    private const PHONE_PATTERN = '/(?<![\d])(?:\+62|62|0)[\s\-().]?(?:\d[\s\-().]?){7,13}\d(?![\d])/u';

    private const FORBIDDEN_KEYS = [
        'nomor_mentah',
        'telepon',
        'phone',
        'nomor_telepon',
        'no_hp',
        'nomor_hp',
        'telp',
        'whatsapp',
        'kontak_telepon',
    ];

    public function __construct(
        private readonly AbbreviationExpander $expander = new AbbreviationExpander,
    ) {}

    public function maskForAi(ParsedConversation $conversation, MaskContext $ctx): MaskedConversation
    {
        $ctx->placeholders = [];

        $speakerTokens = [];
        $speakerCounter = 0;

        foreach ($conversation->bubbles as $bubble) {
            $label = $bubble->speakerLabel;

            if ($label === null || trim($label) === '') {
                continue;
            }

            $key = $this->normalizeName($label);

            if (isset($speakerTokens[$key])) {
                continue;
            }

            if ($bubble->speakerRole === MessageBubble::ROLE_TEKNISI) {
                $token = 'TEKNISI';
            } else {
                $speakerCounter++;
                $token = 'KLIEN-'.$speakerCounter;
            }

            $speakerTokens[$key] = ['token' => $token, 'label' => trim($label)];
            $ctx->remember($token, trim($label));
        }

        $clientTokens = [];
        $clientCounter = 0;
        $knownClients = $ctx->knownClientNames();
        uasort($knownClients, static fn (string $a, string $b): int => mb_strlen($b) <=> mb_strlen($a));

        foreach ($knownClients as $id => $name) {
            $clientCounter++;
            $token = 'KLIEN-DIKENAL-'.$clientCounter;
            $clientTokens[] = ['token' => $token, 'name' => $name];
            $ctx->remember($token, $name);
        }

        $phoneTokens = [];
        $phoneCounter = 0;
        $addressTokens = [];
        $addressCounter = 0;

        $addresses = array_values(array_filter(array_map(
            static fn (mixed $address): string => trim((string) $address),
            $ctx->addresses,
        ), static fn (string $address): bool => $address !== ''));
        usort($addresses, static fn (string $a, string $b): int => mb_strlen($b) <=> mb_strlen($a));

        $maskedBubbles = [];
        $aiLines = [];
        $auditLines = [];
        $allAmbiguities = [];

        foreach ($conversation->bubbles as $bubble) {
            $expanded = $this->expander->expand($bubble->body);
            $text = $expanded['text'];
            $ambiguities = array_values(array_unique(array_merge($conversation->ambiguities, $expanded['ambiguities'])));
            $allAmbiguities = array_merge($allAmbiguities, $ambiguities);

            $labelKey = $bubble->speakerLabel !== null ? $this->normalizeName($bubble->speakerLabel) : null;
            $speakerToken = $labelKey !== null && isset($speakerTokens[$labelKey])
                ? $speakerTokens[$labelKey]['token']
                : ($bubble->speakerRole === MessageBubble::ROLE_TEKNISI ? 'TEKNISI' : 'KLIEN');

            $aiBody = $this->stripPhones($text);
            $aiBody = $this->replaceSpeakers($aiBody, $speakerTokens);
            $aiBody = $this->replaceKnownClients($aiBody, $clientTokens);

            $auditBody = $this->tokenizePhones($text, $ctx, $phoneTokens, $phoneCounter);
            $auditBody = $this->tokenizeAddresses($auditBody, $ctx, $addresses, $addressTokens, $addressCounter);
            $auditBody = $this->replaceSpeakers($auditBody, $speakerTokens);
            $auditBody = $this->replaceKnownClients($auditBody, $clientTokens);

            $maskedBubbles[] = new MaskedBubble(
                $bubble->index,
                $bubble->speakerRole,
                $speakerToken,
                $aiBody,
                $auditBody,
                $ambiguities,
            );

            $aiLines[] = sprintf('[%d] %s: %s', $bubble->index, $speakerToken, $aiBody);
            $auditLines[] = sprintf('[%d] %s: %s', $bubble->index, $speakerToken, $auditBody);
        }

        return new MaskedConversation(
            $conversation->hasHeader,
            $maskedBubbles,
            implode("\n", $aiLines),
            implode("\n", $auditLines),
            $ctx->placeholders,
            array_values(array_unique($allAmbiguities)),
        );
    }

    /**
     * @param  array<mixed>  $aiResult
     * @return array<mixed>
     */
    public function restore(array $aiResult, MaskContext $ctx): array
    {
        $ambiguities = [];
        $restored = $this->restoreValue($aiResult, $ctx, $ambiguities);

        if ($restored !== [] && $ambiguities !== []) {
            $restored['_restore_ambiguities'] = array_values(array_unique($ambiguities));
        }

        return is_array($restored) ? $restored : [];
    }

    /**
     * @param  array<string, array{token: string, label: string}>  $speakerTokens
     */
    private function replaceSpeakers(string $text, array $speakerTokens): string
    {
        $entries = array_values($speakerTokens);
        usort($entries, static fn (array $a, array $b): int => mb_strlen($b['label']) <=> mb_strlen($a['label']));

        foreach ($entries as $entry) {
            $text = preg_replace(
                '/(?<![\p{L}\p{N}_])'.preg_quote($entry['label'], '/').'(?![\p{L}\p{N}_])/iu',
                $entry['token'],
                $text,
            ) ?? $text;
        }

        return $text;
    }

    /**
     * @param  list<array{token: string, name: string}>  $clientTokens
     */
    private function replaceKnownClients(string $text, array $clientTokens): string
    {
        foreach ($clientTokens as $entry) {
            $text = preg_replace(
                '/(?<![\p{L}\p{N}_])'.preg_quote($entry['name'], '/').'(?![\p{L}\p{N}_])/iu',
                $entry['token'],
                $text,
            ) ?? $text;
        }

        return $text;
    }

    private function stripPhones(string $text): string
    {
        $cleaned = preg_replace(self::PHONE_PATTERN, '', $text) ?? $text;
        $cleaned = preg_replace('/[ \t]{2,}/u', ' ', $cleaned) ?? $cleaned;

        return trim($cleaned);
    }

    /**
     * @param  list<array{token: string, original: string}>  $phoneTokens
     */
    private function tokenizePhones(string $text, MaskContext $ctx, array &$phoneTokens, int &$counter): string
    {
        return preg_replace_callback(self::PHONE_PATTERN, static function (array $matches) use ($ctx, &$phoneTokens, &$counter): string {
            $original = $matches[0];

            foreach ($phoneTokens as $entry) {
                if ($entry['original'] === $original) {
                    return $entry['token'];
                }
            }

            $counter++;
            $token = 'TELP-'.$counter;
            $phoneTokens[] = ['token' => $token, 'original' => $original];
            $ctx->remember($token, $original);

            return $token;
        }, $text) ?? $text;
    }

    /**
     * @param  list<string>  $addresses
     * @param  list<array{token: string, original: string}>  $addressTokens
     */
    private function tokenizeAddresses(
        string $text,
        MaskContext $ctx,
        array $addresses,
        array &$addressTokens,
        int &$counter,
    ): string {
        foreach ($addresses as $address) {
            $pattern = '/(?<![\p{L}\p{N}_])'.preg_quote($address, '/').'(?![\p{L}\p{N}_])/iu';

            if (preg_match($pattern, $text) !== 1) {
                continue;
            }

            $token = null;

            foreach ($addressTokens as $entry) {
                if ($entry['original'] === $address) {
                    $token = $entry['token'];
                    break;
                }
            }

            if ($token === null) {
                $counter++;
                $token = 'ALAMAT-'.$counter;
                $addressTokens[] = ['token' => $token, 'original' => $address];
                $ctx->remember($token, $address);
            }

            $text = preg_replace($pattern, $token, $text) ?? $text;
        }

        return $text;
    }

    /**
     * @param  list<string>  $ambiguities
     */
    private function restoreValue(mixed $value, MaskContext $ctx, array &$ambiguities): mixed
    {
        if (is_array($value)) {
            $result = [];

            foreach ($value as $key => $item) {
                if (is_string($key) && $this->isForbiddenKey($key)) {
                    $ambiguities[] = 'field_terlarang:'.strtolower($key);

                    continue;
                }

                $result[$key] = $this->restoreValue($item, $ctx, $ambiguities);
            }

            return $result;
        }

        if (! is_string($value)) {
            return $value;
        }

        $restored = $value;
        $tokens = $ctx->placeholders;
        uksort($tokens, static fn (string $a, string $b): int => strlen($b) <=> strlen($a));

        foreach ($tokens as $token => $original) {
            $restored = preg_replace(
                '/(?<![\p{L}\p{N}_\-])'.preg_quote($token, '/').'(?![\p{L}\p{N}_\-])/u',
                str_replace(['\\', '$'], ['\\\\', '\\$'], $original),
                $restored,
            ) ?? $restored;
        }

        if (preg_match('/\b(?:TEKNISI|KLIEN(?:-DIKENAL)?-\d+|TELP-\d+|ALAMAT-\d+)\b/u', $restored) === 1) {
            $ambiguities[] = 'token_tidak_dikenal';
        }

        if (preg_match(self::PHONE_PATTERN, $restored) === 1) {
            $restored = preg_replace(self::PHONE_PATTERN, '', $restored) ?? $restored;
            $restored = trim(preg_replace('/[ \t]{2,}/u', ' ', $restored) ?? $restored);
            $ambiguities[] = 'nomor_telepon';
        }

        return $restored;
    }

    private function isForbiddenKey(string $key): bool
    {
        $normalized = strtolower($key);

        if (in_array($normalized, self::FORBIDDEN_KEYS, true)) {
            return true;
        }

        return str_contains($normalized, 'nomor_mentah');
    }

    private function normalizeName(string $name): string
    {
        $collapsed = preg_replace('/\s+/u', ' ', trim($name)) ?? trim($name);

        return mb_strtolower($collapsed, 'UTF-8');
    }
}
