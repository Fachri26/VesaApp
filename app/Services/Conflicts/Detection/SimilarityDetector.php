<?php

namespace App\Services\Conflicts\Detection;

use App\Enums\EntryType;
use App\Services\Audit\EntryVersionService;
use App\Services\Parser\Decision\ConflictDetection;
use App\Services\Parser\Decision\SimilarityDetector as SimilarityDetectorContract;
use App\Services\Parser\Time\ConversationContext;
use App\Services\Settings\Settings;
use App\Support\Wib;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

final class SimilarityDetector implements SimilarityDetectorContract
{
    public function __construct(
        private readonly EntryVersionService $versions,
    ) {}

    /**
     * @param  array<string, mixed>  $entryDraft
     * @param  array<string, mixed>  $entry
     */
    public function detect(array $entryDraft, array $entry, ConversationContext $ctx): ?ConflictDetection
    {
        $jenis = $entryDraft['jenis'] ?? null;

        if ($jenis === 'jadwal') {
            return $this->detectSchedule($entryDraft, $ctx);
        }

        if ($jenis === 'pengeluaran') {
            return $this->detectExpense($entryDraft, $ctx);
        }

        return null;
    }

    /**
     * @param  array<string, mixed>  $draft
     */
    private function detectSchedule(array $draft, ConversationContext $ctx): ?ConflictDetection
    {
        $clientId = $draft['client_id'] ?? null;

        if (! is_numeric($clientId) || (int) $clientId <= 0) {
            return null;
        }

        $tanggalWib = $this->dateWib($draft);

        if ($tanggalWib === null) {
            return null;
        }

        $start = CarbonImmutable::parse($tanggalWib, 'Asia/Jakarta')->startOfDay()->utc();
        $end = $start->addDay();

        $rows = DB::table('schedules')
            ->where('client_id', (int) $clientId)
            ->whereNull('deleted_at')
            ->whereNotIn('status', ['dibatalkan', 'belum_sepakat'])
            ->whereNotNull('starts_at')
            ->where('starts_at', '>=', $start->format('Y-m-d H:i:sP'))
            ->where('starts_at', '<', $end->format('Y-m-d H:i:sP'))
            ->orderByDesc('id')
            ->get([
                'id',
                'code',
                'client_id',
                'contact_id',
                'job_type',
                'starts_at',
                'window_end',
                'duration_min',
                'time_exact',
                'location',
                'problem',
                'status',
                'parse_result_id',
            ])->filter(fn (object $row): bool => ! $this->isSameContentHash($ctx, $row->parse_result_id))->values();

        if ($rows->isEmpty()) {
            return null;
        }

        $candidate = $rows->first();
        $otherCodes = $rows->slice(1)->pluck('code')->map('strval')->values()->all();
        $old = $this->scheduleSnapshot($candidate);
        $kind = $this->versions->wasManuallyEdited(EntryType::Schedule, (int) $candidate->id) ? 'K2' : 'K1';

        return new ConflictDetection(
            kind: $kind,
            reason: 'bentrok',
            entryType: EntryType::Schedule->value,
            candidateId: (int) $candidate->id,
            proposed: [
                'jenis' => 'jadwal',
                'entry_type' => EntryType::Schedule->value,
                'candidate_id' => (int) $candidate->id,
                'candidate_code' => (string) $candidate->code,
                'other_codes' => $otherCodes,
                'old' => $old,
                'new' => $draft,
            ],
        );
    }

