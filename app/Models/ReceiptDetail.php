<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class ReceiptDetail extends Model
{
    public $incrementing = false;

    protected $primaryKey = 'document_id';

    protected $fillable = [
        'document_id',
        'payer_name',
        'category',
        'method',
    ];

    protected function casts(): array
    {
        return [
            'document_id' => 'integer',
        ];
    }

    public function document(): BelongsTo
    {
        return $this->belongsTo(Document::class);
    }
}
