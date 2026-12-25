<?php

namespace App\Services\Parser\Time;

use App\Enums\PrayerName;
use App\Services\Prayer\PrayerResolver;
use App\Services\Settings\Settings;
use Carbon\CarbonImmutable;

final class DateTimeResolver
{
    public const REASON_TANGGAL_LAMPAU = 'tanggal_lampau';

    public const REASON_HARI_INI_DISEBUT = 'hari_ini_disebut';

    public const REASON_ACUAN_TIDAK_JELAS = 'acuan_waktu_tidak_jelas';

    public const REASON_TANGGAL_TIDAK_DIKENAL = 'tanggal_tidak_dikenal';

    public const REASON_WAKTU_TIDAK_DISEBUT = 'waktu_tidak_disebut';

    public const REASON_WAKTU_TIDAK_DIKENAL = 'waktu_tidak_dikenal';

    public const REASON_JAM_PAGI_ATAU_MALAM = 'jam_pagi_atau_malam';

    public const REASON_DI_LUAR_JAM_KUNJUNGAN = 'di_luar_jam_kunjungan';

    public const REASON_BATAS_BUKAN_JAM = 'batas_bukan_jam_janji';

    public const REASON_PENANDA_SALAT_TIDAK_DIKENAL = 'penanda_salat_tidak_dikenal';

    private const HARI = [
        'senin' => 1,
        'selasa' => 2,
        'rabu' => 3,
        'kamis' => 4,
        'jumat' => 5,
        'jum\'at' => 5,
        'sabtu' => 6,
        'minggu' => 0,
        'ahad' => 0,
    ];

    private const BULAN = [
        'januari' => 1, 'jan' => 1,
        'februari' => 2, 'pebruari' => 2, 'feb' => 2,
        'maret' => 3, 'mar' => 3,
        'april' => 4, 'apr' => 4,
        'mei' => 5,
        'juni' => 6, 'jun' => 6,
        'juli' => 7, 'jul' => 7,
        'agustus' => 8, 'agu' => 8, 'ags' => 8,
        'september' => 9, 'sep' => 9, 'sept' => 9,
        'oktober' => 10, 'okt' => 10,
        'november' => 11, 'nov' => 11, 'nop' => 11,
        'desember' => 12, 'des' => 12,
    ];

    private const ANGKA_KATA = [
        'dua belas' => 12,
        'sebelas' => 11,
        'sepuluh' => 10,
        'sembilan' => 9,
        'delapan' => 8,
        'tujuh' => 7,
        'enam' => 6,
        'lima' => 5,
        'empat' => 4,
        'tiga' => 3,
        'dua' => 2,
        'satu' => 1,
    ];

    public function __construct(
        private readonly PrayerResolver $prayer = new PrayerResolver,
    ) {}

    public function resolve(AiWhen $when, ConversationContext $ctx): ResolvedWhen
    {
        $ambiguities = [];
        $baseDate = $this->baseDate($when, $ctx, $ambiguities);
        [$dateWib, $dateReasons] = $this->resolveDate($when->tanggalTeks, $baseDate);

        $ambiguities = array_values(array_unique(array_merge($ambiguities, $dateReasons)));

        $today = $ctx->todayWib->setTimezone('Asia/Jakarta')->format('Y-m-d');
        $tanggalLampau = $dateWib->format('Y-m-d') < $today;

        if ($tanggalLampau) {
            $ambiguities[] = self::REASON_TANGGAL_LAMPAU;
        }

        $prayerMarker = $when->penandaSalat !== null ? trim($when->penandaSalat) : '';

        if ($prayerMarker !== '') {
            [$startsAt, $windowEnd, $timeExact, $tentative, $duration] = $this->resolvePrayer(
                $prayerMarker,
                $when->keterangan,
                $dateWib,
                $ambiguities,
            );
        } else {
            [$startsAt, $windowEnd, $timeExact, $tentative, $duration] = $this->resolveTime(
                $when->waktuTeks,
                $dateWib,
                $ambiguities,
            );
        }

        return new ResolvedWhen(
            $startsAt,
            $windowEnd,
            $timeExact,
            $tentative,
            $dateWib,
            $duration,
            $tanggalLampau,
            array_values(array_unique($ambiguities)),
        );
    }

    /**
     * @param  list<string>  $ambiguities
     */
    private function baseDate(AiWhen $when, ConversationContext $ctx, array &$ambiguities): CarbonImmutable
    {
        if ($when->tanggalBubbleIndex !== null) {
            if (array_key_exists($when->tanggalBubbleIndex, $ctx->bubbleDatesWib)) {
                return CarbonImmutable::createFromFormat(
                    '!Y-m-d',
                    $ctx->bubbleDatesWib[$when->tanggalBubbleIndex],
                    'Asia/Jakarta',
                )->startOfDay();
            }

            $ambiguities[] = self::REASON_ACUAN_TIDAK_JELAS;
        }

        return $ctx->receivedAtWib->setTimezone('Asia/Jakarta')->startOfDay();
    }

