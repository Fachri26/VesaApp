<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class PendingConfirmation extends Model
{
    public const UPDATED_AT = null;

    protected $fillable = [
        'telegram_id',
        'chat_id',
        'bot_message_id',
        'pesan_masuk_id',
        'parse_result_id',
        'payload',
        'state',
        'expires_at',
        'created_at',
        'closed_at',
    ];

    protected function casts(): array
    {
        return [
            'telegram_id' => 'integer',
            'chat_id' => 'integer',
            'bot_message_id' => 'integer',
            'pesan_masuk_id' => 'integer',
            'parse_result_id' => 'integer',
            'payload' => 'array',
            'expires_at' => 'datetime',
            'created_at' => 'datetime',
            'closed_at' => 'datetime',
        ];
    }

    public function incomingMessage(): BelongsTo
    {
        return $this->belongsTo(IncomingMessage::class, 'pesan_masuk_id');
    }

    public function parseResult(): BelongsTo
    {
        return $this->belongsTo(ParseResult::class);
    }
}
