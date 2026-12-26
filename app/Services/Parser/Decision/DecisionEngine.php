<?php

namespace App\Services\Parser\Decision;

use App\Services\Clients\AiClientRef;
use App\Services\Clients\ClientMatcher;
use App\Services\Clients\MatchContext;
use App\Services\Clients\MatchResult;
use App\Services\Parser\Header\MessageBubble;
use App\Services\Parser\Money\NominalNormalizer;
use App\Services\Parser\Time\AiWhen;
use App\Services\Parser\Time\ConversationContext;
use App\Services\Parser\Time\DateTimeResolver;
use App\Services\Parser\Time\ResolvedWhen;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

final class DecisionEngine
{
    public const LOW_JENIS_CONFIDENCE = 0.6;

    public const REASON_KLIEN_TIDAK_DIKENAL = 'klien_tidak_dikenal';

    public const REASON_KLIEN_BANYAK = 'klien_banyak';

    public const REASON_NOMINAL_TIDAK_DISEBUT = 'nominal_tidak_disebut';

    public const REASON_JENIS_KEYAKINAN_RENDAH = 'jenis_keyakinan_rendah';

    public const REASON_LEBIH_DARI_SATU_ENTRI = 'lebih_dari_satu_entri';

    public const REASON_TERLALU_BANYAK_ENTRI = 'terlalu_banyak_entri';

    public const REASON_TANPA_HEADER = 'tanpa_header';

    public const REASON_PEKERJAAN_PERLU_DIPILIH = 'pekerjaan_perlu_dipilih';

    public const REASON_DATE_ORDER = 'date_order';

    public const REASON_BENTROK = 'bentrok';

    private const NOMINAL_CONFIRM_REASONS = [
        'di_bawah_ambang',
        'di_atas_ambang',
        'tanpa_satuan',
    ];

    private const EXPENSE_IGNORED_DATE_REASONS = [
        'waktu_tidak_disebut',
        'waktu_tidak_dikenal',
        'jam_pagi_atau_malam',
        'di_luar_jam_kunjungan',
        'batas_bukan_jam_janji',
        'keterangan_kosong',
        'penanda_salat_tidak_dikenal',
    ];

    public function __construct(
        private readonly ClientMatcher $matcher = new ClientMatcher,
        private readonly NominalNormalizer $nominal = new NominalNormalizer,
        private readonly DateTimeResolver $dates = new DateTimeResolver,
        private readonly QuestionBuilder $questions = new QuestionBuilder,
    ) {}

    public function decide(ParsedEntry $entry, ConversationContext $ctx): Decision
    {
        $entries = array_values(array_filter(
            $entry->entries,
            static fn (array $item): bool => ($item['jenis'] ?? 'tidak_ada') !== 'tidak_ada',
        ));

        if ($entries === []) {
            return new Decision(
                Decision::OUTCOME_TIDAK_ADA,
                null,
                [],
                ['tidak_ada'],
                'tidak ada jadwal atau pengeluaran yang terdeteksi',
            );
        }

        $entries = $this->dedupeEntries($entries);

        if (count($entries) > 1) {
            return $this->multipleEntriesDecision($entries, $entry);
        }

        $data = $entries[0];
        $jenis = (string) ($data['jenis'] ?? 'tidak_ada');

        if ($jenis === 'batal') {
            return new Decision(
                Decision::OUTCOME_BELUM_SEPAKAT,
                null,
                [],
                ['dibatalkan'],
                'Percakapan belum sepakat; tidak ada entri yang disimpan.',
            );
        }

        if ($jenis === 'pertanyaan' || $jenis === 'tidak_ada') {
            return new Decision(
                Decision::OUTCOME_TIDAK_ADA,
                null,
                [],
                ['tidak_ada'],
                'tidak ada jadwal atau pengeluaran yang terdeteksi',
            );
        }

        if ($jenis === 'ubah') {
            if (! $this->hasTimeExpression($data)) {
                return new Decision(
                    Decision::OUTCOME_BELUM_SEPAKAT,
                    null,
                    [],
                    ['belum_sepakat'],
                    'Perubahan belum sepakat; tidak ada entri yang disimpan.',
                );
            }

            $jenis = 'jadwal';
        }

        if ($jenis === 'jadwal') {
            return $this->decideSchedule($data, $entry, $ctx);
        }

        if ($jenis === 'pengeluaran') {
            return $this->decideExpense($data, $entry, $ctx);
        }

        return new Decision(
            Decision::OUTCOME_TIDAK_ADA,
            null,
            [],
            ['tidak_ada'],
            'tidak ada jadwal atau pengeluaran yang terdeteksi',
        );
    }