    /**
     * @return array{0: CarbonImmutable, 1: list<string>}
     */
    private function resolveDate(?string $teks, CarbonImmutable $baseDate): array
    {
        $text = $this->normalize($teks);

        if ($text === '') {
            return [$baseDate, []];
        }

        if (preg_match('/\bhari\s+ini\b/u', $text) === 1) {
            return [$baseDate, [self::REASON_HARI_INI_DISEBUT]];
        }

        if (preg_match('/\bbesok\s+lusa\b/u', $text) === 1 || preg_match('/\blusa\b/u', $text) === 1) {
            return [$baseDate->addDays(2), []];
        }

        if (preg_match('/\bbesok\b/u', $text) === 1) {
            return [$baseDate->addDays(1), []];
        }

        if (preg_match('/\bkemarin\b/u', $text) === 1) {
            return [$baseDate->subDay(), []];
        }

        $explicit = $this->resolveExplicitDate($text, $baseDate);

        if ($explicit !== null) {
            return $explicit;
        }

        foreach (self::HARI as $name => $dayOfWeek) {
            if (preg_match('/\b'.preg_quote($name, '/').'\b/u', $text) !== 1) {
                continue;
            }

            $delta = ($dayOfWeek - $baseDate->dayOfWeek + 7) % 7;
            $reasons = $delta === 0 ? [self::REASON_HARI_INI_DISEBUT] : [];

            return [$baseDate->addDays($delta), $reasons];
        }

        return [$baseDate, [self::REASON_TANGGAL_TIDAK_DIKENAL]];
    }

    /**
     * @return array{0: CarbonImmutable, 1: list<string>}|null
     */
    private function resolveExplicitDate(string $text, CarbonImmutable $baseDate): ?array
    {
        if (preg_match('/(\d{1,2})\s+([a-z]+)(?:\s+(\d{4}))?/u', $text, $matches) === 1) {
            $month = self::BULAN[$matches[2]] ?? null;

            if ($month !== null) {
                $day = (int) $matches[1];
                $yearText = $matches[3] ?? '';
                $year = $yearText !== '' ? (int) $yearText : null;
                $date = $this->buildDate($day, $month, $year, $baseDate);

                if ($date !== null) {
                    return $this->explicitResult($date, $baseDate);
                }
            }
        }

        if (preg_match('/(\d{1,2})[\/\-](\d{1,2})(?:[\/\-](\d{2,4}))?/u', $text, $matches) === 1) {
            $day = (int) $matches[1];
            $month = (int) $matches[2];
            $yearText = $matches[3] ?? '';
            $year = $yearText !== '' ? (int) $yearText : null;

            if ($year !== null && $year < 100) {
                $year += 2000;
            }

            $date = $this->buildDate($day, $month, $year, $baseDate);

            if ($date !== null) {
                return $this->explicitResult($date, $baseDate);
            }
        }

        return null;
    }

    /**
     * @return array{0: CarbonImmutable, 1: list<string>}
     */
    private function explicitResult(CarbonImmutable $date, CarbonImmutable $baseDate): array
    {
        $reasons = $date->format('Y-m-d') === $baseDate->format('Y-m-d')
            ? [self::REASON_HARI_INI_DISEBUT]
            : [];

        return [$date, $reasons];
    }

    private function buildDate(int $day, int $month, ?int $year, CarbonImmutable $baseDate): ?CarbonImmutable
    {
        if ($month < 1 || $month > 12) {
            return null;
        }

        if ($year !== null) {
            if (! checkdate($month, $day, $year)) {
                return null;
            }

            return CarbonImmutable::createFromFormat(
                '!Y-n-j',
                sprintf('%d-%d-%d', $year, $month, $day),
                'Asia/Jakarta',
            )->startOfDay();
        }

        $candidates = [];

        for ($offset = -1; $offset <= 1; $offset++) {
            $candidateYear = (int) $baseDate->format('Y') + $offset;

            if (! checkdate($month, $day, $candidateYear)) {
                continue;
            }

            $candidate = CarbonImmutable::createFromFormat(
                '!Y-n-j',
                sprintf('%d-%d-%d', $candidateYear, $month, $day),
                'Asia/Jakarta',
            )->startOfDay();

            $candidates[] = [
                'date' => $candidate,
                'distance' => abs((int) $candidate->diffInDays($baseDate)),
                'isPast' => $candidate->lessThan($baseDate) ? 1 : 0,
            ];
        }

        if ($candidates === []) {
            return null;
        }

        usort($candidates, static function (array $a, array $b): int {
            return [$a['distance'], $a['isPast']] <=> [$b['distance'], $b['isPast']];
        });

        return $candidates[0]['date'];
    }