    /**
     * @param  array<string, mixed>  $draft
     */
    private function detectExpense(array $draft, ConversationContext $ctx): ?ConflictDetection
    {
        $amount = $draft['amount'] ?? null;

        if (! is_int($amount) || $amount <= 0) {
            return null;
        }

        $tanggal = $this->dateWib($draft);

        if ($tanggal === null) {
            return null;
        }

        $itemName = is_string($draft['item_name'] ?? null) ? $this->normalizeItem($draft['item_name']) : '';
        $columns = [
            'id',
            'code',
            'category_id',
            'client_id',
            'schedule_id',
            'amount',
            'spent_on',
            'item_name',
            'supplier',
            'notes',
            'paid_on',
            'status',
            'parse_result_id',
        ];

        if ($itemName !== '') {
            $threshold = $this->itemSimilarityThreshold();
            $rows = DB::table('expenses')
                ->where('amount', $amount)
                ->whereDate('spent_on', $tanggal)
                ->whereNull('deleted_at')
                ->orderByDesc('id')
                ->get($columns);

            $matches = $rows->filter(function (object $row) use ($itemName, $threshold, $ctx): bool {
                if ($this->isSameContentHash($ctx, $row->parse_result_id)) {
                    return false;
                }

                $other = is_string($row->item_name) ? $this->normalizeItem($row->item_name) : '';

                if ($other === '') {
                    return false;
                }

                return $this->similarity($itemName, $other) >= $threshold;
            })->values();

            if ($matches->isNotEmpty()) {
                $candidate = $matches->first();
                $otherCodes = $matches->slice(1)->pluck('code')->map('strval')->values()->all();
                $old = $this->expenseSnapshot($candidate);
                $kind = $this->versions->wasManuallyEdited(EntryType::Expense, (int) $candidate->id) ? 'K2' : 'K1';

                return new ConflictDetection(
                    kind: $kind,
                    reason: 'bentrok',
                    entryType: EntryType::Expense->value,
                    candidateId: (int) $candidate->id,
                    proposed: [
                        'jenis' => 'pengeluaran',
                        'entry_type' => EntryType::Expense->value,
                        'candidate_id' => (int) $candidate->id,
                        'candidate_code' => (string) $candidate->code,
                        'other_codes' => $otherCodes,
                        'old' => $old,
                        'new' => $draft,
                    ],
                );
            }
        }

        return $this->detectExpenseDuplicate($draft, $tanggal, $amount, $columns, $ctx);
    }

    /**
     * @param  array<string, mixed>  $draft
     * @param  list<string>  $columns
     */
    private function detectExpenseDuplicate(
        array $draft,
        string $tanggal,
        int $amount,
        array $columns,
        ConversationContext $ctx,
    ): ?ConflictDetection {
        $categoryId = $this->resolveCategoryId($draft['category'] ?? null);

        if ($categoryId === null) {
            return null;
        }

        $windowDays = $this->k6WindowDays();
        $baseDate = CarbonImmutable::parse($tanggal, 'Asia/Jakarta');
        $from = $baseDate->subDays($windowDays)->toDateString();
        $to = $baseDate->addDays($windowDays)->toDateString();

        $matches = DB::table('expenses')
            ->where('amount', $amount)
            ->where('category_id', $categoryId)
            ->whereNull('deleted_at')
            ->whereBetween('spent_on', [$from, $to])
            ->orderByDesc('id')
            ->get($columns)
            ->filter(fn (object $row): bool => ! $this->isSameContentHash($ctx, $row->parse_result_id))
            ->values();

        if ($matches->isEmpty()) {
            return null;
        }

        $candidate = $matches->first();
        $otherCodes = $matches->slice(1)->pluck('code')->map('strval')->values()->all();

        return new ConflictDetection(
            kind: 'K6',
            reason: 'bentrok',
            entryType: EntryType::Expense->value,
            candidateId: (int) $candidate->id,
            proposed: [
                'jenis' => 'pengeluaran',
                'entry_type' => EntryType::Expense->value,
                'candidate_id' => (int) $candidate->id,
                'candidate_code' => (string) $candidate->code,
                'other_codes' => $otherCodes,
                'window_days' => $windowDays,
                'old' => $this->expenseSnapshot($candidate),
                'new' => $draft,
            ],
        );
    }