    private function decideSchedule(array $data, ParsedEntry $entry, ConversationContext $ctx): Decision
    {
        $reasons = [];
        $questions = [];
        $when = AiWhen::fromEntry($data);
        $rawClient = is_array($data['klien'] ?? null) ? $data['klien'] : [];
        $ref = AiClientRef::fromArray($rawClient);
        $match = $this->matcher->match($ref, new MatchContext($entry->placeholderNames, $entry->phone));

        $this->applyClientMatch($match, $ref, $reasons, $questions);

        if (! $this->hasTimeExpression($data)) {
            return new Decision(
                Decision::OUTCOME_BELUM_SEPAKAT,
                null,
                [],
                ['belum_sepakat'],
                'Jadwal belum sepakat karena waktu belum disebut.',
            );
        }

        $resolved = $this->dates->resolve($when, $ctx);

        foreach ($resolved->ambiguities as $reason) {
            if ($this->addReason($reasons, $reason)) {
                $this->addQuestion($questions, $this->questionForReason($reason, $data, $resolved, $match, $ref, null));
            }
        }

        if (! $ctx->hasHeader) {
            if ($this->addReason($reasons, self::REASON_TANPA_HEADER)) {
                $this->addQuestion($questions, $this->questions->scheduleConfirmation($resolved));
            }
        }

        foreach ($entry->conversationAmbiguities as $ambiguity) {
            $reason = (string) $ambiguity;

            if ($this->addReason($reasons, $reason)) {
                $this->addQuestion($questions, $this->questionForReason($reason, $data, $resolved, $match, $ref, null));
            }
        }

        $this->applyConfidence($data, $reasons, $questions, $resolved, $match, $ref);
        $this->applyOpenJobCheck($data, $match, $reasons, $questions);

        if ($entry->exceedsMaxEntries) {
            if ($this->addReason($reasons, self::REASON_TERLALU_BANYAK_ENTRI)) {
                $this->addQuestion($questions, $this->questions->generic(self::REASON_TERLALU_BANYAK_ENTRI));
            }
        }

        $draft = $this->buildScheduleDraft($data, $match, $resolved);
        $conflict = $this->applySimilarityDetector($ctx, $draft, $data, $reasons, $questions);
        $kind = $conflict?->kind;

        if ($reasons === []) {
            return new Decision(Decision::OUTCOME_SIMPAN_LANGSUNG, $draft, [], []);
        }

        return new Decision(
            Decision::OUTCOME_TANYA,
            $draft,
            $this->limitQuestions($questions),
            $reasons,
            null,
            $kind,
            $conflict,
        );
    }

