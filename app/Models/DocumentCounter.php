<?php

namespace App\Models;

use App\Enums\DocumentType;
use Database\Factories\DocumentCounterFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class DocumentCounter extends Model
{
    /** @use HasFactory<DocumentCounterFactory> */
    use HasFactory;

    public $incrementing = false;

    public $timestamps = false;

    protected $primaryKey = null;

    protected $fillable = [
        'type',
        'year',
        'last_number',
    ];

    protected function casts(): array
    {
        return [
            'type' => DocumentType::class,
            'year' => 'integer',
            'last_number' => 'integer',
        ];
    }
}
