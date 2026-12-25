<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class TelegramUser extends Model
{
    protected $table = 'telegram_users';

    protected $primaryKey = 'telegram_id';

    public $incrementing = false;

    protected $keyType = 'int';

    public $timestamps = false;

    protected $fillable = [
        'telegram_id',
        'chat_name',
        'started_at',
        'revoked_at',
    ];

    protected function casts(): array
    {
        return [
            'telegram_id' => 'integer',
            'started_at' => 'datetime',
            'revoked_at' => 'datetime',
        ];
    }
}
