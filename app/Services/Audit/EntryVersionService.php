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
}
