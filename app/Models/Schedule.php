<?php

namespace App\Models;

use App\Enums\JobType;
use App\Enums\ScheduleStatus;
use App\Support\Concerns\HasVersion;
use Database\Factories\ScheduleFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Facades\DB;

class Schedule extends Model
{
    /** @use HasFactory<ScheduleFactory> */
    use HasFactory, HasVersion, SoftDeletes;

    public $timestamps = false;

    protected $fillable = [
        'code',
        'client_id',
        'contact_id',
        'parse_result_id',
        'job_type',
        'starts_at',
        'window_end',
        'duration_min',
        'time_exact',
        'location',
        'problem',
        'status',
        'completed_on',
        'version',
        'reminder_enabled',
        'deleted_at',
    ];

    protected function casts(): array
    {
        return [
            'client_id' => 'integer',
            'contact_id' => 'integer',
            'parse_result_id' => 'integer',
            'job_type' => JobType::class,
            'starts_at' => 'datetime',
            'window_end' => 'datetime',
            'duration_min' => 'integer',
            'time_exact' => 'boolean',
            'status' => ScheduleStatus::class,
            'completed_on' => 'date',
            'version' => 'integer',
            'reminder_enabled' => 'boolean',
            'deleted_at' => 'datetime',
        ];
    }

    protected static function booted(): void
    {
        static::creating(function (self $schedule): void {
            if ($schedule->code === null || $schedule->code === '') {
                $value = DB::selectOne("SELECT nextval('schedule_code_seq') AS value")->value;
                $schedule->code = 'J-'.$value;
            }
        });
    }

    public function client(): BelongsTo
    {
        return $this->belongsTo(Client::class);
    }

    public function contact(): BelongsTo
    {
        return $this->belongsTo(Contact::class);
    }

    public function reminderLogs(): HasMany
    {
        return $this->hasMany(ReminderLog::class);
    }

    public function parseResult(): BelongsTo
    {
        return $this->belongsTo(ParseResult::class);
    }
}
