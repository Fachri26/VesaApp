<?php

namespace App\Services\Audit;

use App\Enums\EntryType;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

class EntryVersionService
{
    /**
     * @var list<string>
     */
    public const SOURCES = ['bot', 'replay', 'admin', 'system'];

    public function entryTypeFor(Model $entry): string
    {
        if (method_exists($entry, 'entryType')) {
            return (string) $entry->entryType();
        }

        return strtolower(class_basename($entry));
    }

    /**
     * @return array<string, mixed>
     */
    public function snapshot(Model $entry): array
    {
        return $entry->attributesToArray();
    }

    /**
     * @param  array<string, mixed>  $data
     */
    public function record(
        Model $entry,
        int $version,
        string $source,
        ?int $parseResultId = null,
        ?array $data = null,
    ): void {
        if (! in_array($source, self::SOURCES, true)) {
            throw new InvalidArgumentException("Sumber versi entri tidak dikenal: {$source}.");
        }

        if ($version < 1) {
            throw new InvalidArgumentException('Versi entri minimal 1.');
        }

        DB::table('entry_versions')->insert([
            'entry_type' => $this->entryTypeFor($entry),
            'entry_id' => (int) $entry->getKey(),
            'version' => $version,
            'parse_result_id' => $parseResultId,
            'data' => json_encode($data ?? $this->snapshot($entry), JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE),
            'source' => $source,
            'created_at' => now('UTC'),
        ]);
    }

    public function wasManuallyEdited(EntryType $type, int $id): bool
    {
        return DB::table('entry_versions')
            ->where('entry_type', $type->value)
            ->where('entry_id', $id)
            ->where('source', 'admin')
            ->exists();
    }

    /**
     * Kolom yang muncul dalam diff salah satu versi dengan source admin.
     *
     * @return list<string>
     */
    public function manuallyEditedColumns(EntryType $type, int $id): array
    {
        $versions = DB::table('entry_versions')
            ->where('entry_type', $type->value)
            ->where('entry_id', $id)
            ->orderBy('version')
            ->get(['version', 'data', 'source']);

        $columns = [];
        $previous = [];

        foreach ($versions as $row) {
            $data = $this->decodeData($row->data);

            if ((string) $row->source === 'admin') {
                foreach ($data as $key => $value) {
                    if (! is_string($key) || $this->isMetadataColumn($key)) {
                        continue;
                    }

                    $before = $previous[$key] ?? null;

                    if (! array_key_exists($key, $previous) || $before !== $value) {
                        $columns[$key] = true;
                    }
                }
            }

            $previous = $data;
        }

        return array_keys($columns);
    }

    /**
     * @return array<string, mixed>
     */
    public function latestSnapshot(EntryType $type, int $id): ?array
    {
        $raw = DB::table('entry_versions')
            ->where('entry_type', $type->value)
            ->where('entry_id', $id)
            ->orderByDesc('version')
            ->value('data');

        if ($raw === null) {
            return null;
        }

        return $this->decodeData($raw);
    }

    /**
     * @return array<string, mixed>
     */
    private function decodeData(mixed $raw): array
    {
        if (is_array($raw)) {
            return $raw;
        }

        if (! is_string($raw) || trim($raw) === '') {
            return [];
        }

        $decoded = json_decode($raw, true);

        return is_array($decoded) ? $decoded : [];
    }

    private function isMetadataColumn(string $column): bool
    {
        return in_array($column, [
            'id',
            'code',
            'created_at',
            'updated_at',
            'version',
            'parse_result_id',
            'deleted_at',
        ], true);
    }
}
