<?php

namespace App\Models;

use App\Enums\ConflictKind;
use App\Enums\EntryType;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class ConflictCase extends Model
{
    public const UPDATED_AT = null;

    protected $fillable = [
        'kind',
        'entry_type',
        'entry_id',
        'chosen_option',
        'resolved_by',
        'resolved_by_telegram_id',
        'parse_result_id',
        'proposed',
        'created_at',
        'resolved_at',
    ];

    protected function casts(): array
    {
        return [
            'kind' => ConflictKind::class,
            'entry_type' => EntryType::class,
            'entry_id' => 'integer',
            'resolved_by' => 'integer',
            'resolved_by_telegram_id' => 'integer',
            'parse_result_id' => 'integer',
            'proposed' => 'array',
            'created_at' => 'datetime',
            'resolved_at' => 'datetime',
        ];
    }

    public function resolver(): BelongsTo
    {
        return $this->belongsTo(User::class, 'resolved_by');
    }

    public function parseResult(): BelongsTo
    {
        return $this->belongsTo(ParseResult::class);
    }
}
