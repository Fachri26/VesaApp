<?php

namespace App\Services\Audit;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Facades\DB;

class EntryWriter
{
    public function __construct(
        private readonly AuditLogger $audit,
        private readonly EntryVersionService $versions,
    ) {}

    /**
     * @param  array<string, mixed>  $changes
     */
    public function update(
        Model $entry,
        int $expectedVersion,
        array $changes,
        string $actor,
        string $source,
        ?int $parseResultId = null,
    ): Model {
        if (! in_array($source, EntryVersionService::SOURCES, true)) {
            throw new \InvalidArgumentException("Sumber versi entri tidak dikenal: {$source}.");
        }

        return DB::transaction(function () use ($entry, $expectedVersion, $changes, $actor, $source, $parseResultId): Model {
            DB::statement("SET LOCAL TIME ZONE 'UTC'");
            $modelClass = $entry::class;
            $query = in_array(SoftDeletes::class, class_uses_recursive($modelClass), true)
                ? $modelClass::withTrashed()
                : $modelClass::query();
            $locked = $query
                ->whereKey($entry->getKey())
                ->lockForUpdate()
                ->first();

            if (! $locked instanceof Model) {
                throw new VersionMismatchException('Entri tidak ditemukan.', null, null);
            }

            $currentVersion = (int) $locked->getAttribute('version');

            if ($currentVersion !== $expectedVersion) {
                throw new VersionMismatchException(
                    'Versi entri sudah berubah.',
                    $locked->attributesToArray(),
                    $currentVersion,
                );
            }

            $before = $locked->attributesToArray();

            unset($changes['version']);

            $locked->fill($changes);

            $after = $locked->attributesToArray();
            $diff = $this->diff($before, $after);

            if ($diff === []) {
                return $locked;
            }

            $newVersion = $expectedVersion + 1;
            $locked->setAttribute('version', $newVersion);
            $locked->save();

            $snapshot = $locked->attributesToArray();
            $entryType = $this->versions->entryTypeFor($locked);

            $this->versions->record($locked, $newVersion, $source, $parseResultId, $snapshot);
            $this->audit->log(
                $actor,
                "{$entryType}.updated",
                $diff,
                $entryType,
                (int) $locked->getKey(),
            );

            return $locked;
        });
    }

    public function create(
        Model $entry,
        string $actor,
        string $source = 'bot',
        ?int $parseResultId = null,
    ): Model {
        if (! in_array($source, EntryVersionService::SOURCES, true)) {
            throw new \InvalidArgumentException("Sumber versi entri tidak dikenal: {$source}.");
        }

        return DB::transaction(function () use ($entry, $actor, $source, $parseResultId): Model {
            DB::statement("SET LOCAL TIME ZONE 'UTC'");
            $entry->setAttribute('version', 1);
            $entry->save();

            $snapshot = $entry->attributesToArray();
            $entryType = $this->versions->entryTypeFor($entry);

            $this->versions->record($entry, 1, $source, $parseResultId, $snapshot);
            $this->audit->log(
                $actor,
                "{$entryType}.created",
                $this->diff([], $snapshot),
                $entryType,
                (int) $entry->getKey(),
            );

            return $entry;
        });
    }

    /**
     * @param  array<string, mixed>  $before
     * @param  array<string, mixed>  $after
     * @return array<string, array{from: mixed, to: mixed}>
     */
    private function diff(array $before, array $after): array
    {
        $diff = [];

        foreach ($after as $field => $value) {
            $from = $before[$field] ?? null;

            if ($from !== $value || ! array_key_exists($field, $before)) {
                $diff[$field] = [
                    'from' => $from,
                    'to' => $value,
                ];
            }
        }

        return $diff;
    }
}
