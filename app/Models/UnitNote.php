<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class UnitNote extends Model
{
    public const UPDATED_AT = null;

    protected $fillable = [
        'unit_id',
        'body',
        'client_visible',
        'author',
        'created_at',
    ];

    protected function casts(): array
    {
        return [
            'unit_id' => 'integer',
            'client_visible' => 'boolean',
            'created_at' => 'datetime',
        ];
    }

    public function unit(): BelongsTo
    {
        return $this->belongsTo(Unit::class);
    }
}
