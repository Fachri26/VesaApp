<?php

namespace App\Services\Documents;

use Illuminate\Support\Facades\DB;

class ItemSuggestionProvider
{
    public const MAX_SUGGESTIONS = 20;

    /**
     * Uraian item yang pernah dipakai, unik, dibatasi maksimal 20.
     *
     * @return list<string>
     */
    public function descriptions(?string $query = null, int $limit = self::MAX_SUGGESTIONS): array
    {
        $limit = max(1, min($limit, self::MAX_SUGGESTIONS));
        $search = $query !== null ? trim($query) : '';

        return DB::table('document_items')
            ->select('description')
            ->when($search !== '', function ($builder) use ($search): void {
                $like = '%'.str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $search).'%';
                $builder->whereRaw('description ILIKE ?', [$like]);
            })
            ->whereNotNull('description')
            ->whereRaw("btrim(description) <> ''")
            ->distinct()
            ->orderBy('description')
            ->limit($limit)
            ->pluck('description')
            ->map(static fn ($description): string => (string) $description)
            ->all();
    }
}
