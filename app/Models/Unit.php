<?php

namespace App\Models;

use App\Enums\UnitStatus;
use App\Services\Units\UnitChecklist;
use App\Support\Concerns\HasVersion;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Facades\DB;

class Unit extends Model
{
    use HasVersion;

    protected $fillable = [
        'code',
        'client_id',
        'schedule_id',
        'checklist',
        'status',
        'collected_at',
        'version',
    ];

    protected function casts(): array
    {
        return [
            'client_id' => 'integer',
            'schedule_id' => 'integer',
            'checklist' => 'array',
            'status' => UnitStatus::class,
            'collected_at' => 'datetime',
            'version' => 'integer',
            'created_at' => 'datetime',
            'updated_at' => 'datetime',
        ];
    }

    protected static function booted(): void
    {
        static::creating(function (self $unit): void {
            if ($unit->code === null || $unit->code === '') {
                $value = DB::selectOne("SELECT nextval('unit_code_seq') AS value")->value;
                $unit->code = 'U-'.$value;
            }

            if ($unit->checklist === null) {
                $unit->checklist = UnitChecklist::default();
            }
        });
    }

    public function client(): BelongsTo
    {
        return $this->belongsTo(Client::class);
    }

    public function schedule(): BelongsTo
    {
        return $this->belongsTo(Schedule::class);
    }

    public function notes(): HasMany
    {
        return $this->hasMany(UnitNote::class);
    }

    public function statusLogs(): HasMany
    {
        return $this->hasMany(UnitStatusLog::class);
    }
}
