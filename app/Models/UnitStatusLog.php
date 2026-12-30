<?php

namespace App\Models;

use App\Enums\UnitNoteChannel;
use App\Enums\UnitStatus;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class UnitStatusLog extends Model
{
    public const UPDATED_AT = null;

    protected $fillable = [
        'unit_id',
        'status',
        'approved_amount',
        'channel',
        'actor',
        'created_at',
    ];

    protected function casts(): array
    {
        return [
            'unit_id' => 'integer',
            'status' => UnitStatus::class,
            'approved_amount' => 'integer',
            'channel' => UnitNoteChannel::class,
            'created_at' => 'datetime',
        ];
    }

    public function unit(): BelongsTo
    {
        return $this->belongsTo(Unit::class);
    }
}
