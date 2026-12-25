<?php

namespace App\Services\Parser\Header;

use App\Support\Wib;
use Carbon\CarbonImmutable;
use Throwable;

final class ConversationHeaderParser
{
    private const DATE_PATTERN = '\d{1,2}[\/.\-]\d{1,2}(?:[\/.\-]\d{2,4})?';

    private const TIME_PATTERN = '\d{1,2}[:.]\d{2}(?:[:.]\d{2})?(?:\s+[AaPp]\.?\s?[Mm]\.?)?';

    private const BRACKET_REGEX = '/^\[\s*('.self::DATE_PATTERN.')\s*[,\s]\s*('.self::TIME_PATTERN.')\s*\]\s*(.*)$/u';

    private const PLAIN_REGEX = '/^('.self::DATE_PATTERN.')\s*[,\s]\s*('.self::TIME_PATTERN.')\s*(?:[-–—]\s*)?(.*)$/u';

    private const TIME_REGEX = '/^(\d{1,2})[:.](\d{2})(?:[:.](\d{2}))?(?:\s+([AaPp])\.?\s?([Mm])\.?)?$/u';

    public function parse(string $raw, HeaderContext $ctx): ParsedConversation
    {
        $records = $this->classifyRecords($raw);

        if ($records === []) {
            return new ParsedConversation(false, [], null, []);
        }

        if ($records[0]['type'] !== 'header') {
            return $this->parseHeaderless($records, $ctx);
        }

        return $this->parseWithHeaders($records, $ctx);
    }

    /**
     * @param  list<array<string, mixed>>  $records
     */
    private function parseHeaderless(array $records, HeaderContext $ctx): ParsedConversation
    {
        $texts = [];

        foreach ($records as $record) {
            $texts[] = $record['type'] === 'header' ? $record['raw'] : $record['text'];
        }

        $body = trim(implode("\n", $texts));

        $bubbles = $body === '' ? [] : [
            new MessageBubble(
                0,
                null,
                MessageBubble::ROLE_TIDAK_DIKETAHUI,
                $ctx->receivedAt->setTimezone('UTC'),
                $body,
            ),
        ];

        return new ParsedConversation(false, $bubbles, null, []);
    }

    /**
     * @param  list<array<string, mixed>>  $records
     */
    private function parseWithHeaders(array $records, HeaderContext $ctx): ParsedConversation
    {
        $hasDmy = false;
        $hasMdy = false;

        foreach ($records as $record) {
            if ($record['type'] !== 'header') {
                continue;
            }

            [$first, $second] = $this->dateParts($record['date']);
            $looksDmy = $first > 12;
            $looksMdy = $second > 12;

            if ($looksDmy && $looksMdy) {
                throw new HeaderParseException($record['index'], 'tanggal tidak valid');
            }

            if ($looksDmy) {
                if ($hasMdy) {
                    throw new HeaderParseException($record['index'], 'urutan tanggal bertentangan dengan baris sebelumnya');
                }

                $hasDmy = true;
            }

            if ($looksMdy) {
                if ($hasDmy) {
                    throw new HeaderParseException($record['index'], 'urutan tanggal bertentangan dengan baris sebelumnya');
                }

                $hasMdy = true;
            }
        }

        $ambiguities = [];

        if ($hasDmy) {
            $dateOrder = ParsedConversation::DATE_ORDER_DMY;
            $resolveOrder = $dateOrder;
        } elseif ($hasMdy) {
            $dateOrder = ParsedConversation::DATE_ORDER_MDY;
            $resolveOrder = $dateOrder;
        } elseif ($ctx->phoneDateOrder !== null) {
            $dateOrder = $ctx->phoneDateOrder;
            $resolveOrder = $dateOrder;
        } else {
            $dateOrder = null;
            $resolveOrder = ParsedConversation::DATE_ORDER_DMY;
            $ambiguities[] = ParsedConversation::AMBIGUITY_DATE_ORDER;
        }

        $bubbles = [];
        $current = null;

        foreach ($records as $record) {
            if ($record['type'] === 'header') {
                if ($current !== null) {
                    $bubbles[] = $this->buildBubble(count($bubbles), $current);
                }

                $sentAt = $this->parseSentAt(
                    $record['date'],
                    $record['time'],
                    $resolveOrder,
                    $ctx,
                    $record['index'],
                );

                $current = [
                    'label' => $record['label'],
                    'role' => $this->roleFor($record['label'], $ctx),
                    'sentAt' => $sentAt,
                    'bodyParts' => [$record['body']],
                ];

                continue;
            }

            if ($current !== null) {
                $current['bodyParts'][] = $record['text'];
            }
        }

        if ($current !== null) {
            $bubbles[] = $this->buildBubble(count($bubbles), $current);
        }

        return new ParsedConversation(true, $bubbles, $dateOrder, $ambiguities);
    }

