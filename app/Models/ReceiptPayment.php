<?php

namespace App\Models;

use Database\Factories\ReceiptPaymentFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class ReceiptPayment extends Model
{
    /** @use HasFactory<ReceiptPaymentFactory> */
    use HasFactory;

    public $incrementing = false;

    public $timestamps = false;

    protected $primaryKey = null;

    protected $fillable = [
        'receipt_id',
        'payment_id',
    ];

    protected function casts(): array
    {
        return [
            'receipt_id' => 'integer',
            'payment_id' => 'integer',
        ];
    }

    public function receipt(): BelongsTo
    {
        return $this->belongsTo(Document::class, 'receipt_id');
    }

    public function payment(): BelongsTo
    {
        return $this->belongsTo(Payment::class);
    }
}
