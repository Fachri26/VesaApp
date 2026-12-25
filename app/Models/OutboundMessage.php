<?php

namespace App\Models;

use App\Enums\OutboundStatus;
use Illuminate\Database\Eloquent\Model;

class OutboundMessage extends Model
{
    protected $fillable = [
        'idempotency_key',
        'telegram_id',
        'chat_id',
        'telegram_message_id',
        'kind',
        'payload',
        'status',
        'attempts',
        'available_at',
        'sent_at',
        'last_error',
        'created_at',
        'updated_at',
    ];

    protected function casts(): array
    {
        return [
            'telegram_id' => 'integer',
            'chat_id' => 'integer',
            'payload' => 'array',
            'status' => OutboundStatus::class,
            'attempts' => 'integer',
            'available_at' => 'datetime',
            'sent_at' => 'datetime',
            'created_at' => 'datetime',
            'updated_at' => 'datetime',
        ];
    }
}
