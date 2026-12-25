<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class PrayerTime extends Model
{
    protected $table = 'prayer_times';

    protected $primaryKey = 'date';

    public $incrementing = false;

    protected $keyType = 'string';

    public $timestamps = false;

    protected $fillable = [
        'date',
        'name',
        'at',
    ];

    protected function casts(): array
    {
        return [
            'date' => 'date',
            'at' => 'datetime',
        ];
    }
}