    /**
     * @param  array{label: string, role: string, sentAt: CarbonImmutable, bodyParts: list<string>}  $data
     */
    private function buildBubble(int $index, array $data): MessageBubble
    {
        return new MessageBubble(
            $index,
            $data['label'],
            $data['role'],
            $data['sentAt'],
            trim(implode("\n", $data['bodyParts'])),
        );
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function classifyRecords(string $raw): array
    {
        $normalized = $this->normalize($raw);
        $lines = explode("\n", $normalized);
        $records = [];

        foreach ($lines as $index => $line) {
            $record = $this->classifyLine(rtrim($line), $index);

            if ($record !== null) {
                $records[] = $record;
            }
        }

        return $records;
    }

    /**
     * @return array<string, mixed>|null
     */
    private function classifyLine(string $line, int $index): ?array
    {
        $trimmed = trim($line);

        if ($trimmed === '') {
            return null;
        }

        $dateRaw = null;
        $timeRaw = null;
        $rest = null;

        if (preg_match(self::BRACKET_REGEX, $trimmed, $matches)) {
            $dateRaw = $matches[1];
            $timeRaw = $matches[2];
            $rest = trim($matches[3]);
        } elseif (preg_match(self::PLAIN_REGEX, $trimmed, $matches)) {
            $dateRaw = $matches[1];
            $timeRaw = $matches[2];
            $rest = trim($matches[3]);
        }

        if ($dateRaw !== null && $timeRaw !== null) {
            $hasSpeaker = false;
            $label = '';
            $body = '';

            if (! preg_match('#^[A-Za-z][A-Za-z0-9+.\-]*://#', $rest)) {
                $colon = strpos($rest, ':');

                if ($colon !== false) {
                    $candidate = trim(substr($rest, 0, $colon));

                    if ($candidate !== '') {
                        $hasSpeaker = true;
                        $label = $candidate;
                        $body = trim(substr($rest, $colon + 1));
                    }
                }
            }

            if ($hasSpeaker) {
                if ($this->isSystemBody($body)) {
                    return null;
                }

                return [
                    'type' => 'header',
                    'index' => $index,
                    'date' => $dateRaw,
                    'time' => $timeRaw,
                    'label' => $label,
                    'body' => $body,
                    'raw' => $trimmed,
                ];
            }

            if ($rest === '' || $this->isSystemText($rest)) {
                return null;
            }

            return [
                'type' => 'plain',
                'index' => $index,
                'text' => $rest,
                'raw' => $trimmed,
            ];
        }

        if ($this->isSystemText($trimmed)) {
            return null;
        }

        return [
            'type' => 'plain',
            'index' => $index,
            'text' => $trimmed,
            'raw' => $trimmed,
        ];
    }

    private function isSystemBody(string $text): bool
    {
        $text = trim($text);

        if ($text === '') {
            return false;
        }

        $patterns = [
            '/pesan dan panggilan terenkripsi/iu',
            '/messages and calls are end-to-end encrypted/iu',
            '/^(pesan ini dihapus|this message was deleted|anda menghapus pesan ini|you deleted this message)\b/iu',
            '/^(menunggu pesan ini|waiting for this message)\b/iu',
            '/^(pesan|message)\s+ini\s+tidak\s+dapat\s+ditampilkan\b/iu',
        ];

        foreach ($patterns as $pattern) {
            if (preg_match($pattern, $text) === 1) {
                return true;
            }
        }

        return false;
    }

    private function isSystemText(string $text): bool
    {
        if ($this->isSystemBody($text)) {
            return true;
        }

        $patterns = [
            '/^.{1,120}\s+(keluar|left|bergabung|joined)$/iu',
            '/^.{1,120}\s+(menambahkan|added|mengeluarkan|removed|mengubah|changed)\b/iu',
            '/^(anda|you)\s+(membuat|created|ditambahkan|were added|menambahkan|added|mengeluarkan|removed)\b/iu',
            '/^(grup ini|this group)\b/iu',
        ];

        foreach ($patterns as $pattern) {
            if (preg_match($pattern, trim($text)) === 1) {
                return true;
            }
        }

        return false;
    }

    private function normalize(string $raw): string
    {
        $normalized = preg_replace('/^\xEF\xBB\xBF/', '', $raw) ?? $raw;
        $normalized = str_replace(["\r\n", "\r"], "\n", $normalized);
        $normalized = preg_replace(
            '/[\x{200B}\x{200E}\x{200F}\x{202A}-\x{202E}\x{2066}-\x{2069}\x{FEFF}\x{00AD}]/u',
            '',
            $normalized,
        ) ?? $normalized;

        return preg_replace(
            '/[\x{00A0}\x{1680}\x{2000}-\x{200A}\x{202F}\x{205F}\x{3000}]/u',
            ' ',
            $normalized,
        ) ?? $normalized;
    }

    /**
     * @return array{0: int, 1: int}
     */
    private function dateParts(string $dateRaw): array
    {
        $parts = preg_split('/[\/.\-]/', $dateRaw) ?: [];

        return [(int) ($parts[0] ?? 0), (int) ($parts[1] ?? 0)];
    }

    private function parseSentAt(
        string $dateRaw,
        string $timeRaw,
        string $order,
        HeaderContext $ctx,
        int $lineIndex,
    ): CarbonImmutable {
        $date = $this->resolveDate($dateRaw, $order, $ctx, $lineIndex);
        [$hour, $minute, $second] = $this->parseTime($timeRaw, $lineIndex);

        $expected = sprintf(
            '%d-%d-%d %d:%02d:%02d',
            $date['year'],
            $date['month'],
            $date['day'],
            $hour,
            $minute,
            $second,
        );

        try {
            $wib = CarbonImmutable::createFromFormat('!Y-n-j G:i:s', $expected, Wib::TIMEZONE);
        } catch (Throwable) {
            throw new HeaderParseException($lineIndex, 'tanggal atau jam tidak valid');
        }

        if (! $wib instanceof CarbonImmutable || $wib->format('Y-n-j G:i:s') !== $expected) {
            throw new HeaderParseException($lineIndex, 'tanggal atau jam tidak valid');
        }

        return $wib->setTimezone('UTC');
    }

    /**
     * @return array{year: int, month: int, day: int}
     */
    private function resolveDate(string $dateRaw, string $order, HeaderContext $ctx, int $lineIndex): array
    {
        $parts = preg_split('/[\/.\-]/', $dateRaw) ?: [];

        if (count($parts) < 2) {
            throw new HeaderParseException($lineIndex, 'tanggal tidak valid');
        }

        $first = (int) $parts[0];
        $second = (int) $parts[1];

        if ($order === ParsedConversation::DATE_ORDER_DMY) {
            $day = $first;
            $month = $second;
        } else {
            $month = $first;
            $day = $second;
        }

        if (isset($parts[2]) && $parts[2] !== '') {
            $yearPart = (string) $parts[2];
            $year = strlen($yearPart) === 2 ? 2000 + (int) $yearPart : (int) $yearPart;

            if (! checkdate($month, $day, $year)) {
                throw new HeaderParseException($lineIndex, 'tanggal tidak valid');
            }

            return ['year' => $year, 'month' => $month, 'day' => $day];
        }

        $receivedYear = (int) $ctx->receivedAt->format('Y');
        $receivedDayTimestamp = $ctx->receivedAt->startOfDay()->getTimestamp();
        $candidates = [];

        foreach ([$receivedYear - 1, $receivedYear, $receivedYear + 1] as $candidateYear) {
            if (! checkdate($month, $day, $candidateYear)) {
                continue;
            }

            $timestamp = CarbonImmutable::create($candidateYear, $month, $day, 0, 0, 0, Wib::TIMEZONE)->getTimestamp();

            $candidates[] = [
                'year' => $candidateYear,
                'distance' => abs($timestamp - $receivedDayTimestamp),
                'priority' => $candidateYear === $receivedYear ? 0 : 1,
            ];
        }

        if ($candidates === []) {
            throw new HeaderParseException($lineIndex, 'tanggal tidak valid');
        }

        usort(
            $candidates,
            static fn (array $a, array $b): int => [$a['distance'], $a['priority'], -$a['year']]
                <=> [$b['distance'], $b['priority'], -$b['year']],
        );

        return [
            'year' => $candidates[0]['year'],
            'month' => $month,
            'day' => $day,
        ];
    }

    /**
     * @return array{0: int, 1: int, 2: int}
     */
    private function parseTime(string $timeRaw, int $lineIndex): array
    {
        if (! preg_match(self::TIME_REGEX, trim($timeRaw), $matches)) {
            throw new HeaderParseException($lineIndex, 'jam tidak valid');
        }

        $hour = (int) $matches[1];
        $minute = (int) $matches[2];
        $second = isset($matches[3]) && $matches[3] !== '' ? (int) $matches[3] : 0;
        $meridiem = isset($matches[4]) && $matches[4] !== '' ? strtoupper($matches[4]) : null;

        if ($minute > 59 || $second > 59) {
            throw new HeaderParseException($lineIndex, 'jam tidak valid');
        }

        if ($meridiem !== null) {
            if ($hour < 1 || $hour > 12) {
                throw new HeaderParseException($lineIndex, 'jam tidak valid');
            }

            if ($meridiem === 'A') {
                if ($hour === 12) {
                    $hour = 0;
                }
            } elseif ($hour !== 12) {
                $hour += 12;
            }
        } elseif ($hour > 23) {
            throw new HeaderParseException($lineIndex, 'jam tidak valid');
        }

        return [$hour, $minute, $second];
    }

    private function roleFor(string $label, HeaderContext $ctx): string
    {
        $normalized = $this->normalizeName($label);

        foreach ($ctx->technicianNames as $name) {
            if ($this->normalizeName($name) === $normalized) {
                return MessageBubble::ROLE_TEKNISI;
            }
        }

        return MessageBubble::ROLE_KLIEN;
    }

    private function normalizeName(string $name): string
    {
        $collapsed = preg_replace('/\s+/u', ' ', trim($name)) ?? trim($name);

        return mb_strtolower($collapsed, 'UTF-8');
    }
}
