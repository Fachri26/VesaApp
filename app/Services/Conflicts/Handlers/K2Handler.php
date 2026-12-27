<?php

namespace App\Services\Conflicts\Handlers;

use App\Enums\ConflictKind;
use App\Enums\EntryType;
use App\Models\ConflictCase;
use App\Models\Expense;
use App\Models\Schedule;
use App\Services\Audit\EntryWriter;
use App\Services\Audit\VersionMismatchException;
use App\Services\Conflicts\ConflictHandler;
use App\Services\Replay\ReplayDraftMapper;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

class K2Handler implements ConflictHandler
{
    public function __construct(
        private readonly EntryWriter $entries,
        private readonly ReplayDraftMapper $mapper,
    ) {}

    public function kind(): string
    {
        return ConflictKind::K2->value;
    }

    /**
     * @return array<string, string>
     */
    public function options(): array
    {
        return [
            'A' => 'Tampilkan perbandingan dan tunggu keputusan admin',
            'B' => 'Pertahankan hasil manual, buang hasil baru',
            'C' => 'Terapkan hasil baru dan timpa dengan audit',
            'D' => 'Gabung per kolom: pertahankan kolom yang pernah diedit manual',
        ];
    }

    public function defaultOption(): string
    {
        return 'A';
    }

    public function apply(ConflictCase $case, string $option, string $actor): void
    {
        if (! in_array($option, ['A', 'B', 'C', 'D'], true)) {
            throw new InvalidArgumentException('Opsi tidak dikenal untuk kasus K2.');
        }

        $proposed = is_array($case->proposed) ? $case->proposed : [];
        $entryType = $case->entry_type;

        if (! in_array($entryType, [EntryType::Schedule, EntryType::Expense], true)) {
            throw new InvalidArgumentException('Jenis entri pada kasus K2 tidak dikenal.');
        }

        $entryId = (int) ($proposed['candidate_id'] ?? $case->entry_id ?? 0);

        if ($entryId < 1) {
            throw new InvalidArgumentException('Entri pada kasus K2 tidak ditemukan.');
        }

        $parseResultId = $case->parse_result_id !== null
            ? (int) $case->parse_result_id
            : (isset($proposed['parse_result_id']) ? (int) $proposed['parse_result_id'] : null);

        if ($option === 'A') {
            $proposed['result_action'] = 'tampilkan';
            $proposed['result_entry_id'] = $entryId;
            $case->proposed = $proposed;

            return;
        }

        if ($option === 'B') {
            $proposed['result_action'] = 'pertahankan_manual';
            $proposed['result_entry_id'] = $entryId;
            $case->proposed = $proposed;
            $this->markReplay($parseResultId, [
                'action' => 'discarded',
                'entry_type' => $entryType->value,
                'entry_id' => $entryId,
            ], true);
            Cache::forget('replay:active:'.$entryType->value.':'.$entryId);

            return;
        }

        $entry = $this->findEntry($entryType, $entryId);

        if ($entry === null || $entry->trashed()) {
            throw new InvalidArgumentException('Entri pada kasus K2 tidak ditemukan.');
        }

        $expectedVersion = isset($proposed['entry_version'])
            ? (int) $proposed['entry_version']
            : (int) $entry->getAttribute('version');

        if ((int) $entry->getAttribute('version') !== $expectedVersion) {
            throw new InvalidArgumentException('versi entri sudah berubah; ulangi pratinjau');
        }

        $draft = is_array($proposed['new'] ?? null) ? $proposed['new'] : [];
        $changes = is_array($proposed['changes'] ?? null) ? $proposed['changes'] : [];

        if ($changes === [] && $draft !== []) {
            $changes = $this->mapper->changes($entryType, $draft, $entry);
        }

        if ($option === 'D') {
            $manualColumns = is_array($proposed['manually_edited_columns'] ?? null)
                ? array_values(array_map('strval', $proposed['manually_edited_columns']))
                : [];
            $changes = array_filter(
                $changes,
                static fn (mixed $value, string|int $column): bool => is_string($column)
                    && ! in_array($column, $manualColumns, true),
                ARRAY_FILTER_USE_BOTH,
            );
        }

        try {
            $updated = $this->entries->update(
                $entry,
                $expectedVersion,
                $changes,
                $actor,
                'replay',
                $parseResultId,
            );
        } catch (VersionMismatchException $exception) {
            throw new InvalidArgumentException('versi entri sudah berubah; ulangi pratinjau', 0, $exception);
        }

        $newVersion = (int) $updated->getAttribute('version');
        $noChange = $newVersion === $expectedVersion;
        $proposed['result_action'] = $option === 'D' ? 'gabung' : 'timpa';
        $proposed['result_entry_id'] = (int) $updated->getKey();
        $proposed['result_code'] = (string) $updated->getAttribute('code');
        $proposed['result_version'] = $newVersion;
        $proposed['result_message'] = $noChange ? 'tidak ada perubahan' : null;
        $case->proposed = $proposed;

        $this->markReplay($parseResultId, [
            'action' => $option === 'D' ? 'merged' : 'overwritten',
            'entry_type' => $entryType->value,
            'entry_id' => (int) $updated->getKey(),
            'entry_code' => (string) $updated->getAttribute('code'),
            'version' => $newVersion,
            'no_change' => $noChange,
        ], false);
        Cache::forget('replay:active:'.$entryType->value.':'.$entryId);
    }

    private function findEntry(EntryType $type, int $id): ?Model
    {
        return match ($type) {
            EntryType::Schedule => Schedule::withTrashed()->find($id),
            EntryType::Expense => Expense::withTrashed()->find($id),
            default => null,
        };
    }

    /**
     * @param  array<string, mixed>  $info
     */
    private function markReplay(?int $parseResultId, array $info, bool $discard): void
    {
        if ($parseResultId === null || $parseResultId < 1) {
            return;
        }

        $row = DB::table('parse_results')->where('id', $parseResultId)->first(['result']);

        if ($row === null) {
            return;
        }

        $result = is_string($row->result) ? json_decode($row->result, true) : $row->result;

        if (! is_array($result) || ! is_array($result['_replay'] ?? null)) {
            return;
        }

        $now = CarbonImmutable::now('UTC')->toIso8601String();

        if ($discard) {
            $result['_replay']['cancelled_at'] = $now;
        } else {
            $result['_replay']['applied_at'] = $now;
            $result['_replay']['applied_result'] = $info;
        }

        DB::table('parse_results')
            ->where('id', $parseResultId)
            ->update(['result' => json_encode($result, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE)]);
    }
}
