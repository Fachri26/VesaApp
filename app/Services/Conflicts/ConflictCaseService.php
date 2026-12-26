<?php

namespace App\Services\Conflicts;

use App\Enums\ConflictKind;
use App\Enums\EntryType;
use App\Exceptions\Conflicts\ConflictAlreadyResolvedException;
use App\Models\ConflictCase;
use App\Models\User;
use App\Services\Audit\AuditLogger;
use App\Services\Settings\Settings;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

class ConflictCaseService
{
    public function __construct(
        private readonly ConflictRegistry $registry,
        private readonly AuditLogger $audit,
    ) {}

    /**
     * @param  array<string, mixed>  $proposed
     */
    public function open(
        ConflictKind|string $kind,
        EntryType|string $entryType,
        ?int $entryId,
        array $proposed = [],
        ?int $parseResultId = null,
        string $actor = 'system',
    ): ConflictCase {
        $conflictKind = $kind instanceof ConflictKind ? $kind : ConflictKind::tryFrom($kind);

        if ($conflictKind === null) {
            throw new InvalidArgumentException('Jenis kasus bentrok tidak dikenal.');
        }

        if (! $conflictKind->hasOptions()) {
            throw new InvalidArgumentException("Jenis kasus {$conflictKind->value} adalah aturan tetap dan tidak dapat dibuka sebagai kasus beropsi.");
        }

        $entryTypeValue = $entryType instanceof EntryType ? $entryType->value : EntryType::tryFrom($entryType)?->value;

        if ($entryTypeValue === null) {
            throw new InvalidArgumentException('Jenis entri tidak dikenal.');
        }

        return DB::transaction(function () use ($conflictKind, $entryTypeValue, $entryId, $proposed, $parseResultId, $actor): ConflictCase {
            DB::statement("SET LOCAL TIME ZONE 'UTC'");

            $case = ConflictCase::query()->create([
                'kind' => $conflictKind,
                'entry_type' => $entryTypeValue,
                'entry_id' => $entryId,
                'chosen_option' => null,
                'resolved_by' => null,
                'resolved_by_telegram_id' => null,
                'parse_result_id' => $parseResultId,
                'proposed' => $proposed,
                'created_at' => now('UTC'),
                'resolved_at' => null,
            ]);

            $this->audit->log(
                $actor,
                'conflict_opened',
                [
                    'kind' => $conflictKind->value,
                    'entry_type' => $entryTypeValue,
                    'entry_id' => $entryId,
                    'proposed' => $proposed,
                ],
                $entryTypeValue,
                $entryId,
            );

            return $case;
        });
    }

    public function resolve(
        int $caseId,
        string $option,
        User|string $actor,
        ?string $note = null,
    ): ConflictCase {
        $actorName = $actor instanceof User ? (string) $actor->email : $actor;
        $actorId = $actor instanceof User ? (int) $actor->id : null;
        $actorTelegramId = $actor instanceof User ? null : $this->telegramIdFromActor($actor);

        return DB::transaction(function () use ($caseId, $option, $actorName, $actorId, $actorTelegramId, $note): ConflictCase {
            DB::statement("SET LOCAL TIME ZONE 'UTC'");

            /** @var ConflictCase|null $case */
            $case = ConflictCase::query()->whereKey($caseId)->lockForUpdate()->first();

            if (! $case instanceof ConflictCase) {
                throw new InvalidArgumentException('Kasus bentrok tidak ditemukan.');
            }

            if ($case->resolved_at !== null) {
                throw new ConflictAlreadyResolvedException;
            }

            $handler = $this->registry->forKind($case->kind);

            if ($handler === null) {
                throw new InvalidArgumentException('Opsi belum tersedia untuk jenis kasus ini.');
            }

            $options = $handler->options();

            if ($options === []) {
                throw new InvalidArgumentException('Opsi belum tersedia untuk jenis kasus ini.');
            }

            if (! array_key_exists($option, $options)) {
                throw new InvalidArgumentException('Opsi tidak dikenal untuk jenis kasus ini.');
            }

            $handler->apply($case, $option, $actorName);

            $resolvedAt = now('UTC');
            $case->chosen_option = $option;
            $case->resolved_by = $actorId;
            $case->resolved_by_telegram_id = $actorTelegramId;
            $case->resolved_at = $resolvedAt;
            $case->save();

            $changes = [
                'kind' => $case->kind->value,
                'chosen_option' => $option,
                'entry_type' => $case->entry_type->value,
                'entry_id' => $case->entry_id,
                'entry' => [
                    'type' => $case->entry_type->value,
                    'id' => $case->entry_id,
                ],
            ];

            if ($note !== null && trim($note) !== '') {
                $changes['note'] = trim($note);
            }

            $this->audit->log(
                $actorName,
                'conflict_resolved',
                $changes,
                $case->entry_type->value,
                $case->entry_id,
            );

            return $case->refresh();
        });
    }

    /**
     * Kasus terbuka beserta opsi handler dan opsi default dari pengaturan saat ini.
     *
     * @return Collection<int, ConflictCase>
     */
    public function openCases(): Collection
    {
        return ConflictCase::query()
            ->whereNull('resolved_at')
            ->orderBy('created_at')
            ->orderBy('id')
            ->get()
            ->each(function (ConflictCase $case): void {
                $case->setAttribute('options', $this->options($case->kind));
                $case->setAttribute('default_option', $this->defaultOption($case->kind));
                $case->syncOriginalAttributes(['options', 'default_option']);
            });
    }

    /**
     * @return Collection<int, ConflictCase>
     */
    public function forEntry(EntryType|string $entryType, int $entryId, bool $openOnly = false): Collection
    {
        $entryTypeValue = $entryType instanceof EntryType ? $entryType->value : $entryType;

        return ConflictCase::query()
            ->where('entry_type', $entryTypeValue)
            ->where('entry_id', $entryId)
            ->when($openOnly, fn ($query) => $query->whereNull('resolved_at'))
            ->orderByDesc('created_at')
            ->orderByDesc('id')
            ->get();
    }

    /**
     * @return array<string, string>
     */
    public function options(ConflictKind|string $kind): array
    {
        return $this->registry->options($kind);
    }

    public function defaultOption(ConflictKind|string $kind): ?string
    {
        $key = $kind instanceof ConflictKind ? $kind->value : $kind;

        if (! $this->isKnownChoiceKind($key)) {
            return null;
        }

        return (string) Settings::get("conflict.{$key}");
    }

    private function isKnownChoiceKind(string $kind): bool
    {
        $enum = ConflictKind::tryFrom($kind);

        return $enum !== null && $enum->hasOptions();
    }

    private function telegramIdFromActor(string $actor): ?int
    {
        $trimmed = trim($actor);

        if ($trimmed === '' || preg_match('/^\d+$/', $trimmed) !== 1) {
            return null;
        }

        $value = (int) $trimmed;

        return $value > 0 ? $value : null;
    }
}