    /**
     * @param  list<string>  $ambiguities
     * @return array{0: CarbonImmutable|null, 1: CarbonImmutable|null, 2: bool, 3: bool, 4: int|null}
     */
    private function resolvePrayer(
        string $marker,
        ?string $keterangan,
        CarbonImmutable $dateWib,
        array &$ambiguities,
    ): array {
        $name = PrayerName::tryFrom(strtolower($marker));

        if ($name === null) {
            $ambiguities[] = self::REASON_PENANDA_SALAT_TIDAK_DIKENAL;

            return [null, null, false, false, null];
        }

        $resolution = $this->prayer->resolve($name, $keterangan, $dateWib);

        if (! $resolution->isResolved()) {
            $ambiguities = array_merge($ambiguities, $resolution->reasons);

            return [null, null, false, false, null];
        }

        $duration = (int) Settings::get('schedule.duration_default_min');

        return [$resolution->at, null, true, false, $duration];
    }

    /**
     * @param  list<string>  $ambiguities
     * @return array{0: CarbonImmutable|null, 1: CarbonImmutable|null, 2: bool, 3: bool, 4: int|null}
     */
    private function resolveTime(?string $teks, CarbonImmutable $dateWib, array &$ambiguities): array
    {
        $text = $this->normalize($teks);

        if ($text === '') {
            $ambiguities[] = self::REASON_WAKTU_TIDAK_DISEBUT;

            return [null, null, false, false, null];
        }

        if (preg_match('/\b(?:sebelum|paling\s+lambat)\b/u', $text) === 1) {
            $ambiguities[] = self::REASON_BATAS_BUKAN_JAM;

            return [null, null, false, false, null];
        }

        if (! $this->hasNumber($text)) {
            $keyword = $this->windowKeyword($text);

            if ($keyword !== null) {
                return $this->resolveWindow($keyword, $dateWib, $ambiguities);
            }

            $ambiguities[] = self::REASON_WAKTU_TIDAK_DIKENAL;

            return [null, null, false, false, null];
        }

        $text = $this->replaceNumberWords($text);
        $text = preg_replace('/\b(?:jam|pukul)\s*(\d{1,2})\s*-?\s*an\b/u', 'jam $1', $text) ?? $text;

        if (preg_match('/\bsetengah\s+(\d{1,2})\b/u', $text, $matches) === 1) {
            $n = (int) $matches[1];

            if ($n < 1 || $n > 12) {
                $ambiguities[] = self::REASON_WAKTU_TIDAK_DIKENAL;

                return [null, null, false, false, null];
            }

            $hour = $n - 1;
            $minute = 30;
        } elseif (preg_match('/(\d{1,2})(?:[:.](\d{2}))?/u', $text, $matches) === 1) {
            $hour = (int) $matches[1];
            $minute = isset($matches[2]) && $matches[2] !== '' ? (int) $matches[2] : 0;
        } else {
            $ambiguities[] = self::REASON_WAKTU_TIDAK_DIKENAL;

            return [null, null, false, false, null];
        }

        if ($minute > 59) {
            $ambiguities[] = self::REASON_WAKTU_TIDAK_DIKENAL;

            return [null, null, false, false, null];
        }

        $qualifier = preg_match('/\b(pagi|siang|sore|malam)\b/u', $text, $matches) === 1
            ? $matches[1]
            : null;

        if ($hour > 12) {
            $ambiguities[] = self::REASON_DI_LUAR_JAM_KUNJUNGAN;

            return [null, null, false, false, null];
        }

        $totalMinutes = $this->hourToMinutes($hour, $minute, $qualifier, $ambiguities);

        if ($totalMinutes === null) {
            return [null, null, false, false, null];
        }

        $minuteOfDay = (($totalMinutes % 1440) + 1440) % 1440;

        if (! $this->withinVisitHours($minuteOfDay)) {
            $ambiguities[] = self::REASON_DI_LUAR_JAM_KUNJUNGAN;

            return [null, null, false, false, null];
        }

        $startsAt = $this->wibToUtc($dateWib, $totalMinutes);
        $duration = (int) Settings::get('schedule.duration_default_min');

        return [$startsAt, null, true, false, $duration];
    }

