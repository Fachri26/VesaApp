<?php

namespace App\Models;

use Database\Factories\ReminderLogFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class ReminderLog extends Model
{
    /** @use HasFactory<ReminderLogFactory> */
    use HasFactory;

    protected $table = 'pengingat_log';

    public $timestamps = false;

    protected $fillable = [
        'schedule_id',
        'kind',
        'date',
        'sent_at',
        'failed_at',
        'skipped_at',
    ];

    protected function casts(): array
    {
        return [
            'schedule_id' => 'integer',
            'date' => 'date',
            'sent_at' => 'datetime',
            'failed_at' => 'datetime',
            'skipped_at' => 'datetime',
        ];
    }

    public function schedule(): BelongsTo
    {
        return $this->belongsTo(Schedule::class);
    }
}
