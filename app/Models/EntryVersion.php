<?php

namespace App\Models;

use App\Enums\EntryType;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class EntryVersion extends Model
{
    public const UPDATED_AT = null;

    protected $fillable = [
        'entry_type',
        'entry_id',
        'version',
        'parse_result_id',
        'data',
        'source',
        'created_at',
    ];

    protected function casts(): array
    {
        return [
            'entry_type' => EntryType::class,
            'entry_id' => 'integer',
            'version' => 'integer',
            'parse_result_id' => 'integer',
            'data' => 'array',
            'created_at' => 'datetime',
        ];
    }

    public function parseResult(): BelongsTo
    {
        return $this->belongsTo(ParseResult::class);
    }
}
