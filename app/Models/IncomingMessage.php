<?php

namespace App\Models;

use App\Enums\MessageStatus;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class IncomingMessage extends Model
{
    protected $table = 'pesan_masuk';

    public $timestamps = false;

    protected $fillable = [
        'update_id',
        'update_type',
        'update_kind',
        'telegram_id',
        'chat_id',
        'message_id',
        'reply_to_message_id',
        'callback_data',
        'callback_query_id',
        'raw_text',
        'content_hash',
        'status',
        'lease_until',
        'attempts',
        'available_at',
        'last_error',
        'received_at',
        'processed_at',
    ];

    protected function casts(): array
    {
        return [
            'update_id' => 'integer',
            'telegram_id' => 'integer',
            'chat_id' => 'integer',
            'message_id' => 'integer',
            'reply_to_message_id' => 'integer',
            'status' => MessageStatus::class,
            'lease_until' => 'datetime',
            'attempts' => 'integer',
            'available_at' => 'datetime',
            'received_at' => 'datetime',
            'processed_at' => 'datetime',
        ];
    }

    public function parseResults(): HasMany
    {
        return $this->hasMany(ParseResult::class, 'message_id');
    }

    public function pendingConfirmations(): HasMany
    {
        return $this->hasMany(PendingConfirmation::class, 'pesan_masuk_id');
    }
}
