<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class ParseResult extends Model
{
    public const UPDATED_AT = null;

    protected $fillable = [
        'message_id',
        'result',
        'masked_text',
        'confidence',
        'created_at',
    ];

    protected function casts(): array
    {
        return [
            'message_id' => 'integer',
            'result' => 'array',
            'confidence' => 'float',
            'created_at' => 'datetime',
        ];
    }

    public function message(): BelongsTo
    {
        return $this->belongsTo(IncomingMessage::class, 'message_id');
    }

    public function entryVersions(): HasMany
    {
        return $this->hasMany(EntryVersion::class);
    }

    public function conflictCases(): HasMany
    {
        return $this->hasMany(ConflictCase::class);
    }
}