    private function resolveCategoryId(mixed $value): ?int
    {
        $requested = mb_strtolower(trim((string) ($value ?? '')));
        $aliases = ['material' => 'material instalasi'];
        $target = $aliases[$requested] ?? $requested;
        $categories = DB::table('expense_categories')->where('is_active', true)->get(['id', 'name']);
        $byName = [];

        foreach ($categories as $category) {
            $byName[mb_strtolower(trim((string) $category->name))] = (int) $category->id;
        }

        return $byName[$target] ?? $byName['lain-lain'] ?? null;
    }

    private function k6WindowDays(): int
    {
        $criteria = Settings::get('conflict.criteria.K6');

        if (! is_array($criteria) || ! isset($criteria['window_days']) || ! is_int($criteria['window_days'])) {
            return 1;
        }

        return max(0, (int) $criteria['window_days']);
    }

    private function isSameContentHash(ConversationContext $ctx, mixed $parseResultId): bool
    {
        $current = $ctx->messageContentHash;

        if (! is_string($current) || $current === '' || ! is_numeric($parseResultId)) {
            return false;
        }

        $hash = DB::table('parse_results')
            ->join('pesan_masuk', 'pesan_masuk.id', '=', 'parse_results.message_id')
            ->where('parse_results.id', (int) $parseResultId)
            ->value('pesan_masuk.content_hash');

        return is_string($hash) && $hash !== '' && $hash === $current;
    }

    /**
     * @param  array<string, mixed>  $draft
     */
    private function dateWib(array $draft): ?string
    {
        $tanggal = $draft['tanggal_wib'] ?? null;

        if (is_string($tanggal) && preg_match('/^\d{4}-\d{2}-\d{2}$/', $tanggal) === 1) {
            return $tanggal;
        }

        $startsAt = $draft['starts_at'] ?? null;

        if (! is_string($startsAt) || trim($startsAt) === '') {
            return null;
        }

        return Wib::fromUtc(CarbonImmutable::parse($startsAt, 'UTC'))->toDateString();
    }

    /**
     * @return array<string, mixed>
     */
    private function scheduleSnapshot(object $row): array
    {
        return [
            'client_id' => $row->client_id !== null ? (int) $row->client_id : null,
            'contact_id' => $row->contact_id !== null ? (int) $row->contact_id : null,
            'job_type' => (string) $row->job_type,
            'starts_at' => $row->starts_at,
            'window_end' => $row->window_end,
            'duration_min' => (int) $row->duration_min,
            'time_exact' => (bool) $row->time_exact,
            'location' => $row->location,
            'problem' => $row->problem,
            'status' => (string) $row->status,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function expenseSnapshot(object $row): array
    {
        return [
            'category_id' => $row->category_id !== null ? (int) $row->category_id : null,
            'client_id' => $row->client_id !== null ? (int) $row->client_id : null,
            'schedule_id' => $row->schedule_id !== null ? (int) $row->schedule_id : null,
            'amount' => (int) $row->amount,
            'spent_on' => (string) $row->spent_on,
            'item_name' => $row->item_name,
            'supplier' => $row->supplier,
            'notes' => $row->notes,
            'paid_on' => $row->paid_on,
            'status' => (string) $row->status,
        ];
    }

    private function normalizeItem(string $value): string
    {
        $lower = mb_strtolower(trim($value));
        $withoutPunctuation = preg_replace('/[^\p{L}\p{N}\s]+/u', ' ', $lower) ?? $lower;
        $collapsed = preg_replace('/\s+/u', ' ', $withoutPunctuation) ?? $withoutPunctuation;

        return trim($collapsed);
    }

    private function similarity(string $a, string $b): float
    {
        if ($a === '' || $b === '') {
            return 0.0;
        }

        if ($a === $b) {
            return 1.0;
        }

        similar_text($a, $b, $percent);

        return $percent / 100;
    }

    private function itemSimilarityThreshold(): float
    {
        $criteria = Settings::get('conflict.criteria.K1');

        if (! is_array($criteria) || ! isset($criteria['item_similarity']) || ! is_numeric($criteria['item_similarity'])) {
            return 0.8;
        }

        return max(0.0, min(1.0, (float) $criteria['item_similarity']));
    }
}
