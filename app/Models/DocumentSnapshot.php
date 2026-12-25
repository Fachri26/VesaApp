<?php

namespace App\Models;

use Database\Factories\DocumentSnapshotFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class DocumentSnapshot extends Model
{
    /** @use HasFactory<DocumentSnapshotFactory> */
    use HasFactory;

    public const UPDATED_AT = null;

    protected $fillable = [
        'document_id',
        'version',
        'data',
        'pdf_path',
    ];

    protected function casts(): array
    {
        return [
            'document_id' => 'integer',
            'version' => 'integer',
            'data' => 'array',
            'created_at' => 'datetime',
        ];
    }

    public function document(): BelongsTo
    {
        return $this->belongsTo(Document::class);
    }
}
