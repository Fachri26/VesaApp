<?php

namespace App\Models;

use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class AccessToken extends Model
{
    public const UPDATED_AT = null;

    protected $fillable = [
        'token_hash',
        'unit_id',
        'schedule_id',
        'expires_at',
        'revoked_at',
        'created_at',
        'last_accessed_at',
    ];

    protected $hidden = [
        'token_hash',
    ];

    protected function casts(): array
    {
        return [
            'unit_id' => 'integer',
            'schedule_id' => 'integer',
            'expires_at' => 'datetime',
            'revoked_at' => 'datetime',
            'created_at' => 'datetime',
            'last_accessed_at' => 'datetime',
        ];
    }

    public function unit(): BelongsTo
    {
        return $this->belongsTo(Unit::class);
    }

    public function schedule(): BelongsTo
    {
        return $this->belongsTo(Schedule::class);
    }

    public function isActive(?CarbonInterface $now = null): bool
    {
        if ($this->revoked_at !== null || $this->expires_at === null) {
            return false;
        }

        $at = $now === null
            ? CarbonImmutable::now('UTC')
            : CarbonImmutable::instance($now)->setTimezone('UTC');

        return $this->expires_at->greaterThan($at);
    }
}
