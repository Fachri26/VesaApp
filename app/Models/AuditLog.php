<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class AuditLog extends Model
{
    public const UPDATED_AT = null;

    protected $table = 'audit_logs';

    protected $fillable = [
        'actor',
        'action',
        'changes',
        'entry_type',
        'entry_id',
        'created_at',
    ];

    protected function casts(): array
    {
        return [
            'changes' => 'array',
            'entry_id' => 'integer',
            'created_at' => 'datetime',
        ];
    }
}
