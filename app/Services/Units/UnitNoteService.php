<?php

namespace App\Services\Units;

use App\Models\Unit;
use App\Models\UnitNote;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

class UnitNoteService
{
    public function addNote(Unit $unit, string $body, bool $clientVisible, string $author): UnitNote
    {
        $length = mb_strlen($body);

        if ($length < 1 || $length > 2000) {
            throw new InvalidArgumentException('Catatan unit harus 1-2000 karakter.');
        }

        return DB::transaction(function () use ($unit, $body, $clientVisible, $author): UnitNote {
            DB::statement("SET LOCAL TIME ZONE 'UTC'");
            Unit::query()->whereKey($unit->getKey())->lockForUpdate()->firstOrFail();

            return UnitNote::query()->create([
                'unit_id' => $unit->id,
                'body' => $body,
                'client_visible' => $clientVisible,
                'author' => $author,
                'created_at' => now('UTC'),
            ]);
        });
    }

    /**
     * @return list<array{unit_id: int, purged_count: int}>
     */
    public function purge(?CarbonInterface $now = null): array
    {
        $at = ($now ?? now('UTC'))->copy()->setTimezone('UTC');

        $rows = DB::select(
            'SELECT unit_id, purged_count FROM public.fn_purge_unit_notes(CAST(? AS timestamptz))',
            [$at->format('Y-m-d H:i:s.uP')],
        );

        return array_map(static fn (object $row): array => [
            'unit_id' => (int) $row->unit_id,
            'purged_count' => (int) $row->purged_count,
        ], $rows);
    }
}