    private function decideExpense(array $data, ParsedEntry $entry, ConversationContext $ctx): Decision
    {
        $reasons = [];
        $questions = [];
        $when = AiWhen::fromEntry($data);
        $rawClient = is_array($data['klien'] ?? null) ? $data['klien'] : [];
        $ref = AiClientRef::fromArray($rawClient);
        $match = $this->matcher->match($ref, new MatchContext($entry->placeholderNames, $entry->phone));

        $hasClientRef = trim((string) ($rawClient['placeholder'] ?? '')) !== ''
            || trim((string) ($rawClient['nama_mentah'] ?? '')) !== '';

        if ($hasClientRef) {
            $this->applyClientMatch($match, $ref, $reasons, $questions);
        }

        $nominalText = trim((string) (($data['nominal']['teks'] ?? null) ?? ''));
        $amount = null;

        if ($nominalText === '') {
            if ($this->addReason($reasons, self::REASON_NOMINAL_TIDAK_DISEBUT)) {
                $this->addQuestion($questions, $this->questions->nominalAsk());
            }
        } else {
            $nominal = $this->nominal->normalize($nominalText);
            $amount = $nominal->amount;

            foreach ($nominal->reasons as $reason) {
                if ($this->addReason($reasons, $reason)) {
                    $this->addQuestion(
                        $questions,
                        $this->questionForReason($reason, $data, null, $match, $ref, $amount),
                    );
                }
            }
        }

        $dateWib = $ctx->todayWib->setTimezone('Asia/Jakarta')->startOfDay();
        $resolved = null;

        if (trim((string) ($when->tanggalTeks ?? '')) !== '') {
            $resolved = $this->dates->resolve($when, $ctx);
            $dateWib = $resolved->tanggalWib;

            foreach ($resolved->ambiguities as $reason) {
                if (in_array($reason, self::EXPENSE_IGNORED_DATE_REASONS, true)) {
                    continue;
                }

                if ($this->addReason($reasons, $reason)) {
                    $this->addQuestion(
                        $questions,
                        $this->questionForReason($reason, $data, $resolved, $match, $ref, $amount),
                    );
                }
            }
        }

        foreach ($entry->conversationAmbiguities as $ambiguity) {
            $reason = (string) $ambiguity;

            if ($this->addReason($reasons, $reason)) {
                $this->addQuestion(
                    $questions,
                    $this->questionForReason($reason, $data, $resolved, $match, $ref, $amount),
                );
            }
        }

        if (! $ctx->hasHeader) {
            $index = $when->tanggalBubbleIndex ?? ($ctx->bubbleDatesWib !== [] ? array_key_first($ctx->bubbleDatesWib) : null);
            $role = $index !== null ? ($ctx->bubbleRoles[$index] ?? null) : null;

            if ($role === MessageBubble::ROLE_KLIEN) {
                if ($this->addReason($reasons, self::REASON_TANPA_HEADER)) {
                    $this->addQuestion($questions, $this->questions->generic(self::REASON_TANPA_HEADER));
                }
            }
        }

        $this->applyConfidence($data, $reasons, $questions, $resolved, $match, $ref, $amount);
        $this->applyOpenJobCheck($data, $match, $reasons, $questions);

        if ($entry->exceedsMaxEntries) {
            if ($this->addReason($reasons, self::REASON_TERLALU_BANYAK_ENTRI)) {
                $this->addQuestion($questions, $this->questions->generic(self::REASON_TERLALU_BANYAK_ENTRI));
            }
        }

        $draft = $this->buildExpenseDraft($data, $match, $amount, $dateWib);
        $conflict = $this->applySimilarityDetector($ctx, $draft, $data, $reasons, $questions);
        $kind = $conflict?->kind;

        if ($reasons === []) {
            return new Decision(Decision::OUTCOME_SIMPAN_LANGSUNG, $draft, [], []);
        }

        return new Decision(
            Decision::OUTCOME_TANYA,
            $draft,
            $this->limitQuestions($questions),
            $reasons,
            null,
            $kind,
            $conflict,
        );
    }

    /**
     * @param  list<string>  $reasons
     * @param  list<Question>  $questions
     */
    private function applyClientMatch(
        MatchResult $match,
        AiClientRef $ref,
        array &$reasons,
        array &$questions,
    ): void {
        if ($match->status === MatchResult::STATUS_COCOK) {
            return;
        }

        if ($match->status === MatchResult::STATUS_TIDAK_DIKENAL) {
            if ($this->addReason($reasons, self::REASON_KLIEN_TIDAK_DIKENAL)) {
                $this->addQuestion($questions, $this->questions->clientUnknown($ref->namaMentah ?? $ref->placeholder));
            }

            return;
        }

        if ($this->addReason($reasons, self::REASON_KLIEN_BANYAK)) {
            $this->addQuestion($questions, $this->questions->clientChoice($match));
        }
    }

    /**
     * @param  list<string>  $reasons
     * @param  list<Question>  $questions
     */
    private function applyConfidence(
        array $data,
        array &$reasons,
        array &$questions,
        ?ResolvedWhen $resolved,
        MatchResult $match,
        AiClientRef $ref,
        ?int $amount = null,
    ): void {
        $confidence = $data['keyakinan']['jenis'] ?? 1.0;

        if (! is_numeric($confidence) || (float) $confidence >= self::LOW_JENIS_CONFIDENCE) {
            return;
        }

        if ($this->addReason($reasons, self::REASON_JENIS_KEYAKINAN_RENDAH)) {
            $this->addQuestion(
                $questions,
                $this->questionForReason(
                    self::REASON_JENIS_KEYAKINAN_RENDAH,
                    $data,
                    $resolved,
                    $match,
                    $ref,
                    $amount,
                ),
            );
        }
    }