    /**
     * @param  list<string>  $ambiguities
     */
    private function hourToMinutes(int $hour, int $minute, ?string $qualifier, array &$ambiguities): ?int
    {
        if ($qualifier === null) {
            if ($hour >= 1 && $hour <= 6) {
                return ($hour + 12) * 60 + $minute;
            }

            if ($hour >= 7 && $hour <= 9) {
                $ambiguities[] = self::REASON_JAM_PAGI_ATAU_MALAM;

                return null;
            }

            if ($hour === 0 || ($hour >= 10 && $hour <= 12)) {
                return $hour * 60 + $minute;
            }

            $ambiguities[] = self::REASON_DI_LUAR_JAM_KUNJUNGAN;

            return null;
        }

        return match ($qualifier) {
            'pagi' => ($hour === 12 ? 0 : $hour) * 60 + $minute,
            'siang' => ($hour >= 1 && $hour <= 6 ? $hour + 12 : $hour) * 60 + $minute,
            'sore' => ($hour >= 1 && $hour <= 11 ? $hour + 12 : $hour) * 60 + $minute,
            'malam' => match (true) {
                $hour === 12 => 24 * 60 + $minute,
                $hour >= 1 && $hour <= 5 => (24 + $hour) * 60 + $minute,
                $hour >= 6 && $hour <= 11 => ($hour + 12) * 60 + $minute,
                default => $hour * 60 + $minute,
            },
            default => null,
        };
    }

    /**
     * @param  list<string>  $ambiguities
     * @return array{0: CarbonImmutable|null, 1: CarbonImmutable|null, 2: bool, 3: bool, 4: int|null}
     */
    private function resolveWindow(string $keyword, CarbonImmutable $dateWib, array &$ambiguities): array
    {
        $windows = Settings::get('schedule.windows');

        if (! is_array($windows) || ! isset($windows[$keyword]) || ! is_array($windows[$keyword])) {
            $ambiguities[] = self::REASON_WAKTU_TIDAK_DIKENAL;

            return [null, null, false, false, null];
        }

        $start = $this->timeToMinutes($windows[$keyword][0] ?? null);
        $end = $this->timeToMinutes($windows[$keyword][1] ?? null);

        if ($start === null || $end === null || $end <= $start) {
            $ambiguities[] = self::REASON_WAKTU_TIDAK_DIKENAL;

            return [null, null, false, false, null];
        }

        return [
            $this->wibToUtc($dateWib, $start),
            $this->wibToUtc($dateWib, $end),
            false,
            true,
            $end - $start,
        ];
    }

    private function withinVisitHours(int $minuteOfDay): bool
    {
        $visit = Settings::get('schedule.visit_hours');
        $start = $this->timeToMinutes(is_array($visit) ? ($visit[0] ?? null) : null);
        $end = $this->timeToMinutes(is_array($visit) ? ($visit[1] ?? null) : null);

        if ($start === null || $end === null) {
            $start = 7 * 60;
            $end = 21 * 60;
        }

        return $minuteOfDay >= $start && $minuteOfDay <= $end;
    }

    private function timeToMinutes(mixed $value): ?int
    {
        if (! is_string($value) || preg_match('/^([01]\d|2[0-3]):([0-5]\d)$/', $value, $matches) !== 1) {
            return null;
        }

        return (int) $matches[1] * 60 + (int) $matches[2];
    }

    private function wibToUtc(CarbonImmutable $dateWib, int $minutesFromMidnight): CarbonImmutable
    {
        return $dateWib
            ->setTimezone('Asia/Jakarta')
            ->startOfDay()
            ->addMinutes($minutesFromMidnight)
            ->setTimezone('UTC');
    }

    private function windowKeyword(string $text): ?string
    {
        if (preg_match('/\b(pagi|siang|sore|malam)\b/u', $text, $matches) === 1) {
            return $matches[1];
        }

        return null;
    }

    private function hasNumber(string $text): bool
    {
        if (preg_match('/\d/', $text) === 1) {
            return true;
        }

        foreach (array_keys(self::ANGKA_KATA) as $word) {
            if (preg_match('/\b'.preg_quote($word, '/').'\b/u', $text) === 1) {
                return true;
            }
        }

        return false;
    }

    private function replaceNumberWords(string $text): string
    {
        foreach (self::ANGKA_KATA as $word => $number) {
            $text = preg_replace('/\b'.preg_quote($word, '/').'\b/u', (string) $number, $text) ?? $text;
        }

        return $text;
    }

    private function normalize(?string $text): string
    {
        if ($text === null) {
            return '';
        }

        $normalized = strtolower(trim($text));
        $normalized = preg_replace('/[\x{2010}-\x{2015}]/u', '-', $normalized) ?? $normalized;
        $normalized = preg_replace('/\s+/u', ' ', $normalized) ?? $normalized;

        return trim($normalized, " \t\n\r\0\x0B.,!?;:");
    }
}