    /**
     * @param  list<string>  $reasons
     * @param  list<Question>  $questions
     */
    private function applyOpenJobCheck(
        array $data,
        MatchResult $match,
        array &$reasons,
        array &$questions,
    ): void {
        if ($match->clientId === null || ($data['pekerjaan'] ?? null) !== null) {
            return;
        }

        $types = DB::table('schedules')
            ->where('client_id', $match->clientId)
            ->whereNull('deleted_at')
            ->whereIn('status', ['terjadwal', 'tentatif', 'menunggu_konfirmasi', 'belum_sepakat'])
            ->distinct()
            ->pluck('job_type')
            ->filter(static fn (mixed $value): bool => is_string($value))
            ->values()
            ->all();

        if (count($types) <= 1) {
            return;
        }

        if ($this->addReason($reasons, self::REASON_PEKERJAAN_PERLU_DIPILIH)) {
            $this->addQuestion($questions, $this->questions->pekerjaanChoice($types));
        }
    }

    /**
     * @param  array<string, mixed>  $draft
     * @param  array<string, mixed>  $data
     * @param  list<string>  $reasons
     * @param  list<Question>  $questions
     */
    private function applySimilarityDetector(
        ConversationContext $ctx,
        array $draft,
        array $data,
        array &$reasons,
        array &$questions,
    ): ?ConflictDetection {
        if ($ctx->similarityDetector === null) {
            return null;
        }

        $conflict = $ctx->similarityDetector->detect($draft, $data, $ctx);

        if ($conflict === null) {
            return null;
        }

        if ($this->addReason($reasons, $conflict->reason)) {
            $this->addQuestion($questions, $this->questions->generic($conflict->reason));
        }

        return $conflict;
    }

    /**
     * @param  list<string>  $reasons
     */
    private function addReason(array &$reasons, string $reason): bool
    {
        if (in_array($reason, $reasons, true)) {
            return false;
        }

        $reasons[] = $reason;

        return true;
    }

    /**
     * @param  list<Question>  $questions
     */
    private function addQuestion(array &$questions, ?Question $question): void
    {
        if ($question !== null) {
            $questions[] = $question;
        }
    }

    private function questionForReason(
        string $reason,
        array $data,
        ?ResolvedWhen $resolved,
        MatchResult $match,
        AiClientRef $ref,
        ?int $amount,
    ): Question {
        $dateText = $resolved?->tanggalLengkapWib() ?? 'tanggal tersebut';

        return match ($reason) {
            self::REASON_KLIEN_TIDAK_DIKENAL => $this->questions->clientUnknown($ref->namaMentah ?? $ref->placeholder),
            self::REASON_KLIEN_BANYAK => $this->questions->clientChoice($match),
            'tanggal_lampau', 'hari_ini_disebut', 'acuan_waktu_tidak_jelas' => $this->questions->dateConfirm($dateText, $reason),
            'tanggal_tidak_dikenal' => $this->questions->dateAsk(),
            self::REASON_DATE_ORDER => $this->questions->dateOrder(),
            'jam_pagi_atau_malam' => $this->questions->timeChoice(),
            'di_luar_jam_kunjungan' => $this->questions->timeConfirm(),
            'batas_bukan_jam_janji', 'waktu_tidak_dikenal', 'penanda_salat_tidak_dikenal' => $this->questions->timeAsk(),
            'keterangan_kosong' => $this->questions->prayerKeterangan(),
            self::REASON_NOMINAL_TIDAK_DISEBUT => $this->questions->nominalAsk(),
            self::REASON_JENIS_KEYAKINAN_RENDAH => $this->questions->jenisConfirm((string) ($data['jenis'] ?? 'entri')),
            self::REASON_TERLALU_BANYAK_ENTRI, self::REASON_BENTROK => $this->questions->generic($reason),
            self::REASON_TANPA_HEADER => $resolved !== null
                ? $this->questions->scheduleConfirmation($resolved)
                : $this->questions->generic(self::REASON_TANPA_HEADER),
            default => in_array($reason, self::NOMINAL_CONFIRM_REASONS, true)
                ? $this->questions->nominalConfirm($amount, $reason)
                : (str_starts_with($reason, 'nominal_') || in_array($reason, ['kosong', 'tidak_terurai', 'ambigu', 'pecahan', 'negatif', 'nol', 'terlalu_besar'], true)
                    ? $this->questions->nominalAsk()
                    : $this->questions->generic($reason)),
        };
    }

    /**
     * @param  list<Question>  $questions
     * @return list<Question>
     */
    private function limitQuestions(array $questions): array
    {
        if ($questions === []) {
            return [];
        }

        $indexed = [];

        foreach ($questions as $index => $question) {
            $indexed[] = ['index' => $index, 'question' => $question];
        }

        usort($indexed, static function (array $a, array $b): int {
            return [$a['question']->priority, $a['index']] <=> [$b['question']->priority, $b['index']];
        });

        return array_map(
            static fn (array $item): Question => $item['question'],
            array_slice($indexed, 0, 3),
        );
    }

    /**
     * @param  list<array<string, mixed>>  $entries
     * @return list<array<string, mixed>>
     */
    private function dedupeEntries(array $entries): array
    {
        $seen = [];
        $unique = [];

        foreach ($entries as $entry) {
            $copy = $entry;
            unset($copy['keyakinan']);
            $key = json_encode($copy, JSON_THROW_ON_ERROR);

            if (isset($seen[$key])) {
                continue;
            }

            $seen[$key] = true;
            $unique[] = $entry;
        }

        return $unique;
    }

    /**
     * @param  list<array<string, mixed>>  $entries
     */
    private function multipleEntriesDecision(array $entries, ParsedEntry $parsed): Decision
    {
        $reasons = [self::REASON_LEBIH_DARI_SATU_ENTRI];

        if ($parsed->exceedsMaxEntries) {
            $reasons[] = self::REASON_TERLALU_BANYAK_ENTRI;
        }

        $questions = [$this->questions->entryChoice($entries)];

        if ($parsed->exceedsMaxEntries) {
            $questions[] = $this->questions->generic(self::REASON_TERLALU_BANYAK_ENTRI);
        }

        return new Decision(
            Decision::OUTCOME_TANYA,
            null,
            $this->limitQuestions($questions),
            $reasons,
            null,
        );
    }

    private function hasTimeExpression(array $data): bool
    {
        $waktu = is_array($data['waktu'] ?? null) ? $data['waktu'] : [];

        return trim((string) ($waktu['teks'] ?? '')) !== ''
            || trim((string) ($waktu['penanda_salat'] ?? '')) !== '';
    }

    /**
     * @return array<string, mixed>
     */
    private function buildScheduleDraft(array $data, MatchResult $match, ResolvedWhen $resolved): array
    {
        return [
            'jenis' => 'jadwal',
            'client_id' => $match->clientId,
            'contact_id' => $match->contactId,
            'job_type' => is_string($data['pekerjaan'] ?? null) ? $data['pekerjaan'] : 'lainnya',
            'starts_at' => $resolved->startsAt?->format('Y-m-d H:i:s'),
            'window_end' => $resolved->windowEnd?->format('Y-m-d H:i:s'),
            'duration_min' => $resolved->durationMin,
            'time_exact' => $resolved->timeExact,
            'tentative' => $resolved->tentative,
            'status' => $resolved->tentative ? 'tentatif' : 'terjadwal',
            'location' => $data['lokasi'] ?? null,
            'problem' => $data['masalah'] ?? null,
            'tanggal_wib' => $resolved->tanggalWib->format('Y-m-d'),
            'tanggal_lengkap_wib' => $resolved->tanggalLengkapWib(),
            'catatan' => $data['catatan'] ?? null,
            'keyakinan' => $data['keyakinan'] ?? [],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function buildExpenseDraft(
        array $data,
        MatchResult $match,
        ?int $amount,
        CarbonImmutable $dateWib,
    ): array {
        return [
            'jenis' => 'pengeluaran',
            'client_id' => $match->clientId,
            'contact_id' => $match->contactId,
            'amount' => $amount,
            'nominal_teks' => $data['nominal']['teks'] ?? null,
            'category' => is_string($data['kategori'] ?? null) ? $data['kategori'] : 'lain-lain',
            'item_name' => $data['nama_barang'] ?? null,
            'supplier' => $data['pemasok'] ?? null,
            'payment_status' => $data['status_bayar'] ?? null,
            'job_type' => $data['pekerjaan'] ?? null,
            'tanggal_wib' => $dateWib->format('Y-m-d'),
            'catatan' => $data['catatan'] ?? null,
            'keyakinan' => $data['keyakinan'] ?? [],
        ];
    }
}
